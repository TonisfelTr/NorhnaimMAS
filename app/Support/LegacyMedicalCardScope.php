<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Anamnesis;
use App\Models\Clinic;
use App\Models\Epicrisis;
use App\Models\InstrumentalResearch;
use App\Models\LabResearch;
use App\Models\MedicalPrescription;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Models\PatientMedicationAssignment;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;

/** Transitional read boundary for the legacy card, not a general clinical authorization policy. */
final class LegacyMedicalCardScope
{
    private const TYPES = [
        Anamnesis::class, Epicrisis::class, InstrumentalResearch::class,
        LabResearch::class, MedicalPrescription::class, MedicineDocument::class,
        PatientMedicationAssignment::class,
    ];

    private ?int $clinicId = null;
    private ?int $doctorId = null;
    private bool $systemReader = false;

    public function __construct(private readonly User $viewer, private readonly Patient $patient)
    {
        $access = app(HospitalPatientAccess::class);
        abort_unless($access->canRead($viewer, $patient), 403);
        $this->systemReader = $access->isGlobalClinicAdmin($viewer);
        if ($this->systemReader) {
            return;
        }

        // New physicians use RegisteredClinicalAccess and explicit context routes.
        if (RegistrationRequest::query()->where('user_id', $viewer->id)
            ->whereIn('request_type', ['doctor', 'private_doctor'])->exists()) {
            return;
        }
        if ($viewer->hasRole('doctors')) {
            $doctor = $viewer->doctor()->first();
            if ($doctor && $doctor->clinic_id !== null) {
                $this->doctorId = (int) $doctor->id;
                $this->clinicId = (int) $doctor->clinic_id;
            }
        }
        if ($this->clinicId === null && $viewer->hasAnyRole(['nurse', 'nurses', 'doctors'])) {
            $nurse = $viewer->nurse()->first();
            if ($nurse && (int) $nurse->clinic_id > 0) {
                $this->clinicId = (int) $nurse->clinic_id;
            }
        }
        if ($this->clinicId !== null && !Clinic::query()->whereKey($this->clinicId)->whereNull('deleted_at')->exists()) {
            $this->clinicId = null;
        }
    }

    public function apply(Builder $query): Builder
    {
        $model = $query->getModel();
        $type = get_class($model);
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported legacy medical record type');
        }
        $table = $model->getTable();
        $query->where($table.'.patient_id', $this->patient->getKey());
        if (!Schema::hasTable('clinical_record_origins')) {
            return $query->whereRaw('1 = 0');
        }

        // Even the historical system reader must use a separate audited route
        // for newly registered records. Do not emit links to legacy edit/download handlers.
        $origin = static function (QueryBuilder $q) use ($table, $type): void {
            $q->selectRaw('1')->from('clinical_record_origins as origin')
                ->where('origin.record_type', $type)
                ->whereColumn('origin.record_id', $table.'.id');
        };
        $query->whereNotExists(static function (QueryBuilder $q) use ($origin): void {
            $origin($q);
            $q->where('origin.source', 'registered_context');
        });
        if ($this->systemReader) {
            return $query;
        }
        if ($this->clinicId === null) {
            return $query->whereRaw('1 = 0');
        }

        $clinicId = $this->clinicId;
        if ($clinicId > 0) {
            // Recheck the actual record context at query execution, even if a different
            // staff profile provided patient-level access or the scope was built earlier.
            PatientClinicRevocation::exclude($query, $clinicId, $table.'.patient_id');
        }
        if ($clinicId === 0) {
            // A shared sentinel is never a tenant. Require the actual author.
            if ($this->doctorId === null) {
                return $query->whereRaw('1 = 0');
            }
            $query->where($table.'.doctor_id', $this->doctorId);
        }
        $nativeClinic = Schema::hasColumn($table, 'clinic_id');
        if ($nativeClinic) {
            // NULL is not proof of private practice or of a real clinic.
            $query->where($table.'.clinic_id', $clinicId);
        }

        return $query->where(function (Builder $allowed) use ($origin, $table, $clinicId, $nativeClinic): void {
            $allowed->whereExists(static function (QueryBuilder $q) use ($origin, $table, $clinicId, $nativeClinic): void {
                $origin($q);
                $q->whereColumn('origin.patient_id', $table.'.patient_id')
                    ->whereColumn('origin.doctor_id', $table.'.doctor_id')
                    ->where('origin.clinic_id', $clinicId)
                    ->where('origin.source', 'created')
                    ->whereNotNull('origin.captured_at');
                if (!$nativeClinic) {
                    $q->whereNotNull('origin.user_id');
                }
            });
            if ($nativeClinic) {
                // Legacy rows with a stored workplace but no provenance are
                // permitted; an existing conflicting origin cannot be ignored.
                $allowed->orWhereNotExists($origin);
            }
        });
    }
}
