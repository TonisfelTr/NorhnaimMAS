<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AiMedicalDocumentTask;
use Illuminate\Http\JsonResponse;

/** The historical whole-card AI pipeline has no immutable clinic/author scope. */
final class LegacyMedicalDocumentAiBoundary
{
    public const MESSAGE = 'Автоматическое формирование медицинских документов временно недоступно: требуется разграничение клинических данных. Используйте ручное заполнение.';
    public const MODES = ['psychiatrist_conclusion','medical_extract','epicrisis','medical_certificate','continue_treatment'];

    public static function unavailable(): JsonResponse
    {
        return response()->json(['error'=>'CLINICAL_CONTEXT_UNAVAILABLE','message'=>self::MESSAGE],503)
            ->header('Cache-Control','private, no-store');
    }

    /** Do not delete or expose previous results, and never overwrite terminal tasks. */
    public static function failPending(string $taskId): void
    {
        AiMedicalDocumentTask::query()->whereKey($taskId)
            ->whereIn('status',[AiMedicalDocumentTask::STATUS_QUEUED,AiMedicalDocumentTask::STATUS_RUNNING])
            ->whereNull('cancel_requested_at')
            ->update(['status'=>AiMedicalDocumentTask::STATUS_FAILED,'error_message'=>self::MESSAGE,'finished_at'=>now()]);
    }
}
