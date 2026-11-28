<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Controllers\Doctors\NeuralNetworkController;
use App\Models\AiMedicalDocumentTask;
use App\Models\Patient;
use App\Models\User;
use App\Support\LegacyMedicalDocumentAiBoundary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

final class MedicalDocumentAiTaskRunner
{
    public function __construct(
        private readonly AnamnesisStructuringService $structurer,
        private readonly AnamnesisAnalyzeService $anamnesisAnalyzer,
    ) {
    }

    public function run(string $taskId): int
    {
        LegacyMedicalDocumentAiBoundary::failPending($taskId);
        return 0;
    }

    private function applyAnalyzerResult(
        array $document,
        Patient $patient,
        string $mode
    ): array {
        $draft = is_array($document['draft'] ?? null)
            ? $document['draft']
            : [];

        $anamnesisText = trim(
            (string) ($draft['anamnesis'] ?? '')
        );

        if ($anamnesisText === '') {
            return $document;
        }

        $analysis = $this->anamnesisAnalyzer->process(
            $anamnesisText,
            (int) $patient->id
        );

        if (
            !is_array($analysis)
            || isset($analysis['error'])
        ) {
            return $document;
        }

        $primary = $analysis['primary_diagnosis']
            ?? null;

        if (!$primary) {
            $scored = $analysis['scored'] ?? [];

            if (
                $scored
                instanceof \Illuminate\Support\Collection
            ) {
                $primary = $scored->first();
            } elseif (is_array($scored)) {
                $primary = $scored[0] ?? null;
            }
        }

        $code = trim(
            (string) data_get(
                $primary,
                'code',
                ''
            )
        );

        $title = trim(
            (string) data_get(
                $primary,
                'title',
                ''
            )
        );

        $diagnosis = implode(
            ' — ',
            array_values(
                array_filter(
                    [$code, $title],
                    static fn (string $value): bool =>
                        $value !== ''
                )
            )
        );

        if ($diagnosis !== '') {
            /*
             * Для этих трёх форм диагноз всегда определяется
             * существующим анализатором, а не свободным LLM-текстом.
             */
            $draft['diagnosis'] = $diagnosis;
        }

        if ($mode === 'psychiatrist_conclusion') {
            $matched = collect(
                $analysis['matched_symptoms'] ?? []
            )
                ->filter(
                    static fn ($row): bool =>
                        is_array($row)
                        && empty($row['negated'])
                )
                ->filter(
                    static fn (array $row): bool =>
                        trim(
                            (string) (
                                $row['sentence'] ?? ''
                            )
                        ) !== ''
                );

            $complaints = $matched
                ->pluck('title')
                ->filter(
                    static fn ($value): bool =>
                        is_string($value)
                        && trim($value) !== ''
                )
                ->map(
                    static fn (string $value): string =>
                        trim($value)
                )
                ->unique(
                    static fn (string $value): string =>
                        mb_strtolower($value)
                )
                ->take(10)
                ->implode(', ');

            if ($complaints !== '') {
                $first = mb_substr(
                    $complaints,
                    0,
                    1
                );

                $draft['complaints'] =
                    mb_strtoupper($first)
                    . mb_substr(
                        $complaints,
                        1
                    )
                    . '.';
            }
        }

        $draft['analyzer_meta'] = [
            'primary_diagnosis' => [
                'code' => $code,
                'title' => $title,
                'score' => data_get(
                    $primary,
                    'score'
                ),
            ],
            'source' => 'anamnesis_analyzer',
        ];

        $document['draft'] = $draft;

        return $document;
    }

    private function refineContinueTreatment(
        array $document,
        Patient $patient
    ): array {
        return app(
            \App\Services\ContinueTreatmentRefinementService::class
        )->refine(
            $patient,
            $document,
            $this->anamnesisAnalyzer
        );
    }

    private function cancelled(
        AiMedicalDocumentTask $task
    ): bool {
        $task->refresh();

        return $task->cancellationRequested();
    }

    private function failTask(
        AiMedicalDocumentTask $task,
        string $message
    ): void {
        $task->forceFill([
            'status' =>
                AiMedicalDocumentTask::STATUS_FAILED,
            'error_message' => $message,
            'finished_at' => now(),
        ])->save();
    }
}
