<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\LabResearch;
use App\Models\MedicalEncounter;
use App\Models\Patient;
use App\Models\PatientCondition;
use App\Models\PatientMedicationAssignment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Read-only evidence for physician review. No drug selection or generated dosing. */
final class RegisteredClinicalContextReview
{
    private const LIMIT = 50;

    public const CHECKS = [
        'allergies' => 'Уточнить аллергии и непереносимость препаратов',
        'conditions' => 'Сверить сопутствующие заболевания и противопоказания',
        'medications' => 'Сверить полный список препаратов и взаимодействия',
        'labs' => 'Проверить актуальность необходимых исследований',
        'diagnosis' => 'Подтвердить диагноз и показания по актуальной инструкции',
        'special' => 'Уточнить особые состояния и индивидуальные ограничения',
    ];

    /** Require an exact captured origin AND the visit where it was recorded.
     * Legacy snapshots and origins without an explicit visit are deliberately excluded.
     */
    private function evidence(string $table, string $type, array $context, Patient $patient): Builder
    {
        $doctor = $context['doctor'];
        $uid = $doctor->user_id;
        $cid = $context['clinicId'];
        return DB::table($table.' as r')
            ->join('clinical_record_origins as o', function ($join) use ($type) {
                $join->on('o.record_id', '=', 'r.id')->where('o.record_type', $type);
            })
            ->join('registry_records as v', 'v.id', '=', 'o.registry_record_id')
            ->join('medical_encounters as e', 'e.registry_record_id', '=', 'v.id')
            ->where('r.patient_id', $patient->id)->where('o.patient_id', $patient->id)
            ->where('o.doctor_id', $doctor->id)->where('o.clinic_id', $cid)->where('o.user_id', $uid)
            ->where('o.source', 'registered_context')->whereNotNull('o.captured_at')
            ->where('v.patient_id', $patient->id)->where('v.doctor_id', $doctor->id)->where('v.clinic_id', $cid)
            ->whereNull('v.deleted_at')->where('v.appointment_format', 'in_person')
            ->where('e.created_by_user_id', $uid)->where('e.updated_by_user_id', $uid)
            ->where('e.attendance_status', 'present')->where('e.consultation_status', 'completed')
            ->whereNotNull('e.completed_at');
    }

