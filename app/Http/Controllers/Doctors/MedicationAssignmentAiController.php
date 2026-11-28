<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateMedicationAssignmentMedGemmaJob;
use App\Models\Drug;
use App\Models\Patient;
use App\Support\LegacyMedicationContextAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class MedicationAssignmentAiController extends Controller
{
    public function start(Request $request, Patient $patient): JsonResponse
    {
        $doctor = app(LegacyMedicationContextAccess::class)->patient($request->user(), (int) $patient->id);
        $data = $request->validate([
            'patient_id' => ['required', 'integer'],
            'drug_id' => ['required', 'integer', 'min:1'],
            'dosage' => ['nullable', 'string', 'max:1000'],
            'regimen' => ['nullable', 'string', 'max:2000'],
            'dosage_unit' => ['nullable', 'string', 'max:50'],
            'drug_form' => ['nullable', 'string', 'max:255'],
        ]);
        abort_unless((int) $data['patient_id'] === (int) $patient->id, 422, 'Пациент запроса не совпадает с пациентом медкарты.');
        $drug = Drug::query()->findOrFail((int) $data['drug_id']);
        // No patient diagnosis, date of birth, narrative or client-supplied drug name.
        $context = array_intersect_key($data, array_flip(['drug_id','dosage','dosage_unit','regimen','drug_form']));
        $taskId = (string) Str::uuid();
        $userId = (int) $request->user()->id;
        $status = [
            'task_id'=>$taskId, 'status'=>'queued', 'progress'=>5, 'stage'=>'queued',
            'stage_label'=>'В очереди', 'message'=>'Подготовка справочного черновика без медицинской карты.',
            'patient_id'=>(int) $patient->id, 'user_id'=>$userId,
            'doctor_id'=>(int) $doctor->id, 'clinic_id'=>(int) $doctor->clinic_id,
            'context_version'=>GenerateMedicationAssignmentMedGemmaJob::CONTEXT_VERSION,
            'created_at'=>now()->toIso8601String(), 'updated_at'=>now()->toIso8601String(),
        ];
        $this->write($taskId, $status);
        try {
            GenerateMedicationAssignmentMedGemmaJob::dispatch($taskId, (int) $patient->id, $userId, $context,
                (int) $doctor->id, (int) $doctor->clinic_id)
                ->onConnection((string) config('medgemma.queue_connection', 'redis'))
                ->onQueue((string) config('medgemma.queue', 'medgemma'));
        } catch (Throwable) {
            // Never log a request payload or the clinical exception message.
            $this->write($taskId, array_replace($status, ['status'=>'failed','progress'=>100,'stage'=>'queue_error',
                'message'=>'Не удалось поставить задание в очередь.']));
            return response()->json(['message'=>'Не удалось запустить подготовку черновика.'], 503);
        }
        return response()->json($status, 202)->header('Cache-Control','private, no-store');
    }

    public function status(Request $request, Patient $patient, string $task): JsonResponse
    {
        $doctor = app(LegacyMedicationContextAccess::class)->patient($request->user(), (int) $patient->id);
        $status = $this->statusStore()->get(GenerateMedicationAssignmentMedGemmaJob::cacheKey($task));
        abort_unless(is_array($status) && ($status['context_version'] ?? null) === GenerateMedicationAssignmentMedGemmaJob::CONTEXT_VERSION, 404);
        abort_unless(($status['user_id'] ?? null) === (int) $request->user()->id, 403);
        abort_unless(($status['patient_id'] ?? null) === (int) $patient->id
            && ($status['doctor_id'] ?? null) === (int) $doctor->id
            && ($status['clinic_id'] ?? null) === (int) $doctor->clinic_id, 404);
        return response()->json($status)->header('Cache-Control','private, no-store');
    }

    public function generate(Request $request, Patient $patient): JsonResponse
    {
        app(LegacyMedicationContextAccess::class)->patient($request->user(), (int) $patient->id);
        return response()->json(['message'=>'Используйте фоновую подготовку справочного черновика.'], 409);
    }

    private function write(string $taskId, array $status): void
    {
        $this->statusStore()->put(GenerateMedicationAssignmentMedGemmaJob::cacheKey($taskId), $status,
            now()->addMinutes((int) config('medgemma.status_ttl_minutes',30)));
    }

    private function statusStore()
    {
        return Cache::store((string) config('medgemma.status_store','redis'));
    }
}
