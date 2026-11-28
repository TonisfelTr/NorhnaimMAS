<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalEncounter;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Explicit, fail-closed scope for registered physicians' outpatient encounters. */
final class RegisteredClinicalAccess
{
    public function __construct(
        private readonly RegisteredDoctorAccess $clinicAccess,
        private readonly RegisteredPrivateDoctorAccess $privateAccess,
    ) {}

    /** @return array{doctor: Doctor, clinicId: int, label: string, timezone: string, printIdentity?: array} */
    public function context(User $user, int $clinicId, bool $lock = false, bool $withPrintIdentity = false): array
    {
        abort_unless(!$lock || DB::transactionLevel() > 0, 500);
        if ($clinicId === 0) {
            $context = $this->privateAccess->context($user, $lock);
            $doctor = $context['doctor'];
            $result = ['doctor'=>$doctor, 'clinicId'=>0, 'label'=>'Частная практика',
                'timezone'=>DoctorAppointmentTimezone::resolve($doctor),'organizationId'=>(int)$context['organization']->id];
            if ($withPrintIdentity) {
                $license = $context['license'];
                $payload = json_decode((string)($license->verification_payload ?? ''), true);
                $address = is_array($payload) && is_string($payload['activity_address'] ?? null)
                    ? $payload['activity_address'] : null;
                $result['printIdentity'] = $this->printIdentity($context['organization'], $license, null, $address);
            }
            return $result;
        }
        abort_unless($clinicId > 0, 403);
        $doctor = $this->clinicAccess->profile($user, $lock, true);
        $membership = DB::table('clinic_doctors')->where('doctor_id',$doctor->id)
            ->where('clinic_id',$clinicId)->where('status','active');
        if ($lock) $membership->lockForUpdate();
        $link = $membership->first();
        abort_unless($link,403);
        $day = DoctorClinicMembershipService::managedMembership((int)$link->id)
            ? now(ClinicAppointmentTime::timezone($clinicId))->toDateString() : today()->toDateString();
        abort_if(($link->started_at && substr((string)$link->started_at,0,10)>$day)
            || ($link->ended_at && substr((string)$link->ended_at,0,10)<$day),403);
        abort_unless(DoctorClinicMembershipService::permitsMembership($doctor,$clinicId,(int)$link->id),403);
        $clinicQuery = Clinic::query()->whereKey($clinicId)->where('registration_status','active')
            ->where('clinic_type',Clinic::TYPE_OUTPATIENT)->whereNull('deleted_at');
        if ($lock) $clinicQuery->lockForUpdate();
        $clinic = $clinicQuery->first();
        abort_unless($clinic && $clinic->medical_organization_id,403,'Для клиники необходимо подтвердить организацию и лицензию.');
        $org = DB::table('medical_organizations')->where('id',$clinic->medical_organization_id)
            ->where('status','active')->whereNull('deleted_at');
        if ($lock) $org->lockForUpdate();
        $organization = $org->first();
        abort_unless($organization,403,'Регистрация медицинской организации неактивна.');
        // An active verified license must explicitly cover this site; another site is not sufficient.
        $licenses = DB::table('medical_organization_license_clinics as s')
            ->join('medical_organization_licenses as l',function ($join) {
                $join->on('l.id','=','s.medical_organization_license_id')
                     ->on('l.medical_organization_id','=','s.medical_organization_id');
            })->where('s.clinic_id',$clinicId)->where('s.medical_organization_id',$clinic->medical_organization_id)
            ->where('l.status','active')->whereNotNull('l.verified_at')
            ->where(fn ($q)=>$q->whereNull('l.issued_at')->orWhereDate('l.issued_at','<=',$day))
            ->where(fn ($q)=>$q->whereNull('l.valid_until')->orWhereDate('l.valid_until','>=',$day))
            ->orderBy('l.id')->select('l.id');
        if ($lock) $licenses->lockForUpdate();
        if ($withPrintIdentity) {
            $licenses->addSelect('l.license_number','l.issuer','l.issued_at','l.valid_until','l.verified_at','s.activity_address');
        }
        $license = $licenses->first();
        abort_unless($license,403,'У клиники нет действующей подтверждённой лицензии.');
        $result = ['doctor'=>$doctor,'clinicId'=>$clinicId,'label'=>$clinic->name,
            'timezone'=>ClinicAppointmentTime::timezone($clinic),'organizationId'=>(int)$organization->id];
        if ($withPrintIdentity) {
            $result['printIdentity'] = $this->printIdentity($organization,$license,$clinic,$license->activity_address);
        }
        return $result;
    }

