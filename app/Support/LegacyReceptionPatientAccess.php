<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Legacy reception writes. Call inside the booking transaction with locked patient rows. */
final class LegacyReceptionPatientAccess
{
    public static function resolveForBooking(int $clinicId, ?int $patientId, string $snils): Patient
    {
        abort_unless($clinicId > 0 && DB::transactionLevel() > 0, 403);
        $normalized = self::normalizedSnils($snils);
        if ($normalized === null) {
            throw ValidationException::withMessages(['snils' => 'Укажите СНИЛС из 11 цифр.']);
        }

        $query = Patient::query()->without('doctor');
        if ($patientId !== null) {
            // Missing and inaccessible identifiers are intentionally indistinguishable.
            $patient = $query->whereKey($patientId)->lockForUpdate()->first();
            abort_unless($patient, 404);
            self::assertCanBookAndMayEditLegacyIdentity($patient, $clinicId);
            $stored = trim((string) $patient->getRawOriginal('snils'));
            if ($stored !== '' && self::normalizedSnils($stored) !== $normalized) {
                throw ValidationException::withMessages(['snils' => 'СНИЛС не соответствует выбранной карточке пациента.']);
            }
            return $patient;
        }

        // PostgreSQL transaction-level lock serializes same-SNILS creation through this legacy path.
        // Other patient creation entry points must implement their own identity guarantees.
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [
            'norhnaim:legacy-reception:patient-snils', $normalized,
        ]);
        $matches = $query->whereRaw("regexp_replace(snils, '[^0-9]', '', 'g') = ?", [$normalized])
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        abort_if($matches->count() > 1, 404);
        $patient = $matches->first();
        if ($patient === null) {
            return new Patient();
        }
        self::assertCanBookAndMayEditLegacyIdentity($patient, $clinicId);
        return $patient;
    }

    /** Return true only for an unambiguously owned legacy identity, not for shared memberships. */
    public static function assertCanBookAndMayEditLegacyIdentity(Patient $patient, int $clinicId): bool
    {
        abort_unless($clinicId > 0 && $patient->exists && DB::transactionLevel() > 0, 403);
        $links = DB::table('patient_clinics')->where('patient_id', $patient->getKey())
            ->orderBy('clinic_id')->lockForUpdate()->get(['clinic_id', 'is_active']);

        if ($links->isNotEmpty()) {
            // Once a modern link exists, never fall back to legacy ownership for a revoked link.
            $activeHere = $links->contains(static fn ($link): bool =>
                (int) $link->clinic_id === $clinicId
                && in_array($link->is_active, [true, 1, '1', 't', 'true'], true));
            abort_unless($activeHere, 404);
            return false;
        }

        $legacyClinicId = (int) ($patient->getRawOriginal('clinic_id') ?? 0);
        $doctorId = (int) ($patient->getRawOriginal('doctor_id') ?? 0);
        $doctorClinicId = $doctorId > 0
            ? (int) Doctor::query()->whereKey($doctorId)->value('clinic_id')
            : 0;
        // A conflicting legacy clinic/doctor association is not an authorization.
        if ($legacyClinicId > 0) {
            abort_unless($legacyClinicId === $clinicId
                && ($doctorClinicId === 0 || $doctorClinicId === $clinicId), 404);
        } else {
            abort_unless($doctorClinicId === $clinicId, 404);
        }
        return true;
    }

    private static function normalizedSnils(string $value): ?string
    {
        if (!preg_match('/^[0-9\s-]+$/D', $value)) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $value);
        return is_string($digits) && strlen($digits) === 11 ? $digits : null;
    }
}
