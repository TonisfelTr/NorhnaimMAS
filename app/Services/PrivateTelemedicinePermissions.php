<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Platform permission is separate from the physician's publication setting. */
final class PrivateTelemedicinePermissions
{
    public const TABLE = 'private_telemedicine_permission_events';

    public function __construct(private readonly RegisteredPrivateDoctorAccess $access) {}

    public static function canAdmin(User $actor): bool
    {
        return $actor->hasRole('admins') && $actor->hasVerifiedEmail()
            && !Banned::query()->active()->where('user_id',$actor->id)->exists();
    }

    public function authorize(User $actor): void
    {
        abort_unless(self::canAdmin($actor),403);
        abort_unless(Schema::hasTable(self::TABLE)
            && Schema::hasColumn('private_telemedicine_sessions','permission_grant_id'),503,'Не выполнена миграция разрешений.');
    }

    private static function latest(int $doctorId): ?object
    {
        return DB::table(self::TABLE)->where('doctor_id',$doctorId)->orderByDesc('id')->first();
    }

    /** A legacy ready flag alone is never an authorization. Check the current activation and membership. */
    public static function activeGrantId(Doctor $doctor, ?string $date = null): ?int
    {
        if (!Schema::hasTable(self::TABLE) || !DoctorAppointmentTimezone::explicit($doctor)) return null;
        $date ??= today()->toDateString();
        $application=RegistrationRequest::query()->where('user_id',$doctor->user_id)->oldest('id')->first();
        if (!$application || $application->request_type!=='private_doctor' || $application->status!=='approved' || $application->clinic_id!==null) return null;
        $activation=$application->payload['activation'] ?? [];
        $event=self::latest((int)$doctor->id);
        if (!$event || $event->decision!=='grant' || (int)$event->doctor_user_id!==(int)$doctor->user_id
            || (int)$event->registration_request_id!==(int)$application->id
            || (int)($activation['doctor_id'] ?? 0)!==(int)$doctor->id
            || (int)$event->medical_organization_id!==(int)($activation['medical_organization_id'] ?? 0)
            || (int)$event->license_id!==(int)($activation['license_id'] ?? 0)) return null;
        $valid=DB::table('clinic_doctors')->where('id',$event->clinic_doctor_id)->where('clinic_id',0)
            ->where('doctor_id',$doctor->id)->where('status','active')->where('ready_for_telemedicine',true)
            ->where(fn($q)=>$q->whereNull('started_at')->orWhereDate('started_at','<=',$date))
            ->where(fn($q)=>$q->whereNull('ended_at')->orWhereDate('ended_at','>=',$date))->exists();
        return $valid ? (int)$event->id : null;
    }

