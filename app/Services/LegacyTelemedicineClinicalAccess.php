<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistryRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Administrative MEDICAL restriction, not a booking restriction or a grant of clinical access. */
final class LegacyTelemedicineClinicalAccess
{
    public const UNAVAILABLE = 'Подключение временно недоступно. Обратитесь в клинику.';
    public const OLD_ROOM = 'Прежнее приглашение больше не действует. Обратитесь в клинику для новой записи.';

    /** Call with locks only inside the existing provider transaction; lock the actual decision targets. */
    public static function currentSnapshot(RegistryRecord $record, bool $lock = false): ?string
    {
        if ($lock) abort_unless(DB::transactionLevel() > 0, 500);
        if (!Schema::hasTable(RegistrationClinicalHolds::TABLE) || $record->clinic_id === null
            || (int)$record->doctor_id <= 0 || (int)$record->clinic_id < 0) return null;
        $clinicId = (int)$record->clinic_id;
        $doctorId = (int)$record->doctor_id;
        $doctors = DB::table('doctors')->where('id', $doctorId)->where('clinic_id', $clinicId);
        if ($lock) $doctors->lockForUpdate();
        if (!$doctors->first(['id'])) return null;
        $clinics = DB::table('clinics')->where('id', $clinicId)->whereNull('deleted_at');
        if ($lock) $clinics->lockForUpdate();
        $clinic = $clinics->first(['medical_organization_id', 'system_code']);
        if (!$clinic || ($clinicId === 0 && $clinic->system_code !== 'private_practice')) return null;
        // Shared legacy sentinel is never an organization. The private pilot has its own gate.
        $organizationId = $clinicId > 0 ? (int)$clinic->medical_organization_id : 0;
        if ($organizationId > 0) {
            $organizations = DB::table('medical_organizations')->where('id', $organizationId)->whereNull('deleted_at');
            if ($lock) $organizations->lockForUpdate();
            if (!$organizations->first(['id'])) return null;
        }
        if (RegistrationClinicalHolds::blocked($doctorId, $organizationId)) return null;
        return $organizationId . ':' . RegistrationClinicalHolds::revision($doctorId, $organizationId);
    }

    public static function restriction(RegistryRecord $record, ?object $session, bool $lock = false): ?string
    {
        $snapshot = self::currentSnapshot($record, $lock);
        if ($snapshot === null) return self::UNAVAILABLE;
        if (!$session) return null; // A new managed room can be prepared after an explicit release.
        if ((int)$session->registry_record_id !== (int)$record->id
            || (int)$session->patient_id !== (int)$record->patient_id
            || (int)$session->doctor_id !== (int)$record->doctor_id
            || (int)$session->clinic_id !== (int)$record->clinic_id) return self::OLD_ROOM;
        $saved = $session->clinical_hold_revision ?? null;
        // Pre-migration rooms have no snapshot: allow only if neither owner has ANY decision history.
        // Do not backfill a revision on an old room or revive an old token after release.
        if ($saved === null) return str_ends_with($snapshot, ':0:0') ? null : self::OLD_ROOM;
        return is_string($saved) && hash_equals($saved, $snapshot) ? null : self::OLD_ROOM;
    }

    public static function unmanagedAllowed(RegistryRecord $record): bool
    {
        $snapshot = self::currentSnapshot($record);
        return $snapshot !== null && str_ends_with($snapshot, ':0:0');
    }
}
