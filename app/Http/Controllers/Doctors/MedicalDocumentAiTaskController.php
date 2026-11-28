<?php

declare(strict_types=1);

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Models\AiMedicalDocumentTask;
use App\Models\Patient;
use App\Support\HospitalPatientAccess;
use App\Support\LegacyMedicalDocumentAiBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MedicalDocumentAiTaskController extends Controller
{
    public function store(Request $request, Patient $patient, HospitalPatientAccess $access): JsonResponse
    {
        abort_unless($request->user() && $access->canRead($request->user(), $patient),403);
        // The old task schema cannot prove the original clinical context.
        return LegacyMedicalDocumentAiBoundary::unavailable();
    }

    public function show(Request $request, Patient $patient, AiMedicalDocumentTask $task): JsonResponse
    {
        $this->authorizeTask($request,$patient,$task);
        // Previous output could include documents from another clinical context.
        return LegacyMedicalDocumentAiBoundary::unavailable();
    }

    public function cancel(Request $request, Patient $patient, AiMedicalDocumentTask $task): JsonResponse
    {
        $this->authorizeTask($request,$patient,$task);
        AiMedicalDocumentTask::query()->whereKey($task->id)
            ->whereIn('status',[AiMedicalDocumentTask::STATUS_QUEUED,AiMedicalDocumentTask::STATUS_RUNNING])
            ->update(['status'=>AiMedicalDocumentTask::STATUS_CANCELLED,'cancel_requested_at'=>now(),'finished_at'=>now()]);
        return response()->json(['ok'=>true,'status'=>$task->fresh()->status])
            ->header('Cache-Control','private, no-store');
    }

    public function confirmAnamneses(Request $request, Patient $patient, AiMedicalDocumentTask $task, HospitalPatientAccess $access): JsonResponse
    {
        $this->authorizeTask($request,$patient,$task);
        abort_unless($request->user() && $access->canEdit($request->user(),$patient),403);
        // No writing records based on an unscoped historical result.
        return LegacyMedicalDocumentAiBoundary::unavailable();
    }

    private function authorizeTask(Request $request, Patient $patient, AiMedicalDocumentTask $task): void
    {
        abort_unless($request->user() && (int)$task->patient_id === (int)$patient->id
            && (int)$task->user_id === (int)$request->user()->id,404);
    }
}