    /** No patient records, credentials documents or decrypted registration payloads are included in the admin view. */
    public function inspect(Doctor $doctor, bool $lock = false): array
    {
        $query=RegistrationRequest::query()->where('user_id',$doctor->user_id)->oldest('id');
        if ($lock) $query->lockForUpdate();
        $application=$query->first();
        $activation=$application?->payload['activation'] ?? [];
        abort_unless($application && $application->request_type==='private_doctor' && $application->clinic_id===null
            && (int)($activation['doctor_id'] ?? 0)===(int)$doctor->id,404);
        if ($lock) {
            $doctor=Doctor::query()->whereKey($doctor->id)->lockForUpdate()->firstOrFail();
            abort_unless((int)$doctor->user_id===(int)$application->user_id,409);
        }
        $links=DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->id)
            ->whereIn('status',['active','suspended'])->orderBy('id');
        if ($lock) $links->lockForUpdate();
        $memberships=$links->get();
        $link=$memberships->count()===1 ? $memberships->first() : null;
        $event=self::latest((int)$doctor->id);
        $context=null;
        if ($doctor->user && $link) {
            try {
                $context=$this->access->context($doctor->user,$lock);
                if ((int)$context['doctor']->id!==(int)$doctor->id) $context=null;
            } catch (HttpExceptionInterface $e) {
                if (!in_array($e->getStatusCode(),[403,404],true)) throw $e;
            }
        }
        $eligible=$context!==null && DoctorAppointmentTimezone::explicit($doctor);
        $license=$context['license'] ?? null;
        $organization=$context['organization'] ?? null;
        $granted=self::activeGrantId($doctor)!==null;
        // Detect stale administrative forms, including changed accreditation or licensing details.
        $version=hash_hmac('sha256',json_encode([
            'application'=>(int)$application->id,'activation'=>$activation,'status'=>$application->status,
            'doctor'=>(int)$doctor->id,'user'=>(int)$doctor->user_id,
            'accreditation'=>$doctor->getRawOriginal('accreditation_number'),
            'accreditation_until'=>$doctor->getRawOriginal('accreditation_valid_until'),
            'professional_verified_at'=>$doctor->getRawOriginal('professional_verified_at'),
            'timezone'=>$doctor->getRawOriginal('appointment_timezone'),
            'memberships'=>$memberships->all(),'license'=>$license,'organization'=>$organization,
            'event_id'=>(int)($event->id ?? 0),'eligible'=>$eligible,
        ],JSON_THROW_ON_ERROR),(string)config('app.key'));
        // Return only a deliberately selected subset, not complete license or registration objects.
        return [
            'doctorId'=>(int)$doctor->id,'doctorUserId'=>(int)$doctor->user_id,'applicationId'=>(int)$application->id,
            'doctorName'=>trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym),'profession'=>(string)$doctor->profession,
            'accreditationUntil'=>$doctor->getRawOriginal('accreditation_valid_until'),
            'organizationName'=>$organization->name ?? null,'organizationId'=>$organization ? (int)$organization->id : null,
            'licenseNumber'=>$license->license_number ?? null,'licenseUntil'=>$license->valid_until ?? null,
            'licenseId'=>$license ? (int)$license->id : null,'linkId'=>$link ? (int)$link->id : null,
            'eligible'=>$eligible,'granted'=>$granted,'legacyFlag'=>$memberships->contains(fn($row)=>(bool)$row->ready_for_telemedicine),
            'published'=>(bool)$doctor->private_telemedicine_booking_enabled,
            'version'=>$version,'lastDecision'=>$event?->decision,'lastAt'=>$event?->decided_at,
            'lastActor'=>$event?->actor_user_id,'lastReason'=>$event?->reason_code,
            'lastEvidence'=>$event?->evidence_reference,
        ];
    }

    public function decide(User $actor, int $doctorId, array $input): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor,$doctorId,$input): void {
            $this->authorize($actor);
            $doctor=Doctor::query()->findOrFail($doctorId);
            $state=$this->inspect($doctor,true);
            abort_if($state['doctorUserId']===(int)$actor->id,403,'Нельзя выдавать разрешение самому себе.');
            abort_unless(hash_equals($state['version'],$input['version']),409,'Сведения изменились. Обновите страницу.');
            $grant=$input['decision']==='grant';
            if ($grant) {
                abort_unless($state['eligible'] && $state['linkId'] && $state['licenseId'] && $state['organizationId'],403,'Нет подтверждённого контекста частной практики.');
                abort_if($state['granted'],409,'Разрешение уже предоставлено.');
            }
            $now=now();
            DB::table(self::TABLE)->insert([
                'doctor_id'=>$doctorId,'doctor_user_id'=>$state['doctorUserId'],'registration_request_id'=>$state['applicationId'],
                'clinic_doctor_id'=>$state['linkId'],'medical_organization_id'=>$state['organizationId'],'license_id'=>$state['licenseId'],
                'actor_user_id'=>$actor->id,'decision'=>$input['decision'],'reason_code'=>$grant?'manual_verification':$input['reason_code'],
                'evidence_reference'=>$grant?$input['evidence_reference']:null,'decided_at'=>$now,
            ]);
            // The journal and operational flag change together. Never touch another clinic or ended membership.
            $links=DB::table('clinic_doctors')->where('doctor_id',$doctorId)->where('clinic_id',0)->whereIn('status',['active','suspended']);
            if ($grant) $links->where('id',$state['linkId'])->where('status','active');
            $links->update(['ready_for_telemedicine'=>$grant,'updated_at'=>$now]);
            // Grant/revoke does not publish the schedule. The physician must explicitly opt in again.
            DB::table('doctors')->where('id',$doctorId)->update(['private_telemedicine_booking_enabled'=>false,'updated_at'=>$now]);
        },3);
    }
}