    /** Called only after the controller has locked and authorized the context, patient and encounter. */
    public function snapshot(array $context, Patient $patient, MedicalEncounter $encounter): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $doctor = $context['doctor'];
        $uid = $doctor->user_id;
        $cid = $context['clinicId'];
        $today = now($context['timezone'])->toDateString();
        $conditions = $this->evidence('patient_conditions', PatientCondition::class, $context, $patient)
            ->join('clinical_conditions as c', 'c.id', '=', 'r.condition_id')
            ->where('r.created_by', $uid)->where('r.status', 'active')
            ->where(fn ($q) => $q->whereNull('r.started_at')->orWhereDate('r.started_at', '<=', $today))
            ->where(fn ($q) => $q->whereNull('r.ended_at')->orWhereDate('r.ended_at', '>=', $today))
            ->orderByDesc('r.id')->limit(self::LIMIT + 1)->get(['r.id','r.condition_id','c.name','r.started_at','r.updated_at']);
        $medications = $this->evidence('patient_medication_assignments', PatientMedicationAssignment::class, $context, $patient)
            ->where('r.doctor_id', $doctor->id)->where('r.clinic_id', $cid)->where('r.created_by_user_id', $uid)
            ->where('r.status', 'active')->whereNull('r.completed_at')->whereNull('r.cancelled_at')
            ->whereDate('r.starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('r.ends_on')->orWhereDate('r.ends_on', '>=', $today))
            ->orderByDesc('r.id')->limit(self::LIMIT + 1)->get(['r.id','r.drug_id','r.drug_name_snapshot','r.dosage','r.dosage_unit','r.schedule','r.starts_on','r.ends_on','r.updated_at']);
        $labs = $this->evidence('lab_researches', LabResearch::class, $context, $patient)
            ->where('r.doctor_id', $doctor->id)->where('r.status', 'ready')
            ->whereNotNull('r.research_date')->whereDate('r.research_date', '<=', $today)
            ->join('lab_research_results as x', function ($join) {
                $join->on('x.lab_research_id', '=', 'r.id')->on('x.patient_id', '=', 'r.patient_id');
            })->join('lab_parameters as p', 'p.id', '=', 'x.lab_parameter_id')
            // Corrupt research cannot be partially presented as a verified result.
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('lab_research_results as bad')->whereColumn('bad.lab_research_id', 'r.id')
                    ->where(fn ($q) => $q->whereNull('bad.patient_id')->orWhereColumn('bad.patient_id', '<>', 'r.patient_id'));
            })
            ->orderByDesc('r.research_date')->orderByDesc('x.id')->limit(self::LIMIT + 1)
            ->get(['x.id','r.research_date','r.sample_type','p.name','p.unit','x.value','x.updated_at']);
        $sections = [];
        $truncated = [];
        foreach (compact('conditions','medications','labs') as $name => $rows) {
            $truncated[$name] = $rows->count() > self::LIMIT;
            $sections[$name] = $rows->take(self::LIMIT)->map(fn ($row) => (array) $row)->values()->all();
        }
        return $sections + [
            'diagnosis_code' => (string) $encounter->diagnosis_code,
            'diagnosis_title' => (string) $encounter->diagnosis_title,
            'encounter_updated_at' => (string) $encounter->getRawOriginal('updated_at'),
            'truncated' => $truncated,
            'clinical_context_complete' => false,
        ];
    }

    /** The model sees only presence flags, not medical records, names, IDs, values or free text.
     * It can reorder the fixed checklist, never remove a check or supply new clinical text.
     */
    public function checklistOrder(array $snapshot, ?array $medicationFlags = null): ?array
    {
        $flag = $medicationFlags === null ? 'context_review_ai_enabled' : 'medication_review_ai_enabled';
        if (config('registered_clinical.'.$flag) !== true) return null;
        $base = rtrim(trim((string) config('llm.ollama.base_url')), '/');
        $model = trim((string) config('llm.ollama.model'));
        $url = parse_url($base);
        if (!is_array($url) || !in_array($url['scheme'] ?? '', ['http','https'], true)
            || !in_array(strtolower($url['host'] ?? ''), ['ollama','localhost','127.0.0.1','[::1]'], true)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || !empty($url['path']) || $model === '') return null;
        $ids = array_keys(self::CHECKS);
        $flags = [
            'diagnosis_present' => trim($snapshot['diagnosis_code']) !== '',
            'conditions_present' => count($snapshot['conditions']) > 0,
            'medications_present' => count($snapshot['medications']) > 0,
            'labs_present' => count($snapshot['labs']) > 0,
            'context_complete' => false,
        ];
        // Only these boolean signals can leave the application for medication review.
        // Never send drug/condition IDs, names, values, free text or clinician input.
        if ($medicationFlags !== null) {
            foreach (['catalog_warning_rule_match','catalog_contraindication_name_match','same_drug_active',
                'unidentified_active_medication','catalog_warning_rules_present','catalog_contraindications_present','review_truncated'] as $key) {
                $flags[$key] = ($medicationFlags[$key] ?? false) === true;
            }
        }
        try {
            $response = Http::asJson()->connectTimeout(3)->timeout(15)->withoutRedirecting()->withOptions(['proxy'=>''])
                ->post($base.'/api/chat', [
                    'model'=>$model,'stream'=>false,'format'=>'json','options'=>['temperature'=>0,'num_predict'=>128],
                    'messages'=>[
                        ['role'=>'system','content'=>'Order the six supplied checklist IDs for physician review. Missing data should be reviewed first. Return exactly JSON {"ids":[...]} containing all six IDs once each. Never add advice, clinical findings, treatments or dosage. This is only an administrative order of checks.'],
                        ['role'=>'user','content'=>json_encode(['availability'=>$flags,'checklist_ids'=>$ids],JSON_THROW_ON_ERROR)],
                    ],
                ]);
            if (!$response->successful()) return null;
            $content = $response->json('message.content');
            if (!is_string($content) || strlen($content) > 2048) return null;
            $decoded = json_decode($content,true,16,JSON_THROW_ON_ERROR);
            $order = is_array($decoded) ? ($decoded['ids'] ?? null) : null;
            if (!is_array($order) || !array_is_list($order) || count($order)!==count($ids)) return null;
            foreach ($order as $id) if (!is_string($id) || !in_array($id,$ids,true)) return null;
            if (count(array_unique($order))!==count($ids)) return null;
            return $order;
        } catch (\Throwable) {
            return null;
        }
    }
}
