<?php

namespace App\Observers;

use App\Models\PatientClinic;
use App\Models\RegistryRecord;

class RegistryRecordObserver
{
    public function created(RegistryRecord $record): void
    {
        $patientId = (int) $record->patient_id;
        $clinicId = (int) $record->clinic_id;

        if ($patientId <= 0 || $clinicId <= 0 || $record->trashed()) {
            return;
        }

        // A first authorized appointment may establish a clinic link. An existing
        // link (including a revoked one) is never modified by an appointment event.
        // The unique patient/clinic key resolves competing first inserts safely.
        // Do not assign a treating doctor or change the patient's primary clinic here.
        $now = now();
        PatientClinic::query()->insertOrIgnore([
            'patient_id' => $patientId,
            'clinic_id' => $clinicId,
            'doctor_id' => null,
            'is_primary' => false,
            'is_active' => true,
            'attached_at' => $now,
            'detached_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
