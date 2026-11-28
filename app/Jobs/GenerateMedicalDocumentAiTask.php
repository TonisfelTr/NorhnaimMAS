<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Http\Controllers\Doctors\NeuralNetworkController;
use App\Models\AiMedicalDocumentTask;
use App\Models\Patient;
use App\Models\User;
use App\Support\LegacyMedicalDocumentAiBoundary;
use App\Services\AnamnesisStructuringService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

final class GenerateMedicalDocumentAiTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 900;
    public bool $failOnTimeout = true;

    public function __construct(public string $taskId)
    {
        $this->onConnection('rabbitmq');
        $this->onQueue((string) config('ai_documents.queue', 'ai-documents'));
    }

    public function handle(): void
    {
        LegacyMedicalDocumentAiBoundary::failPending($this->taskId);
    }

    private function failTask(
        AiMedicalDocumentTask $task,
        string $message
    ): void {
        $task->forceFill([
            'status' => AiMedicalDocumentTask::STATUS_FAILED,
            'error_message' => $message,
            'finished_at' => now(),
        ])->save();
    }
}
