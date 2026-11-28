<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Anamnesis;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Epicrisis;
use App\Models\InstrumentalResearch;
use App\Models\LabResearch;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Models\PatientMedicationAssignment;
use App\Support\LegacyMedicalRecordAccess;
use App\Support\LegacyPrescriptionAccess;
use App\Support\PatientClinicRevocation;
use App\Services\RegistrationClinicalHolds;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;
use Symfony\Component\HttpFoundation\Response;

/** Attach only to explicitly listed legacy endpoints, after route model binding. */
final class LegacyMedicalRecordBoundary
{
    private const RECORD_TYPES = [
        'anamnesis' => Anamnesis::class,
        'epicrisis' => Epicrisis::class,
        'document' => MedicineDocument::class,
        'labResearch' => LabResearch::class,
        'instrumentalResearch' => InstrumentalResearch::class,
        'assignment' => PatientMedicationAssignment::class,
    ];

    public function handle(Request $request, Closure $next, string $parameter, string $mode): Response
    {
        abort_unless(in_array($mode, ['read', 'author'], true), 403);
        $user = $request->user();
        abort_unless($user, 403);
        $class = self::RECORD_TYPES[$parameter] ?? null;
        $record = $request->route($parameter);
        abort_unless($class && $record instanceof $class, 404);
        $patient = $request->route('patient');
        abort_unless($patient === null || $patient instanceof Patient, 404);
        app(LegacyMedicalRecordAccess::class)->authorize($user, $record, $patient, $mode === 'author');

        // Read routes (including explicitly read-only acknowledgement markers) retain their
        // original scope. Only author mutations are new medical actions in this middleware.
        $response = $mode==='author' && !$request->isMethodSafe()
            ? $this->write($request,$next,$parameter,$record,$patient)
            : $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    private function write(Request $request, Closure $next, string $parameter, Model $record, ?Patient $routePatient): Response
    {
        $user=$request->user();
        $candidate=app(LegacyPrescriptionAccess::class)->doctor($user);
        DB::beginTransaction();
        try {
            $doctor=Doctor::query()->whereKey($candidate->id)->where('user_id',$user->id)
                ->lockForUpdate()->firstOrFail();
            abort_if($doctor->clinic_id===null,403);
            $clinic=Clinic::query()->whereKey($doctor->clinic_id)->whereNull('deleted_at')
                ->lockForUpdate()->firstOrFail();
            $patient=Patient::query()->without('doctor')->whereKey($record->getAttribute('patient_id'))
                ->lockForUpdate()->firstOrFail();
            abort_if($routePatient && (int)$routePatient->id!==(int)$patient->id,404);
            if ((int) $clinic->id > 0) {
                PatientClinicRevocation::assertNotRevoked((int) $patient->id, (int) $clinic->id);
            }
            $fresh=$record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            // Recheck the record, author and historical scope on the fresh locked rows.
            app(LegacyMedicalRecordAccess::class)->authorize($user,$fresh,$patient,true);
            RegistrationClinicalHolds::assertLegacyAllowed($doctor,$clinic);
            $request->route()->setParameter($parameter,$fresh);
            if ($routePatient) $request->route()->setParameter('patient',$patient);
            $response=$next($request);
            if ($response->getStatusCode()>=400) DB::rollBack();
            else DB::commit();
            return $response;
        } catch (Throwable $error) {
            DB::rollBack();
            throw $error;
        }
    }
}
