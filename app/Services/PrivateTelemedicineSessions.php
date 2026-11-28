<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentIntervals;
use App\Support\PatientCareScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Dedicated authenticated WebRTC pilot; clinic 0 is never an authorization scope. */
final class PrivateTelemedicineSessions
{
    private const TABLE = 'private_telemedicine_sessions';

    public function __construct(
        private readonly PrivatePracticeBooking $booking,
        private readonly MedicalVisitAuditService $audit,
    ) {}

    /** Also catches a formerly private record whose clinic/format was altered. */
    public static function requiresPrivateGate(RegistryRecord $record, ?string $room = null): bool
    {
        if ($record->clinic_id !== null && (int)$record->clinic_id === 0 && $record->private_online_booking) {
            return true;
        }
        if (!Schema::hasTable(self::TABLE)) return false;
        return DB::table(self::TABLE)->where(function ($q) use ($record,$room): void {
            $q->where('registry_record_id',$record->id);
            if ($room !== null && $room !== '') $q->orWhere('room_id',$room);
        })->exists();
    }

    /** No remote fetch, user-supplied URL or fallback to a clinic's settings. */
    private function transport(): array
    {
        abort_unless(config('private_telemedicine.video_enabled') === true
            && config('private_telemedicine.webrtc_gate_verified') === true,503,'Видеосвязь частной практики пока не подключена.');
        foreach ([self::TABLE,'telemedicine_provider_sessions','telemedicine_room_bindings','medical_visit_events','medical_visit_confirmations','medical_encounters'] as $table) {
            abort_unless(Schema::hasTable($table),503,'Не завершена настройка базы видеосвязи.');
        }
        abort_unless(Schema::hasColumn(self::TABLE,'clinical_hold_revision'),503,'Не выполнена миграция медицинских ограничений.');
        abort_unless(Schema::hasColumn(self::TABLE,'permission_grant_id')
            && Schema::hasTable(PrivateTelemedicinePermissions::TABLE),503,'Не выполнена миграция разрешений телемедицины.');
        $lastSeen=(int)Cache::get('telemedicine_audit:signaling_heartbeat',0);
        abort_unless($lastSeen > 0 && abs(time()-$lastSeen)<=300
            && strlen((string)config('medical_visit_audit.secret',''))>=32,503,'Нет подтверждённой связи с сервером видеосвязи.');
        try {
            $page=TelemedicineProviderTransport::webrtcPage((string)config('clinic_telemedicine.webrtc_url',''));
            $key=(string)config('clinic_telemedicine.signaling_secret','');
            TelemedicineProviderTransport::signingKey($key);
        } catch (\InvalidArgumentException) {
            abort(503,'Сервер видеосвязи не настроен.');
        }
        return ['page'=>$page,'key'=>$key];
    }

