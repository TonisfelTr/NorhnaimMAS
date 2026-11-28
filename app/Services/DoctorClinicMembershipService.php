<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Additional licensed outpatient workplaces. Never creates a doctor, user, patient link or schedule. */
final class DoctorClinicMembershipService
{
    public const TABLE = 'doctor_clinic_membership_requests';

    public static function enabled(): bool
    {
        return config('registration.additional_clinics_enabled') === true && Schema::hasTable(self::TABLE);
    }

    private function ready(): void { abort_unless(self::enabled(),404); }

    private function account(User $user): void
    {
        abort_unless($user->hasVerifiedEmail() && DevelopmentAuthAccess::allowsAccount($user->email)
            && !Banned::isActiveFor($user->id),403);
    }

    public function doctor(User $user, bool $lock = false): Doctor
    {
        $this->ready();
        $this->account($user);
        abort_unless($user->hasRole('doctors') && !$user->hasAnyRole(['admins','clinic_admin','patients','registrar','laborant']),403);
        if ($lock) abort_unless(DB::transactionLevel()>0,500);
        $applications = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id');
        if ($lock) $applications->lockForUpdate();
        $a = $applications->first();
        abort_unless($a && $a->status === 'approved' && in_array($a->request_type,['doctor','private_doctor'],true),403);
        if ($lock) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->account($user);
            abort_unless($user->hasRole('doctors') && !$user->hasAnyRole(['admins','clinic_admin','patients','registrar','laborant']),403);
        }
        $profiles = $user->doctor()->where('registration_status','approved')->where('accreditation_status','verified')
            ->whereNull('clinic_id')->whereNotNull('professional_verified_at');
        if ($lock) $profiles->lockForUpdate();
        $doctor = $profiles->first();
        abort_unless($doctor && (int)($a->payload['activation']['doctor_id'] ?? 0) === (int)$doctor->id,403);
        return $doctor;
    }

    public function clinicIds(User $user): array
    {
        $this->ready();
        $this->account($user);
        abort_unless(!$user->hasRole('admins'),403);
        return app(RegistrationReviewService::class)->clinicIds($user);
    }

    private function evidence(Doctor $doctor, int $clinicId): string
    {
        abort_unless(DB::transactionLevel()>0,500);
        $clinic = DB::table('clinics')->where('id',$clinicId)->where('id','>',0)->where('clinic_type','outpatient')
            ->where('registration_status','active')->whereNull('deleted_at')->whereNotNull('medical_organization_id')->lockForUpdate()->first();
        abort_unless($clinic,409,'Необходима действующая амбулаторная площадка.');
        $day = now(ClinicAppointmentTime::timezone($clinicId))->toDateString();
        $eligibility = app(RegistrationBookingEligibility::class);
        abort_unless($eligibility->clinicAllows($clinicId,$day,$day,true) && $eligibility->doctorAllows((int)$doctor->id,$day,$day,true),409);
        RegistrationClinicalHolds::assertAllowed((int)$doctor->id,(int)$clinic->medical_organization_id);
        $sites = DB::table('medical_organization_license_clinics as s')->join('medical_organization_licenses as l',function ($join) {
            $join->on('l.id','=','s.medical_organization_license_id')->on('l.medical_organization_id','=','s.medical_organization_id');
        })->where('s.clinic_id',$clinicId)->where('s.medical_organization_id',$clinic->medical_organization_id)
            ->where('l.status','active')->whereNotNull('l.verified_at')->whereRaw("trim(l.license_number) <> ''")
            ->where(fn ($q)=>$q->whereNull('l.issued_at')->orWhereDate('l.issued_at','<=',$day))
            ->where(fn ($q)=>$q->whereNull('l.valid_until')->orWhereDate('l.valid_until','>=',$day))
            ->orderBy('s.id')->lockForUpdate()->get(['s.id','s.activity_address','s.activity_types','l.id as license_id','l.license_number','l.verified_at','l.issued_at','l.valid_until']);
        abort_unless($sites->contains(function ($site) {
            $activities = json_decode((string)$site->activity_types,true);
            return trim((string)$site->activity_address) !== '' && is_array($activities) && $activities !== [];
        }),409,'Адрес и виды деятельности площадки не подтверждены.');
        $credentials = DB::table('doctor_credentials')->where('doctor_id',$doctor->id)->where('kind','accreditation')
            ->where('verification_status','verified')->where('registry_number',$doctor->accreditation_number)
            ->where('speciality',$doctor->accreditation_speciality)->whereNotNull('verified_at')
            ->whereDate('valid_until',$doctor->getRawOriginal('accreditation_valid_until'))->orderBy('id')->lockForUpdate()
            ->get(['id','registry_number','speciality','valid_until','issued_at','verified_at','verification_source']);
        abort_if($credentials->isEmpty(),409);
        $user = User::query()->findOrFail($doctor->user_id);
        return hash_hmac('sha256',json_encode([
            $user->id,$user->email,$user->getRawOriginal('email_verified_at'),
            array_intersect_key($doctor->getRawOriginal(),array_flip(['id','user_id','surname','name','patronym','snils','birth_at','profession','accreditation_number','accreditation_speciality','accreditation_status','accreditation_valid_from','accreditation_valid_until','professional_verified_at','registration_status'])),
            $clinic->id,$clinic->medical_organization_id,$clinic->name,$clinic->address,$clinic->timezone,$sites->all(),$credentials->all(),
        ],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    private function assertNewWorkplace(Doctor $doctor,int $clinicId): void
    {
        // A membership must not silently reopen previously assigned patients or visits.
        abort_if(DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',$clinicId)->exists()
            || DB::table('patient_clinics')->where('doctor_id',$doctor->id)->where('clinic_id',$clinicId)->exists()
            || DB::table('registry_records')->where('doctor_id',$doctor->id)->where('clinic_id',$clinicId)->exists()
            || DB::table('employee_work_schedules')->where('employee_type','doctor')->where('employee_id',$doctor->id)->where('clinic_id',$clinicId)->exists(),409);
    }

    public function submit(User $user, int $clinicId): int
    {
        return DB::transaction(function () use ($user,$clinicId): int {
            $doctor = $this->doctor($user,true);
            $digest = $this->evidence($doctor,$clinicId);
            // Never reactivate an ended/suspended relationship and its historic patient attachments.
            $this->assertNewWorkplace($doctor,$clinicId);
            abort_if(DB::table(self::TABLE)->where('doctor_id',$doctor->id)->where('clinic_id',$clinicId)->where('status','pending')->exists(),409);
            abort_if(DB::table(self::TABLE)->where('user_id',$user->id)->where('status','pending')->count()>=10,429);
            $now = now()->utc()->toIso8601String();
            return (int)DB::table(self::TABLE)->insertGetId(['doctor_id'=>$doctor->id,'user_id'=>$user->id,'clinic_id'=>$clinicId,
                'evidence_digest'=>$digest,'status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
        },3);
    }

    public function version(object $row): string
    {
        return hash_hmac('sha256',json_encode([(int)$row->id,(int)$row->doctor_id,(int)$row->user_id,(int)$row->clinic_id,$row->status,$row->evidence_digest],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public function decide(User $actor, int $requestId, string $decision, string $version, bool $checked): void
    {
        $this->ready();
        abort_unless(in_array($decision,['approve','reject'],true) && $checked,422);
        DB::transaction(function () use ($actor,$requestId,$decision,$version): void {
            $scope = $this->clinicIds($actor);
            abort_if($scope === [],403);
            $hint = DB::table(self::TABLE)->whereIn('clinic_id',$scope)->where('id',$requestId)->first();
            abort_unless($hint,404);
            abort_if((int)$hint->user_id === (int)$actor->id,403);
            // Serialize the original approval/profile with membership creation, then recheck the reviewer.
            $applicant = User::query()->findOrFail($hint->user_id);
            $doctor = $this->doctor($applicant,true);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_if($actor->hasRole('admins'),403);
            StaffRegistrationEligibility::assertClinicManager($actor,(int)$hint->clinic_id);
            $row = DB::table(self::TABLE)->where('id',$requestId)->lockForUpdate()->first();
            abort_unless($row && (int)$row->doctor_id === (int)$doctor->id && (int)$row->user_id === (int)$applicant->id
                && (int)$row->clinic_id === (int)$hint->clinic_id && $row->status === 'pending' && hash_equals($this->version($row),$version),409);
            $now = now()->utc()->toIso8601String();
            $membershipId = null;
            if ($decision === 'approve') {
                abort_unless(hash_equals($row->evidence_digest,$this->evidence($doctor,(int)$row->clinic_id)),409,'Сведения изменились. Требуется новая заявка.');
                $this->assertNewWorkplace($doctor,(int)$row->clinic_id);
                $membershipId = DB::table('clinic_doctors')->insertGetId([
                    'doctor_id'=>$doctor->id,'clinic_id'=>$row->clinic_id,'status'=>'active','is_primary'=>false,
                    'position_title'=>$doctor->profession,'ready_for_telemedicine'=>false,'source'=>'self_request',
                    'started_at'=>now(ClinicAppointmentTime::timezone((int)$row->clinic_id))->toDateString(),
                    'created_by_user_id'=>$actor->id,'accepted_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
            DB::table(self::TABLE)->where('id',$row->id)->update(['status'=>$decision === 'approve' ? 'approved' : 'rejected',
                'membership_id'=>$membershipId,'reviewed_by_user_id'=>$actor->id,'decided_at'=>$now,'updated_at'=>$now]);
        },3);
    }

    public function withdraw(User $user,int $id): void
    {
        $this->ready();
        DB::transaction(function () use ($user,$id): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->account($user);
            $row = DB::table(self::TABLE)->where('user_id',$user->id)->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_unless($row->status === 'pending',409);
            $now=now()->utc()->toIso8601String();
            DB::table(self::TABLE)->where('id',$id)->update(['status'=>'withdrawn','decided_at'=>$now,'updated_at'=>$now]);
        },3);
    }

    public static function privateProfile(Doctor $doctor): bool
    {
        return RegistrationRequest::query()->where('user_id',$doctor->user_id)->oldest('id')->value('request_type') === 'private_doctor';
    }

    public static function managedMembership(int $membershipId): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('membership_id',$membershipId)->exists();
    }

    public static function permitsMembership(Doctor $doctor,int $clinicId,int $membershipId): bool
    {
        if (Schema::hasTable(DoctorClinicMembershipEnd::TABLE) && DB::table(DoctorClinicMembershipEnd::TABLE.' as e')
            ->join(self::TABLE.' as r','r.id','=','e.request_id')->where('r.doctor_id',$doctor->id)->where('r.clinic_id',$clinicId)->exists()) return false;
        $private = self::privateProfile($doctor);
        if (!$private && !self::managedMembership($membershipId)) return true;
        if (!self::enabled()) return false;
        $approved = DB::table(self::TABLE)->where('doctor_id',$doctor->id)->where('user_id',$doctor->user_id)->where('clinic_id',$clinicId)
            ->where('membership_id',$membershipId)->where('status','approved')->exists();
        if (!$approved) return false;
        $day = now(ClinicAppointmentTime::timezone($clinicId))->toDateString();
        $eligibility = app(RegistrationBookingEligibility::class);
        return $eligibility->clinicAllows($clinicId,$day,$day,DB::transactionLevel()>0)
            && $eligibility->doctorAllows((int)$doctor->id,$day,$day,DB::transactionLevel()>0);
    }
}