    public function medicalActionsAllowed(array $context): bool
    {
        return !RegistrationClinicalHolds::blocked((int)$context['doctor']->id,(int)$context['organizationId']);
    }

    public function assertMedicalAction(array $context): void
    {
        RegistrationClinicalHolds::assertAllowed((int)$context['doctor']->id,(int)$context['organizationId']);
    }

    /** Only selected business identity fields. Never forward verification payloads. */
    private function printIdentity(object $organization, object $license, ?Clinic $clinic, ?string $activityAddress): array
    {
        return [
            'organization_id'=>(int)$organization->id,
            'organization_type'=>(string)$organization->organization_type,
            'organization_name'=>(string)$organization->name,
            'legal_address'=>$organization->legal_address,
            'contact_phone'=>$organization->contact_phone,
            'clinic_name'=>$clinic?->name,
            'clinic_address'=>$clinic?->address,
            'activity_address'=>$activityAddress,
            'license_id'=>(int)$license->id,
            'license_number'=>$license->license_number,
            'issuer'=>$license->issuer,
            'issued_at'=>$license->issued_at,
            'valid_until'=>$license->valid_until,
            'verified_at'=>$license->verified_at,
        ];
    }

    public function patient(array $context, int $patientId, bool $lock = false): Patient
    {
        $clinicId = $context['clinicId'];
        $doctorId = $context['doctor']->id;
        $links = DB::table($clinicId === 0 ? 'private_practice_patients' : 'patient_clinics')
            ->where('doctor_id',$doctorId)->where('patient_id',$patientId)->where('is_active',true);
        if ($clinicId > 0) $links->where('clinic_id',$clinicId)->whereNull('detached_at');
        // The patient must be explicitly attached to the selected physician, not just to the clinic.
        abort_unless($links->exists(),404);
        $query = Patient::query()->without('doctor')->whereKey($patientId);
        if ($lock) $query->lockForUpdate();
        $patient = $query->firstOrFail(['id','surname','name','patronym','birth_at']);
        if ($lock) abort_unless($links->lockForUpdate()->first(),404);
        return $patient;
    }

    public function records(array $context, Patient $patient): Builder
    {
        return RegistryRecord::query()->where('clinic_id',$context['clinicId'])
            ->where('doctor_id',$context['doctor']->id)->where('patient_id',$patient->id)
            ->where('appointment_format','in_person')
            // Do not disclose an existing encounter written by another user after reassignment.
            ->whereNotExists(function ($q) use ($context) {
                $uid = $context['doctor']->user_id;
                $q->selectRaw('1')->from('medical_encounters as me')
                    ->whereColumn('me.registry_record_id','registry_records.id')
                    ->where(fn ($other)=>$other->whereNull('me.created_by_user_id')->orWhere('me.created_by_user_id','<>',$uid)
                        ->orWhereNull('me.updated_by_user_id')->orWhere('me.updated_by_user_id','<>',$uid));
            });
    }

    public function record(array $context, Patient $patient, int $recordId, bool $lock = false): RegistryRecord
    {
        $query = $this->records($context,$patient)->whereKey($recordId);
        if ($lock) $query->lockForUpdate();
        $record = $query->firstOrFail();
        // Re-check after the registry lock, including rows committed during lock acquisition.
        $encounter = MedicalEncounter::query()->where('registry_record_id',$record->id);
        if ($lock) $encounter->lockForUpdate();
        $existing = $encounter->first();
        abort_if($existing && ((int)$existing->created_by_user_id !== (int)$context['doctor']->user_id
            || (int)$existing->updated_by_user_id !== (int)$context['doctor']->user_id),404);
        return $record;
    }

    public function canEdit(RegistryRecord $record): bool
    {
        $start = ClinicAppointmentTime::startInstant($record);
        return $start !== null && $start->getTimestamp() <= now()->timestamp;
    }

    /** Direct legacy protocol endpoints cannot write or print records of new registered physicians. */
    public function usesRegisteredWorkflow(RegistryRecord $record): bool
    {
        return RegistrationRequest::query()->join('doctors as d','d.user_id','=','registration_requests.user_id')
            ->where('d.id',$record->doctor_id)->whereIn('registration_requests.request_type',['doctor','private_doctor'])->exists();
    }
}
