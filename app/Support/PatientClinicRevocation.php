<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Explicit inactive clinic link overrides legacy reception access. This is a deny-only guard. */
final class PatientClinicRevocation
{
    public const EVENTS = 'patient_clinic_revocation_events';
    public const VISITS = 'patient_clinic_revoked_visits';

    /** Permanent invitation barrier. No new clinical access is granted by this check. */
    public static function invitationRevoked(int $recordId): bool
    {
        abort_unless($recordId > 0, 404);
        // The service is not exposed before its migration. Existing installations
        // may deploy the code first; an incomplete schema must never revive links.
        if (!Schema::hasTable(self::VISITS)) {
            return Schema::hasTable(self::EVENTS);
        }
        return DB::table(self::VISITS)->where('registry_record_id', $recordId)->exists();
    }

    /** The column is a trusted, server-owned qualified column, never request input. */
    public static function exclude(Builder $query, int $clinicId, string $patientColumn): Builder
    {
        abort_unless($clinicId > 0, 403);
        return $query->whereNotExists(static function ($revoked) use ($clinicId, $patientColumn): void {
            $revoked->selectRaw('1')->from('patient_clinics as revoked_pc')
                ->whereColumn('revoked_pc.patient_id', $patientColumn)
                ->where('revoked_pc.clinic_id', $clinicId)
                ->where('revoked_pc.is_active', false);
        });
    }

    public static function assertNotRevoked(int $patientId, int $clinicId): void
    {
        abort_unless($patientId > 0 && $clinicId > 0, 404);
        abort_if(self::isRevoked($patientId, $clinicId), 404);
    }

    public static function isRevoked(int $patientId, int $clinicId): bool
    {
        // The sentinel for private practice is not a clinic membership.
        abort_unless($patientId > 0 && $clinicId > 0, 404);
        return DB::table('patient_clinics')->where('patient_id', $patientId)
            ->where('clinic_id', $clinicId)->where('is_active', false)->exists();
    }
}
