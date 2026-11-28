<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Models\Drug;
use App\Models\Patient;
use App\Models\MedicalPrescription;
use App\Support\LegacyMedicalCardScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class MedicationAssignmentPrescriptionMetaController extends Controller
{
    public function show(
        Request $request,
        Patient $patient
    ): JsonResponse {
        $data = $request->validate([
            'drug_id' => ['required', 'integer', 'exists:drugs,id'],
        ]);

        $user = $request->user();

        $doctor = $user && method_exists($user, 'doctor')
            ? $user->doctor()->first(['id', 'clinic_id'])
            : null;

        abort_unless(
            $user && $user->hasRole('doctors') && $doctor && (int) ($doctor->clinic_id ?? 0) > 0,
            403,
            'У текущего врача не определена клиника.'
        );

        $clinicId = (int) $doctor->clinic_id;

        $drug = Drug::query()
            ->findOrFail((int) $data['drug_id']);

        $names = array_values(
            array_filter(
                array_unique([
                    trim((string) ($drug->latin_name ?? '')),
                    trim((string) ($drug->name ?? '')),
                ]),
                static fn (string $value): bool => $value !== ''
            )
        );

        $scope = new LegacyMedicalCardScope($user, $patient);
        $query = $scope->apply(MedicalPrescription::query());
        if ($names === []) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where(function ($q) use ($names): void {
                foreach ($names as $name) {
                    $q->orWhereRaw('LOWER(medical_prescriptions.generic_name) = LOWER(?)', [$name]);
                }
            });
        }

        $first = $query->toBase()
            ->orderByRaw(
                'COALESCE(medical_prescriptions.issued_at, medical_prescriptions.created_at) ASC'
            )
            ->orderBy('medical_prescriptions.id')
            ->select([
                'medical_prescriptions.id',
                'medical_prescriptions.issued_at',
                'medical_prescriptions.created_at',
                'medical_prescriptions.clinic_id',
            ])
            ->first();

        if ($first) {
            $value =
                $first->issued_at
                ?? $first->created_at;

            $date = Carbon::parse(
                $value
            )->toDateString();

            $source = 'existing_prescription';
        } else {
            $date = today()->toDateString();
            $source = 'first_prescription_today';
        }

        return response()->json([
            'patient_id' => (int) $patient->id,
            'drug_id' => (int) $drug->id,
            'clinic_id' => $clinicId,
            'starts_at' => $date,
            'source' => $source,
            'prescription_id' =>
                $first?->id
                ? (int) $first->id
                : null,
        ]);
    }
}