    private function record(int $recordId, bool $lock = false): RegistryRecord
    {
        $query=RegistryRecord::query()->whereKey($recordId)->where('clinic_id',0)
            ->where('private_online_booking',true)->where('appointment_format','telemedicine');
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    /** Recheck the two real accounts, attachment, provider and consented follow-up on every access. */
    private function context(int $recordId, ?User $actor, string $role, bool $lock = false, bool $forProtocol = false): array
    {
        $record=$this->record($recordId);
        $doctorUserId=(int)Doctor::query()->whereKey($record->doctor_id)->value('user_id');
        $patientUserId=(int)Patient::query()->without('doctor')->whereKey($record->patient_id)->value('user_id');
        abort_unless($doctorUserId>0 && $patientUserId>0 && $doctorUserId!==$patientUserId,403);
        if ($actor !== null) {
            abort_unless(in_array($role,['doctor','patient'],true) && (int)$actor->id===($role==='doctor'?$doctorUserId:$patientUserId),404);
        }
        // Same patient-before-doctor order as booking and cancellation. Re-read the record after locks.
        $patientUser=User::query()->findOrFail($patientUserId);
        $patient=$this->booking->patient($patientUser,$lock);
        abort_unless((int)$patient->id===(int)$record->patient_id,403);
        $application=RegistrationRequest::query()->where('user_id',$patientUserId)->oldest('id')->first();
        abort_if($application && ($application->request_type!=='patient' || $application->status!=='approved'),403);
        abort_if(PatientCareScope::isCurrentlyInpatient((int)$patient->id),403);
        $provider=$this->booking->provider((int)$record->doctor_id,$lock);
        $doctor=$provider['doctor'];
        abort_unless((int)$doctor->user_id===$doctorUserId,403);
        $attachment=DB::table('private_practice_patients')->where('patient_id',$patient->id)
            ->where('doctor_id',$doctor->id)->where('is_active',true);
        if ($lock) $attachment->lockForUpdate();
        abort_unless($attachment->first(),403);
        if ($lock) {
            $record=$this->record($recordId,true);
            abort_unless((int)$record->doctor_id===(int)$doctor->id && (int)$record->patient_id===(int)$patient->id,409);
        }
        $start=ClinicAppointmentTime::startInstant($record);
        $zone=(string)$record->appointment_timezone;
        $duration=(int)$record->appointment_duration_minutes;
        abort_unless($record->getRawOriginal('appointment_starts_at_utc')!==null && $start
            && in_array($zone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)
            && DoctorAppointmentIntervals::validDuration($duration) && $duration<=180,409,'Не подтверждены время или длительность приёма.');
        $date=$start->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
        $today=now($zone)->toDateString();
        $validThrough=max($today,$date);
        abort_unless($this->booking->allowsTelemedicine($provider,$patient,$date)
            && $this->booking->telemedicinePermission($doctor,$today)
            && substr((string)$doctor->getRawOriginal('accreditation_valid_until'),0,10)>=$validThrough
            && ($provider['license']->valid_until===null || substr((string)$provider['license']->valid_until,0,10)>=$validThrough),403,'Дистанционная консультация недоступна.');
        abort_if($record->appointment || DB::table('medical_visit_confirmations')->where('registry_record_id',$recordId)->exists()
            || DB::table('medical_encounters')->where('registry_record_id',$recordId)->whereIn('consultation_status',['completed','not_held'])->exists(),409,'Консультация завершена.');
        // A recorded pilot outcome permanently closes new joins, even if the protocol UI is disabled.
        if (Schema::hasTable(PrivateTelemedicineProtocols::TABLE)) {
            abort_if(!$forProtocol && DB::table(PrivateTelemedicineProtocols::TABLE)->where('registry_record_id',$recordId)->exists(),409,'Исход дистанционного сеанса зафиксирован.');
        } else {
            abort_if($forProtocol || config('private_telemedicine.protocol_enabled') === true,503,'Не выполнена миграция дистанционных протоколов.');
        }
        $grantId=PrivateTelemedicinePermissions::activeGrantId($doctor,$today);
        abort_unless($grantId!==null,403,'Нет действующего решения платформы.');
        $organizationId=(int)$provider['organization']->id;
        if (!$forProtocol) abort_if(RegistrationClinicalHolds::blocked((int)$doctor->id,$organizationId),403,RegistrationClinicalHolds::UNAVAILABLE);
        $clinicalRevision=RegistrationClinicalHolds::revision((int)$doctor->id,$organizationId);
        $epoch=$start->getTimestamp();
        $opens=$epoch-15*60;
        $closes=$epoch+($duration+15)*60;
        return compact('record','doctor','patient','doctorUserId','patientUserId','provider','epoch','opens','closes','duration','zone','grantId','clinicalRevision');
    }

    /** Doctor-only documentation scope; unlike joining, it is not time-window or heartbeat limited. */
    public function protocolContext(User $actor, int $recordId, bool $lock = false): array
    {
        abort_unless(config('private_telemedicine.protocol_enabled') === true && $actor->hasRole('doctors'),403);
        abort_unless(!$lock || DB::transactionLevel()>0,500);
        $context=$this->context($recordId,$actor,'doctor',$lock,true);
        $session=$this->session($context,$lock);
        abort_unless($session && $this->matches($session,$context,(string)$session->webrtc_page,true),409,'Сеанс не подготовлен или сведения изменились.');
        return $context+['session'=>$session];
    }

    private function session(array $context, bool $lock = false): ?object
    {
        $query=DB::table(self::TABLE)->where('registry_record_id',$context['record']->id);
        if ($lock) $query->lockForUpdate();
        return $query->first();
    }

    private function snapshot(array $context, string $page): array
    {
        return ['registry_record_id'=>(int)$context['record']->id,'doctor_id'=>(int)$context['doctor']->id,
            'patient_id'=>(int)$context['patient']->id,'doctor_user_id'=>$context['doctorUserId'],
            'patient_user_id'=>$context['patientUserId'],'organization_id'=>(int)$context['provider']['organization']->id,
            'license_id'=>(int)$context['provider']['license']->id,'appointment_start_epoch'=>$context['epoch'],
            'duration_minutes'=>$context['duration'],'appointment_timezone'=>$context['zone'],'webrtc_page'=>$page,
            'permission_grant_id'=>$context['grantId'],'clinical_hold_revision'=>$context['clinicalRevision']];
    }

    private function matches(object $session, array $context, string $page, bool $forProtocol = false): bool
    {
        foreach ($this->snapshot($context,$page) as $key=>$value) {
            // Historical documentation retains its separate current authorization rules.
            // A previous grant may never authorize a new connection to the same room.
            if ($forProtocol && in_array($key,['permission_grant_id','clinical_hold_revision'],true)) continue;
            if (is_int($value) ? (int)$session->$key!==$value : (string)$session->$key!==$value) return false;
        }
        return DB::table('telemedicine_room_bindings')->where('room_id',$session->room_id)
            ->where('registry_record_id',$context['record']->id)->where('patient_id',$context['patient']->id)->exists();
    }

    private function within(array $context): bool
    {
        return time()>=$context['opens'] && time()<=$context['closes']-60;
    }

    public function view(User $actor, int $recordId, string $role): array
    {
        $transport=$this->transport();
        $context=$this->context($recordId,$actor,$role);
        $session=$this->session($context);
        abort_if($session && !$this->matches($session,$context,$transport['page']),409,'Сведения о приёме изменены. Старый сеанс недоступен.');
        $ready=$session!==null;
        $canJoin=$ready && $this->within($context);
        $canPrepare=$role==='doctor' && !$ready && $this->within($context);
        // Do not expose the room, key, snapshot or join URL to a GET response.
        return ['recordId'=>$recordId,'role'=>$role,'ready'=>$ready,'canJoin'=>$canJoin,'canPrepare'=>$canPrepare,
            'opens'=>$context['opens'],'closes'=>$context['closes'],'start'=>$context['epoch'],'timezone'=>$context['zone']];
    }

    public function prepare(User $actor, int $recordId): void
    {
        DB::transaction(function () use ($actor,$recordId): void {
            $transport=$this->transport();
            $context=$this->context($recordId,$actor,'doctor',true);
            abort_unless($this->within($context),409,'Окно подключения закрыто.');
            $session=$this->session($context,true);
            if ($session) {
                abort_unless($this->matches($session,$context,$transport['page']),409,'Сведения о приёме изменены.');
                return;
            }
            // Never create a second room for an already managed appointment.
            abort_if(DB::table('telemedicine_room_bindings')->where('registry_record_id',$recordId)->exists()
                || DB::table('telemedicine_provider_sessions')->where('registry_record_id',$recordId)->exists(),409,'У приёма уже есть другая комната.');
            $room='private_'.bin2hex(random_bytes(24));
            DB::table(self::TABLE)->insert($this->snapshot($context,$transport['page'])+['room_id'=>$room,'created_at'=>now()]);
            DB::table('telemedicine_room_bindings')->insert(['room_id'=>$room,'registry_record_id'=>$recordId,
                'patient_id'=>$context['patient']->id,'created_at'=>now(),'updated_at'=>now()]);
            $this->audit->appendEvent($recordId,(int)$context['patient']->id,'provider_prepared','clinician','doctor',(int)$actor->id,$room,['provider'=>'webrtc','scope'=>'private_practice']);
        },3);
    }

    public function join(User $actor, int $recordId, string $role): string
    {
        return DB::transaction(function () use ($actor,$recordId,$role): string {
            $transport=$this->transport();
            $context=$this->context($recordId,$actor,$role,true);
            abort_unless($this->within($context),409,'Окно подключения закрыто.');
            $session=$this->session($context,true);
            abort_unless($session && $this->matches($session,$context,$transport['page']),409,'Врач ещё не подготовил сеанс или сведения изменились.');
            try {
                $token=TelemedicineProviderTransport::webrtcToken($transport['key'],$session->room_id,$recordId,$role,
                    min(time()+14400,$context['closes']),$context['epoch']);
            } catch (\InvalidArgumentException) {
                abort(503,'Не удалось подготовить приглашение.');
            }
            $this->audit->appendEvent($recordId,(int)$context['patient']->id,'provider_opened',$role==='doctor'?'clinician':'patient_link',
                $role,(int)$actor->id,$session->room_id,['provider'=>'webrtc','scope'=>'private_practice']);
            return $transport['page'].'#token='.$token;
        },3);
    }

    /** Called ONLY after the existing server-to-server HMAC verification. Never uses the current browser user. */
    public function signalingAllowed(RegistryRecord $record, ?string $room, ?int $appointmentStart): bool
    {
        if ($room===null || $appointmentStart===null) return false;
        try {
            $transport=$this->transport();
            $context=$this->context((int)$record->id,null,'system');
            $session=$this->session($context);
            return $session!==null && $appointmentStart===$context['epoch'] && $this->within($context)
                && hash_equals((string)$session->room_id,$room) && $this->matches($session,$context,$transport['page']);
        } catch (\Throwable) { return false; }
    }

    /** Technical events must never bind another record to a private room. */
    public function eventAllowed(RegistryRecord $record, string $room): bool
    {
        try {
            $transport=$this->transport();
            $context=$this->context((int)$record->id,null,'system');
            $session=$this->session($context);
            return $session!==null && hash_equals((string)$session->room_id,$room)
                && $this->matches($session,$context,$transport['page']) && $this->within($context);
        } catch (\Throwable) { return false; }
    }
}
