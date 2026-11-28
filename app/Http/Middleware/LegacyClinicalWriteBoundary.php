<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\LegacyPrescriptionAccess;
use App\Support\PatientClinicRevocation;
use App\Services\RegistrationClinicalHolds;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Transitional write boundary for the six explicitly audited legacy creation routes. */
final class LegacyClinicalWriteBoundary
{
    public const CONTEXT = 'norhnaim.legacy_clinical_write_context';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $access = app(LegacyPrescriptionAccess::class);
        $candidate = $access->doctor($user);
        $routePatient = $request->route('patient');
        abort_unless($routePatient instanceof Patient, 404);
        abort_unless(Schema::hasTable('clinical_record_origins'), 503);

        DB::beginTransaction();
        try {
            // Lock the authoritative doctor and patient during record + origin creation.
            $doctor = Doctor::query()->whereKey($candidate->id)
                ->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            abort_if($doctor->clinic_id === null, 403);
            $clinicId = (int) $doctor->clinic_id;
            $clinic = Clinic::query()->whereKey($clinicId)->whereNull('deleted_at')
                ->where('registration_status', 'active')->lockForUpdate()->firstOrFail();
            abort_if($clinicId === 0 && $clinic->system_code !== 'private_practice', 403);
            $patient = $access->patients($doctor)->without('doctor')
                ->whereKey($routePatient->id)->lockForUpdate()->firstOrFail();
            if ($clinicId > 0) {
                PatientClinicRevocation::assertNotRevoked((int) $patient->id, $clinicId);
            }

            // A historical membership that is suspended or ended is not authority.
            // Accounts not yet migrated to clinic_doctors retain the legacy direct rule.
            $memberships = DB::table('clinic_doctors')->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinicId)->lockForUpdate()->get(['status']);
            abort_if($memberships->isNotEmpty() && !$memberships->contains('status', 'active'), 403);

            foreach (['patient_id' => (int) $patient->id, 'doctor_id' => (int) $doctor->id,
                'clinic_id' => $clinicId] as $key => $expected) {
                if (!$request->exists($key)) {
                    continue;
                }
                $value = $request->input($key);
                abort_unless((is_int($value) || (is_string($value) && ctype_digit($value)))
                    && (int) $value === $expected, 403);
            }
            RegistrationClinicalHolds::assertLegacyAllowed($doctor,$clinic);

            // The existing upload FormRequest expects these fields. Never trust the submitted values.
            if ($request->routeIs('doctors.patients.documents.upload')) {
                $request->merge(['patient_id' => (int) $patient->id, 'doctor_id' => (int) $doctor->id]);
            }
            $request->route()->setParameter('patient', $patient);
            $request->attributes->set(self::CONTEXT, [
                'patient_id' => (int) $patient->id,
                'user_id' => (int) $user->id,
                'doctor' => $doctor,
                'clinic' => $clinic,
            ]);
            $response = $next($request);
            // The Laravel routing pipeline can render an exception into a response.
            // Do not commit DB writes when such a response indicates failure.
            if ($response->getStatusCode() >= 400) {
                DB::rollBack();
            } else {
                DB::commit();
            }
            return $response;
        } catch (Throwable $error) {
            DB::rollBack();
            throw $error;
        } finally {
            $request->attributes->remove(self::CONTEXT);
        }
    }
}
