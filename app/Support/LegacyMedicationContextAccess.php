<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientCondition;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Explicit transitional boundary. Never resolves a workplace from client input. */
final class LegacyMedicationContextAccess
{
    public function doctor(?User $user): Doctor
    {
        $doctor = app(LegacyPrescriptionAccess::class)->doctor($user);
        abort_unless($doctor->registration_status === null || $doctor->registration_status === 'approved', 403);
        $clinicId = (int) $doctor->clinic_id;
        $clinic = Clinic::query()->whereKey($clinicId)->whereNull('deleted_at')
            ->where('registration_status', 'active')->firstOrFail();
        abort_if($clinicId === 0 && $clinic->system_code !== 'private_practice', 403);
        $memberships = DB::table('clinic_doctors')->where('clinic_id', $clinicId)
            ->where('doctor_id', $doctor->id)->pluck('status');
        abort_if($memberships->isNotEmpty() && !$memberships->contains('active'), 403);
        return $doctor;
    }

    public function patient(?User $user, int $patientId): Doctor
    {
        $doctor = $this->doctor($user);
        app(LegacyPrescriptionAccess::class)->patient($doctor, $patientId);
        return $doctor;
    }

    /** Only the physician's own active conditions with a matching, captured origin.
     * Unknown origins are excluded, not interpreted as negative findings.
     */
    public function conditions(Doctor $doctor, Patient $patient): Builder
    {
        $query = PatientCondition::query()->where('patient_conditions.patient_id', $patient->id)
            ->where('patient_conditions.status', 'active');
        if (!Schema::hasTable('clinical_record_origins') || !$doctor->user_id || $doctor->clinic_id === null) {
            return $query->whereRaw('1 = 0');
        }
        return $query->where('patient_conditions.created_by', $doctor->user_id)
            ->whereExists(function ($origin) use ($doctor): void {
                $origin->selectRaw('1')->from('clinical_record_origins as origin')
                    ->where('origin.record_type', PatientCondition::class)
                    ->whereColumn('origin.record_id', 'patient_conditions.id')
                    ->whereColumn('origin.patient_id', 'patient_conditions.patient_id')
                    ->whereColumn('origin.user_id', 'patient_conditions.created_by')
                    ->where('origin.doctor_id', $doctor->id)
                    ->where('origin.clinic_id', $doctor->clinic_id)
                    ->where('origin.source', 'created')->whereNotNull('origin.captured_at');
            });
    }
}
