<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\RegistryRecord;
use App\Models\User;

final class ReceptionRecordAccess
{
    public static function assertAllowed(mixed $user, RegistryRecord $record): void
    {
        abort_unless($user instanceof User && !$user->hasRole('admins'), 403);
        $doctor = $user->doctor()->first();
        $nurse = $user->nurse()->first();
        $clinicId = (int) ($doctor?->clinic_id ?? 0) ?: (int) ($nurse?->clinic_id ?? 0);

        abort_unless(self::matches(
            $clinicId, (int) ($doctor?->getKey() ?? 0),
            (int) ($record->clinic_id ?? 0), (int) ($record->doctor_id ?? 0)
        ), 403, 'Нет доступа к этой записи регистратуры.');

        if ((int) $record->clinic_id > 0) {
            PatientClinicRevocation::assertNotRevoked((int) $record->patient_id, (int) $record->clinic_id);
        }
    }

    // A clinic appointment belongs to its clinic. A clinic-less record belongs
    // to its assigned doctor. Missing identity cannot grant access.
    public static function matches(int $clinicId, int $doctorId, int $recordClinicId, int $recordDoctorId): bool
    {
        if ($recordClinicId > 0) {
            return $clinicId > 0 && $clinicId === $recordClinicId;
        }

        return $doctorId > 0 && $doctorId === $recordDoctorId;
    }
}
