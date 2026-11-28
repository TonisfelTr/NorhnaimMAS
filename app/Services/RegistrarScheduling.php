<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentIntervals;
use App\Support\PatientCareScope;
use App\Support\RegistrarDoctorBanWindow;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegistrarScheduling
{
    public function __construct(
        private readonly RegisteredRegistrarAccess $access,
        private readonly DoctorAppointmentAvailability $availability,
        private readonly RegistryAppointmentConflictService $conflicts,
    ) {}

    public function patients(int $clinicId)
    {
        return Patient::query()->without('doctor')->whereExists(function ($q) use ($clinicId) {
            $q->selectRaw('1')->from('patient_clinics as pc')->whereColumn('pc.patient_id','patients.id')
                ->where('pc.clinic_id',$clinicId)->where('pc.is_active',true)->whereNull('pc.detached_at');
        });
    }

    public function doctors(int $clinicId, string $date)
    {
        $query=Doctor::query()->whereExists(function ($q) use ($clinicId,$date) {
            $q->selectRaw('1')->from('clinic_doctors as cd')->whereColumn('cd.doctor_id','doctors.id')
                ->where('cd.clinic_id',$clinicId)->where('cd.status','active')
                ->where(fn($x)=>$x->whereNull('cd.started_at')->orWhereDate('cd.started_at','<=',$date))
                ->where(fn($x)=>$x->whereNull('cd.ended_at')->orWhereDate('cd.ended_at','>=',$date));
        })->where(function ($q) use ($date,$clinicId) {
            // Existing profiles are kept compatible. Newly registered doctors need a live approval.
            $q->where(function ($legacy) {
                $legacy->whereNull('registration_status')->whereNotExists(function ($r) {
                    $r->selectRaw('1')->from('registration_requests as rr')->whereColumn('rr.user_id','doctors.user_id');
                });
            })->orWhere(function ($registered) use ($date,$clinicId) {
                $registered->where('registration_status','approved')->where('accreditation_status','verified')
                    ->whereDate('accreditation_valid_until','>=',$date)
                    ->where(fn($q)=>$q->whereNull('accreditation_valid_from')->orWhereDate('accreditation_valid_from','<=',$date))
                    ->whereExists(function ($r) use ($clinicId,$date) {
                        $r->selectRaw('1')->from('registration_requests as rr')->whereColumn('rr.user_id','doctors.user_id')
                            ->where('rr.status','approved')->where(function ($type) use ($clinicId,$date) {
                                $type->where('rr.request_type','doctor');
                                if (DoctorClinicMembershipService::enabled()) {
                                    $type->orWhere(function ($private) use ($clinicId,$date) {
                                        $private->where('rr.request_type','private_doctor')->whereExists(function ($m) use ($clinicId,$date) {
                                            $m->selectRaw('1')->from('doctor_clinic_membership_requests as mr')
                                                ->join('clinic_doctors as cm','cm.id','=','mr.membership_id')
                                                ->whereColumn('mr.doctor_id','doctors.id')->whereColumn('mr.user_id','doctors.user_id')
                                                ->whereColumn('cm.doctor_id','doctors.id')->where('cm.clinic_id',$clinicId)
                                                ->where('mr.clinic_id',$clinicId)->where('mr.status','approved')->where('cm.status','active')
                                                ->where(fn($q)=>$q->whereNull('cm.started_at')->orWhereDate('cm.started_at','<=',$date))
                                                ->where(fn($q)=>$q->whereNull('cm.ended_at')->orWhereDate('cm.ended_at','>=',$date));
                                        });
                                    });
                                }
                            });
                    });
            });
        });
        return RegistrarDoctorBanWindow::eligibleDoctors($query, $clinicId, $date);
    }

    public function duration(): int
    {
        $duration=(int)config('doctor_appointment_availability.default_duration_minutes',30);
        return DoctorAppointmentIntervals::validDuration($duration) ? $duration : 30;
    }

    private function assertBookingDay(Clinic $clinic, string $date): void
    {
        if ($clinic->clinic_type !== Clinic::TYPE_OUTPATIENT) $this->reject('В этом разделе доступна запись только в амбулаторные клиники.');
        $zone=ClinicAppointmentTime::timezone($clinic);
        if ($date < now($zone)->toDateString() || $date > now($zone)->addDays(90)->toDateString()) {
            $this->reject('Запись доступна на ближайшие 90 дней.');
        }
        $services=$clinic->getRawOriginal('services');
        if (is_string($services) && $services!=='') $services=json_decode($services,true);
        if ($clinic->getRawOriginal('services')!==null && $clinic->getRawOriginal('services')!==''
            && (!is_array($services) || !in_array('in_person',$services,true))) {
            $this->reject('Очный приём отключён в настройках клиники.');
        }
    }

    private function context(Clinic $clinic, int $patientId, int $doctorId, string $date, bool $lock=false): array
    {
        $this->assertBookingDay($clinic,$date);
        $today=now(ClinicAppointmentTime::timezone($clinic))->toDateString();
        if ($clinic->medical_organization_id !== null && !app(RegistrationBookingEligibility::class)->clinicAllows((int)$clinic->id,$today,$date,$lock)) {
            $this->reject(RegistrationBookingEligibility::CLINIC_UNAVAILABLE);
        }
        $p=$this->patients((int)$clinic->id)->whereKey($patientId);
        if ($lock) $p->lockForUpdate();
        $patient=$p->firstOrFail();
        $membership=DB::table('patient_clinics')->where('clinic_id',$clinic->id)->where('patient_id',$patient->id)->where('is_active',true)->whereNull('detached_at');
        if ($lock) $membership->lockForUpdate();
        $link=$membership->first();
        abort_unless($link,404);
        if (PatientCareScope::isCurrentlyInpatient((int)$patient->id)) $this->reject('Амбулаторная запись во время госпитализации недоступна.');
        $d=$this->doctors((int)$clinic->id,$today)->whereKey($doctorId);
        if ($lock) $d->lockForUpdate();
        $doctor=$d->firstOrFail();
        // Never move a patient to another physician implicitly. New physician workspaces
        // require an explicit patient_clinics link to that physician.
        if ($doctor->registration_status!==null) {
            abort_unless((int)$link->doctor_id===(int)$doctor->id,403,'Пациент не прикреплён к этому врачу.');
            abort_unless($doctor->user,403);
            $profile=app(RegisteredDoctorAccess::class)->profile($doctor->user,$lock,true);
            abort_unless((int)$profile->id===(int)$doctor->id,403);
        }
        $futureLink=DB::table('clinic_doctors')->where('clinic_id',$clinic->id)->where('doctor_id',$doctor->id)
            ->where('status','active')->where(fn($q)=>$q->whereNull('started_at')->orWhereDate('started_at','<=',$date))
            ->where(fn($q)=>$q->whereNull('ended_at')->orWhereDate('ended_at','>=',$date));
        if ($lock) $futureLink->lockForUpdate();
        $future=$futureLink->first();
        abort_unless($future && $this->doctors((int)$clinic->id,$date)->whereKey($doctorId)->exists(),404);
        // A managed secondary workplace must still be the approved exact membership.
        if ($doctor->registration_status !== null) {
            $current=DB::table('clinic_doctors')->where('clinic_id',$clinic->id)->where('doctor_id',$doctor->id)
                ->where('status','active')->where(fn($q)=>$q->whereNull('started_at')->orWhereDate('started_at','<=',$today))
                ->where(fn($q)=>$q->whereNull('ended_at')->orWhereDate('ended_at','>=',$today));
            if ($lock) $current->lockForUpdate();
            $member=$current->first();
            abort_unless($member && (int)$member->id === (int)$future->id
                && DoctorClinicMembershipService::permitsMembership($doctor,(int)$clinic->id,(int)$member->id),403);
            if (DoctorClinicMembershipService::privateProfile($doctor) || DoctorClinicMembershipService::managedMembership((int)$member->id)) {
                if (!app(RegistrationBookingEligibility::class)->doctorAllows((int)$doctor->id,$today,$date,$lock)) {
                    $this->reject(RegistrationBookingEligibility::DOCTOR_UNAVAILABLE);
                }
            }
        }
        return [$patient,$doctor];
    }

    private function available(Clinic $clinic, Patient $patient, Doctor $doctor, string $date): array
    {
        $day=$this->availability->day($doctor,(int)$clinic->id,$date,$this->duration(),'in_person',true);
        $day['slots']=$this->conflicts->filterAvailableSlots($doctor,$patient,$date,$day['timezone'],$day['slots'],$this->duration());
        $day['slots']=RegistrarDoctorBanWindow::filterSlots($doctor,$date,$day['timezone'],$day['slots'],$this->duration());
        return $day;
    }

    public function slots(Clinic $clinic, int $patientId, int $doctorId, string $date): array
    {
        [$patient,$doctor]=$this->context($clinic,$patientId,$doctorId,$date);
        return $this->available($clinic,$patient,$doctor,$date);
    }

    public function book(User $user, int $clinicId, int $patientId, int $doctorId, string $local): RegistryRecord
    {
        return DB::transaction(function () use ($user,$clinicId,$patientId,$doctorId,$local) {
            // Scope and membership are rechecked on every mutation, while locked.
            $clinic=$this->access->clinic($user,$clinicId,true);
            $start=ClinicAppointmentTime::parseLocal($local,$clinic);
            $date=$start->format('Y-m-d');
            [$patient,$doctor]=$this->context($clinic,$patientId,$doctorId,$date,true);
            $duration=$this->duration();
            if (!in_array($start->format('H:i'),$this->available($clinic,$patient,$doctor,$date)['slots'],true)) {
                $this->reject('Этот интервал уже недоступен. Обновите расписание.');
            }
            $this->availability->assert($doctor,$clinicId,$start,$duration,'in_person',true);
            $this->conflicts->assertNoOverlap($doctor,$patient,$start,$duration);
            // Recheck the precise interval immediately before the first write.
            RegistrarDoctorBanWindow::assertAllowed($doctor,$start,$duration);
            $record=new RegistryRecord();
            $record->patient_id=$patient->id;
            $record->doctor_id=$doctor->id;
            $record->clinic_id=$clinicId;
            $record->appointment_format='in_person';
            $record->appointment=false;
            $record->appointment_duration_minutes=$duration;
            ClinicAppointmentTime::stamp($record,$start,$clinicId);
            $record->save();
            $this->audit($user,$record,'created');
            return $record;
        },3);
    }

    public function records(Clinic $clinic, string $date)
    {
        $zone=ClinicAppointmentTime::timezone($clinic);
        $from=ClinicAppointmentTime::parseLocalInTimezone($date.'T00:00',$zone);
        $until=$from->modify('+1 day');
        $from=$from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $until=$until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        return RegistryRecord::query()->where('registry_records.clinic_id',$clinic->id)
            ->whereExists(function($q) use($clinic) {
                $q->selectRaw('1')->from('patient_clinics as pc')->whereColumn('pc.patient_id','registry_records.patient_id')
                    ->where('pc.clinic_id',$clinic->id)->where('pc.is_active',true)->whereNull('pc.detached_at');
            })
            ->join('patients as p','p.id','=','registry_records.patient_id')->join('doctors as d','d.id','=','registry_records.doctor_id')
            ->whereRaw('COALESCE(registry_records.appointment_starts_at_utc, registry_records.for_datetime) >= ?',[$from])
            ->whereRaw('COALESCE(registry_records.appointment_starts_at_utc, registry_records.for_datetime) < ?',[$until])
            ->select('registry_records.id','registry_records.for_datetime','registry_records.appointment_starts_at_utc',
                'registry_records.appointment','registry_records.appointment_format','p.surname as patient_surname',
                'p.name as patient_name','p.patronym as patient_patronym','d.surname as doctor_surname',
                'd.name as doctor_name','d.patronym as doctor_patronym');
    }

    public function cancel(User $user, int $clinicId, int $recordId): RegistryRecord
    {
        return DB::transaction(function () use ($user,$clinicId,$recordId) {
            $clinic=$this->access->clinic($user,$clinicId,true);
            abort_unless($clinic->clinic_type===Clinic::TYPE_OUTPATIENT,403);
            $candidate=RegistryRecord::query()->whereKey($recordId)->where('clinic_id',$clinicId)->firstOrFail();
            $patient=$this->patients($clinicId)->whereKey($candidate->patient_id)->lockForUpdate()->firstOrFail();
            $link=DB::table('patient_clinics')->where('patient_id',$patient->id)->where('clinic_id',$clinicId)
                ->where('is_active',true)->whereNull('detached_at')->lockForUpdate()->first();
            abort_unless($link,404);
            Doctor::query()->whereKey($candidate->doctor_id)->lockForUpdate()->firstOrFail();
            $record=RegistryRecord::query()->whereKey($recordId)->where('clinic_id',$clinicId)
                ->where('patient_id',$patient->id)->where('doctor_id',$candidate->doctor_id)->lockForUpdate()->firstOrFail();
            $start=ClinicAppointmentTime::startInstant($record);
            abort_unless(!$record->appointment && $record->appointment_format==='in_person' && $start
                && $start->getTimestamp()>now()->timestamp,409,'Отменить можно только будущий незавершённый очный приём.');
            // A visit which already has a clinical encounter/attestation cannot be archived by a registrar.
            foreach (['medical_encounters','medical_visit_confirmations','medical_visit_events','telemedicine_room_bindings','telemedicine_provider_sessions'] as $table) {
                abort_if(DB::table($table)->where('registry_record_id',$record->id)->exists(),409,'Приём уже содержит сведения о проведении. Обратитесь к врачу.');
            }
            $record->delete();
            $this->audit($user,$record,'cancelled');
            return $record;
        },3);
    }

    private function audit(User $user, RegistryRecord $record, string $action): void
    {
        DB::table('registry_scheduling_audits')->insert(['registry_record_id'=>$record->id,'clinic_id'=>$record->clinic_id,
            'actor_user_id'=>$user->id,'action'=>$action,'created_at'=>now()]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['appointment_datetime'=>$message]);
    }
}
