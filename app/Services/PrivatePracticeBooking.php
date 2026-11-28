<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\ClinicScheduleException;
use App\Models\Doctor;
use App\Models\EmployeeVacation;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentIntervals as Intervals;
use App\Support\DoctorAppointmentTimezone;
use App\Support\PatientCareScope;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PrivatePracticeBooking
{
    public function __construct(
        private readonly RegisteredPrivateDoctorAccess $access,
        private readonly RegistryAppointmentConflictService $conflicts,
        private readonly PatientMonthlyAppointmentLimit $monthlyLimit,
    ) {}

    public function patient(User $user, bool $lock = false): Patient
    {
        abort_unless($user->hasRole('patients') && $user->hasVerifiedEmail(),403);
        abort_if(Banned::query()->active()->where('user_id',$user->id)->exists(),403);
        $query = $user->patient()->without('doctor')->limit(2);
        if ($lock) $query->lockForUpdate();
        $patients = $query->get();
        abort_unless($patients->count() === 1,403,'Сначала привяжите собственную медицинскую карту в профиле пациента.');
        return $patients->first();
    }

    public function assertOutpatient(Patient $patient): void
    {
        if (PatientCareScope::isCurrentlyInpatient((int)$patient->id)) {
            $this->reject('Во время госпитализации амбулаторная запись недоступна.');
        }
    }

    public function provider(int $doctorId, bool $lock = false): array
    {
        $doctor = Doctor::query()->whereKey($doctorId)->where('private_booking_enabled',true)->firstOrFail();
        $user = $doctor->user;
        abort_unless($user,404);
        try {
            $context = $this->access->context($user,$lock);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 403) abort(404,'Запись к врачу недоступна.');
            throw $e;
        }
        abort_unless((int)$context['doctor']->id === $doctorId && $context['doctor']->private_booking_enabled,404);
        if (RegistrationBookingEligibility::enabled()) {
            $today=now(DoctorAppointmentTimezone::resolve($context['doctor']))->toDateString();
            abort_unless(app(RegistrationBookingEligibility::class)->doctorAllows($doctorId,$today,$today,$lock),404,'Запись к врачу недоступна.');
            // The private provider already checked the actual organization and license. Use the doctor's local date too.
            $license=$context['license'];
            abort_if(trim((string)$license->license_number)===''
                || ($license->issued_at!==null && substr((string)$license->issued_at,0,10)>$today)
                || ($license->valid_until!==null && substr((string)$license->valid_until,0,10)<$today),404,'Запись к врачу недоступна.');
        }
        return $context;
    }

    /** Booking-only gate. Existing appointments and pilot video/protocol provider checks are unchanged. */
    public function newBookingProvider(int $doctorId,bool $lock=false): array
    {
        $context=$this->provider($doctorId,$lock);
        abort_if(app(RegistrationBookingHolds::class)->privateBlocked($context) || app(RegistrationClinicalHolds::class)->privateBlocked($context),404,'Запись к врачу недоступна.');
        return $context;
    }

    /** Permission belongs to the active private-practice membership, not the legacy doctors flag. */
    public function telemedicinePermission(Doctor $doctor, ?string $date = null): bool
    {
        if (config('private_telemedicine.booking_enabled') !== true || !DoctorAppointmentTimezone::explicit($doctor)) return false;
        return PrivateTelemedicinePermissions::activeGrantId($doctor,$date)!==null;
    }

    /** Deliberately limited follow-up pilot: an active attachment and a completed in-person visit by this doctor. */
    public function allowsTelemedicine(array $context, Patient $patient, ?string $date = null): bool
    {
        $doctor=$context['doctor'];
        if (!$doctor->private_booking_enabled || !$doctor->private_telemedicine_booking_enabled
            || !$this->telemedicinePermission($doctor) || ($date!==null && !$this->telemedicinePermission($doctor,$date))) return false;
        if (!DB::table('private_practice_patients')->where('patient_id',$patient->id)->where('doctor_id',$doctor->id)
            ->where('is_active',true)->exists()) return false;
        return DB::table('registry_records as r')->join('medical_encounters as me','me.registry_record_id','=','r.id')
            ->where('r.clinic_id',0)->where('r.doctor_id',$doctor->id)->where('r.patient_id',$patient->id)
            ->where('r.appointment_format','in_person')->whereNull('r.deleted_at')
            ->whereNotNull('r.appointment_starts_at_utc')->where('r.appointment_starts_at_utc','<=',now('UTC')->format('Y-m-d H:i:sP'))
            ->where('me.created_by_user_id',$doctor->user_id)->where('me.updated_by_user_id',$doctor->user_id)
            ->where('me.attendance_status','present')->where('me.consultation_status','completed')
            ->whereNotNull('me.completed_at')->where('me.completed_at','<=',now())->exists();
    }

    /** New private remote bookings must not enter the old clinic-provider workflow. */
    public static function excludePilotRecords(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($scope): void {
            $scope->whereNull('registry_records.clinic_id')->orWhere('registry_records.clinic_id','<>',0)
                ->orWhere('registry_records.private_online_booking',false)
                ->orWhereNull('registry_records.appointment_format')->orWhere('registry_records.appointment_format','<>','telemedicine');
        });
    }

    public function duration(): int
    {
        $minutes = (int)config('doctor_appointment_availability.default_duration_minutes',30);
        return Intervals::validDuration($minutes) ? $minutes : 30;
    }

    public function slots(array $context, Patient $patient, string $date): array
    {
        if (app(RegistrationBookingHolds::class)->privateBlocked($context) || app(RegistrationClinicalHolds::class)->privateBlocked($context)) return [];
        $doctor = $context['doctor'];
        $zone = DoctorAppointmentTimezone::resolve($doctor);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone($zone));
        $today = now($zone)->toDateString();
        if (!$day || $day->format('Y-m-d') !== $date || $date < $today || $date > now($zone)->addDays(30)->toDateString()) return [];
        $license = $context['license'];
        if (RegistrationBookingEligibility::enabled()
            && !app(RegistrationBookingEligibility::class)->doctorAllows((int)$doctor->id,$today,$date)) return [];
        if ($date > substr((string)$doctor->getRawOriginal('accreditation_valid_until'),0,10)
            || ($license->valid_until !== null && $date > substr((string)$license->valid_until,0,10))) return [];
        if (!DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->id)->where('status','active')
            ->where(fn ($q)=>$q->whereNull('started_at')->orWhereDate('started_at','<=',$date))
            ->where(fn ($q)=>$q->whereNull('ended_at')->orWhereDate('ended_at','>=',$date))->exists()) return [];
        if (EmployeeVacation::query()->where('employee_type','doctor')->where('employee_id',$doctor->id)
            ->where('status','approved')->whereDate('date_from','<=',$date)->whereDate('date_to','>=',$date)->exists()) return [];
        // Existing exceptional dates in the shared private context are not interpreted as
        // a clinic schedule. Conservatively close affected days until a dedicated editor exists.
        foreach (ClinicScheduleException::query()->where('clinic_id',0)->whereDate('date_from','<=',$date)->whereDate('date_to','>=',$date)->get() as $rule) {
            if ($rule->scope !== 'doctors' || in_array((int)$doctor->id,array_map('intval',(array)$rule->target_ids),true)) return [];
        }
        $rows = $this->access->schedules($doctor)->where('day_number',(int)$day->format('N'))->where('enabled',true)->get();
        if ($rows->count() !== 1) return [];
        $from = Intervals::parseClock($rows->first()->start_time);
        $until = Intervals::parseClock($rows->first()->end_time);
        $duration = $this->duration();
        if ($from === null || $until === null || $from >= $until) return [];
        if ($this->monthlyLimit->usageForTimezone($patient,$zone,$date)['remaining'] <= 0) return [];
        $slots=[];
        for ($minute=$from;$minute+$duration<=$until;$minute+=$duration) {
            $clock=Intervals::formatClock($minute);
            try {
                $start=ClinicAppointmentTime::parseLocalInTimezone($date.'T'.$clock,$zone);
                $end=ClinicAppointmentTime::parseLocalInTimezone($date.'T'.Intervals::formatClock($minute+$duration),$zone);
            } catch (ValidationException) { continue; }
            // Reject DST jumps and ambiguous local clock times rather than moving a visit.
            if ($start->getTimestamp()<=now()->timestamp || $end->getTimestamp()-$start->getTimestamp()!==$duration*60) continue;
            $slots[]=$clock;
        }
        return $this->conflicts->filterAvailableSlots($doctor,$patient,$date,$zone,$slots,$duration);
    }

    public function book(User $user, int $doctorId, string $local, string $format = 'in_person'): RegistryRecord
    {
        if (!in_array($format,['in_person','telemedicine'],true)) $this->reject('Недопустимый формат записи.');
        return DB::transaction(function () use ($user,$doctorId,$local,$format): RegistryRecord {
            // Same patient -> doctor lock order as existing clinic self-booking.
            $patient=$this->patient($user,true);
            $this->assertOutpatient($patient);
            $context=$this->newBookingProvider($doctorId,true);
            $doctor=$context['doctor'];
            $timezone=DoctorAppointmentTimezone::resolve($doctor);
            $start=ClinicAppointmentTime::parseLocalInTimezone($local,$timezone);
            $date=$start->format('Y-m-d');
            if ($format==='telemedicine' && !$this->allowsTelemedicine($context,$patient,$date)) {
                throw ValidationException::withMessages(['appointment_format'=>'Дистанционная запись недоступна: требуется разрешение, открытая запись и собственный состоявшийся очный приём.']);
            }
            if (!in_array($start->format('H:i'),$this->slots($context,$patient,$date),true)) {
                $this->reject('Выбранное время недоступно. Выберите другой свободный интервал.');
            }
            $duration=$this->duration();
            $this->conflicts->assertNoOverlap($doctor,$patient,$start,$duration);
            $key=['patient_id'=>$patient->id,'doctor_id'=>$doctor->id];
            $membership=DB::table('private_practice_patients')->where($key)->lockForUpdate()->first();
            // Explicit self-booking consent permits a new or renewed attachment only
            // to this doctor; no legacy patient/clinic assignment is overwritten.
            if ($format==='telemedicine' && (!$membership || !$membership->is_active)) {
                abort(409,'Прикрепление к врачу больше не действует.');
            }
            if (!$membership) {
                DB::table('private_practice_patients')->insert($key+['is_active'=>true,'source'=>'self_booking',
                    'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            } elseif (!$membership->is_active) {
                DB::table('private_practice_patients')->where($key)->update(['is_active'=>true,'source'=>'self_booking',
                    'attached_at'=>now(),'detached_at'=>null,'updated_at'=>now()]);
            }
            $record=new RegistryRecord();
            $record->patient_id=$patient->id;
            $record->doctor_id=$doctor->id;
            $record->clinic_id=0;
            $record->appointment_format=$format;
            $record->appointment=false;
            $record->private_online_booking=true;
            $record->appointment_duration_minutes=$duration;
            ClinicAppointmentTime::stamp($record,$start,0,$timezone);
            $record->save();
            if ($format==='telemedicine') {
                DB::table('registry_scheduling_audits')->insert(['registry_record_id'=>$record->id,'clinic_id'=>0,
                    'actor_user_id'=>$user->id,'action'=>'created','created_at'=>now()]);
            }
            return $record;
        },3);
    }

    public function cancel(User $user, int $recordId): void
    {
        DB::transaction(function () use ($user,$recordId): void {
            $patient=$this->patient($user,true);
            $record=RegistryRecord::query()->whereKey($recordId)->where('patient_id',$patient->id)
                ->where('clinic_id',0)->where('private_online_booking',true)->lockForUpdate()->firstOrFail();
            $start=ClinicAppointmentTime::startInstant($record);
            abort_unless(!$record->appointment && $start && $start->getTimestamp()>now()->timestamp,409,'Этот приём нельзя отменить онлайн.');
            $record->delete();
            if ($record->appointment_format==='telemedicine') {
                DB::table('registry_scheduling_audits')->insert(['registry_record_id'=>$record->id,'clinic_id'=>0,
                    'actor_user_id'=>$user->id,'action'=>'cancelled','created_at'=>now()]);
            }
        },3);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['appointment_datetime'=>$message]);
    }
}
