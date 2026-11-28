<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Clinic;
use App\Models\LabResearch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Record-level legacy boundary; the patient-level permission alone is not enough. */
final class LegacyMedicalRecordAccess
{
    public function authorize(User $user, Model $record, ?Patient $routePatient, bool $authorOnly): Patient
    {
        $patient = Patient::query()->findOrFail($record->getAttribute('patient_id'));
        abort_if($routePatient !== null && (int) $routePatient->id !== (int) $patient->id, 404);
        abort_unless(app(HospitalPatientAccess::class)->canRead($user, $patient), 404);

        $scope = new LegacyMedicalCardScope($user, $patient);
        abort_unless($scope->apply($record->newQuery())->whereKey($record->getKey())->exists(), 404);

        if ($authorOnly) {
            abort_unless($user->hasRole('doctors'), 403);
            $doctor = $user->doctor()->first();
            abort_unless($doctor && (int) $record->getAttribute('doctor_id') === (int) $doctor->id, 403);
        }

        // Old malformed result rows must not be exposed, edited or cascade-deleted
        // by a permitted request for a different patient.
        if ($record instanceof LabResearch) {
            abort_if(DB::table('lab_research_results')
                ->where('lab_research_id', $record->getKey())
                ->where(function ($query) use ($patient): void {
                    $query->whereNull('patient_id')->orWhere('patient_id', '<>', $patient->getKey());
                })->exists(), 409, 'Нарушена целостность результатов исследования. Обратитесь к администратору.');
        }

        return $patient;
    }

    /** Never substitute the doctor's current workplace into a historical printout. */
    public function historicalLabClinic(LabResearch $record): Clinic
    {
        $origin = DB::table('clinical_record_origins')
            ->where('record_type', LabResearch::class)
            ->where('record_id', $record->getKey())->first();
        $native = $record->getAttribute('clinic_id');
        if ($origin) {
            abort_unless($origin->source === 'created'
                && $origin->captured_at !== null
                && $origin->clinic_id !== null
                && (int) $origin->patient_id === (int) $record->patient_id
                && (int) $origin->doctor_id === (int) $record->doctor_id
                && ($native === null || (int) $native === (int) $origin->clinic_id), 404);
            $clinicId = (int) $origin->clinic_id;
        } else {
            abort_if($native === null, 404);
            $clinicId = (int) $native;
        }
        return Clinic::query()->whereNull('deleted_at')->findOrFail($clinicId);
    }
}
