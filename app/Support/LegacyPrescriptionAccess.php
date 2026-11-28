<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalPrescription;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Temporary fail-closed boundary for legacy, single-context physician endpoints. */
final class LegacyPrescriptionAccess
{
    public function doctor(?User $user): Doctor
    {
        abort_unless($user && $user->hasRole('doctors'), 403);
        // Publicly registered physicians must use their explicitly scoped workspace.
        abort_if(RegistrationRequest::query()->where('user_id', $user->id)
            ->whereIn('request_type', ['doctor', 'private_doctor'])->exists(), 403);
        $doctor = $user->doctor()->first();
        abort_unless($doctor && $doctor->clinic_id !== null, 403);
        abort_unless(Clinic::query()->whereKey($doctor->clinic_id)->whereNull('deleted_at')->exists(), 403);
        return $doctor;
    }

    public function patients(Doctor $doctor): Builder
    {
        // Do not infer a positive clinic from an unrelated membership or supplied ID.
        $query = Patient::query()->where('patients.doctor_id', $doctor->id)
            ->where(fn ($q) => $q->where('patients.clinic_id', $doctor->clinic_id)->orWhereNull('patients.clinic_id'));
        // Explicit revocation overrides the old assignment; absence of a link
        // does not expand or shrink the existing legacy scope.
        if ((int) $doctor->clinic_id > 0) {
            PatientClinicRevocation::exclude($query, (int) $doctor->clinic_id, 'patients.id');
        }
        return $query;
    }

    public function patient(Doctor $doctor, int $id): Patient
    {
        return $this->patients($doctor)->whereKey($id)->firstOrFail();
    }

    public function prescription(Doctor $doctor, MedicalPrescription $prescription): void
    {
        abort_unless((int) $prescription->doctor_id === (int) $doctor->id, 404);
        // Old private-practice prescriptions intentionally had a NULL clinic_id.
        // For real clinics an unknown historical origin is not proof of access.
        $clinicId = (int) $doctor->clinic_id;
        abort_unless($clinicId === 0
            ? ($prescription->clinic_id === null || (int) $prescription->clinic_id === 0)
            : ($prescription->clinic_id !== null && (int) $prescription->clinic_id === $clinicId), 404);
        $this->patient($doctor, (int) $prescription->patient_id);
    }

    public function searchPatients(?User $user): Builder
    {
        // Preserve the explicit, privileged system-account exception only.
        if ($user && app(HospitalPatientAccess::class)->isGlobalClinicAdmin($user)) {
            return Patient::query();
        }
        return $this->patients($this->doctor($user));
    }
}
