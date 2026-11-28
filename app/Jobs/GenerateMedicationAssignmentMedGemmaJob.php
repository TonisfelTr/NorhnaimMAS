<?php

namespace App\Jobs;

use App\Models\Drug;
use App\Models\User;
use App\Services\MedicationAssignmentClinicalContextService;
use App\Services\MedicationAssignmentMedGemmaService;
use App\Support\LegacyMedicationContextAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class GenerateMedicationAssignmentMedGemmaJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONTEXT_VERSION = 2;
    public int $tries = 1;
    public int $timeout = 1200;
    public bool $failOnTimeout = true;
    // Explicit defaults allow previously serialized jobs to be rejected safely.
    public ?int $doctorId = null;
    public ?int $clinicId = null;
    public ?int $contextVersion = null;

    public function __construct(public string $taskId, public int $patientId, public int $userId,
        public array $context, ?int $doctorId = null, ?int $clinicId = null)
    {
        $this->doctorId = $doctorId;
        $this->clinicId = $clinicId;
        $this->contextVersion = $doctorId !== null && $clinicId !== null ? self::CONTEXT_VERSION : null;
    }

    public static function cacheKey(string $taskId): string
    {
        return 'medgemma:medication-assignment:' . $taskId;
    }

    private function authorize(): void
    {
        abort_unless($this->contextVersion === self::CONTEXT_VERSION && $this->doctorId !== null && $this->clinicId !== null, 403);
        $actor = User::query()->findOrFail($this->userId);
        $doctor = app(LegacyMedicationContextAccess::class)->patient($actor, $this->patientId);
        abort_unless((int) $doctor->id === $this->doctorId && (int) $doctor->clinic_id === $this->clinicId, 403);
    }

    public function handle(MedicationAssignmentMedGemmaService $service, MedicationAssignmentClinicalContextService $clinicalContext): void
    {
        // Never process or republish jobs that were queued before the new boundary.
        if ($this->contextVersion !== self::CONTEXT_VERSION) {
            $this->store()->forget(self::cacheKey($this->taskId));
            return;
        }
        try {
            $this->authorize();
            $status = $this->store()->get(self::cacheKey($this->taskId));
            abort_unless(is_array($status) && ($status['context_version'] ?? null) === self::CONTEXT_VERSION
                && ($status['status'] ?? null) === 'queued'
                && ($status['user_id'] ?? null) === $this->userId && ($status['patient_id'] ?? null) === $this->patientId
                && ($status['doctor_id'] ?? null) === $this->doctorId && ($status['clinic_id'] ?? null) === $this->clinicId, 403);
            $this->write(['status'=>'running','progress'=>20,'stage'=>'reference','stage_label'=>'Справочник','message'=>'Подготовка справочных данных.']);
            $drug = Drug::query()->findOrFail((int) ($this->context['drug_id'] ?? 0));
            $context = array_intersect_key($this->context, array_flip(['dosage','dosage_unit','regimen','drug_form']));
            $context['drug_name'] = $drug->name;
            $reference = $clinicalContext->referenceForDrug((int) $drug->id);
            $fields = $service->generateReferenceDraft($context, $reference);
            $this->authorize();
            $this->write(['status'=>'completed','progress'=>100,'stage'=>'completed','stage_label'=>'Справочный черновик',
                'message'=>'Клинические сведения не анализировались. Все поля требуют проверки врача; пустые заполните вручную.',
                'result'=>['fields'=>$fields,'manual_review_fields'=>array_keys($fields),'model'=>'local-reference','draft'=>true,'reference_only'=>true],
                'completed_at'=>now()->toIso8601String()]);
        } catch (Throwable) {
            // No raw prompts, output or exception contents in cache status or logs.
            $this->failed(null);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->contextVersion !== self::CONTEXT_VERSION) {
            $this->store()->forget(self::cacheKey($this->taskId));
            return;
        }
        $this->write(['status'=>'failed','progress'=>100,'stage'=>'failed','stage_label'=>'Ошибка',
            'message'=>'Не удалось подготовить черновик или доступ к пациенту изменился.',
            'error'=>'Черновик недоступен.','failed_at'=>now()->toIso8601String()]);
    }

    private function write(array $payload): void
    {
        // Replace, never merge old cached output.
        $this->store()->put(self::cacheKey($this->taskId), $payload+[
            'task_id'=>$this->taskId,'patient_id'=>$this->patientId,'user_id'=>$this->userId,
            'doctor_id'=>$this->doctorId,'clinic_id'=>$this->clinicId,'context_version'=>self::CONTEXT_VERSION,
            'updated_at'=>now()->toIso8601String(),
        ],now()->addMinutes((int) config('medgemma.status_ttl_minutes',30)));
    }

    private function store()
    {
        return Cache::store((string) config('medgemma.status_store','redis'));
    }
}
