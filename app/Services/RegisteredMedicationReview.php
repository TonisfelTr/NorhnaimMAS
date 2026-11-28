<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Read-only comparison of a physician-selected reference entry, never a prescribing engine. */
final class RegisteredMedicationReview
{
    private const LIMIT = 100;
    private const WARNING_TYPES = ['contraindicated','avoid','caution','monitor'];

    public function __construct(private readonly PrescriptionAiSelectionService $reference) {}

    public function candidates(array $snapshot): array
    {
        return $this->reference->referenceCandidates($snapshot['diagnosis_code']);
    }

    /** The supplied snapshot must have been obtained by the authorized encounter controller. */
    public function assess(array $snapshot, int $drugId): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $reference = $this->candidates($snapshot);
        $drug = collect($reference['items'])->first(fn ($item) => $item['id'] === $drugId);
        abort_unless($drug,404);

        $conditions = collect($snapshot['conditions']);
        $conditionIds = $conditions->pluck('condition_id')->map(fn ($id) => (int)$id)->unique()->values()->all();
        $conditionNames = $conditions->pluck('name')->map(fn ($name) => $this->normalize($name))->filter()->unique()->all();
        $rulesQuery = DB::table('drug_conditions_rules as r')->join('clinical_conditions as c','c.id','=','r.condition_id')
            ->where('r.drug_id',$drugId)->where('r.is_active',true)->whereIn('r.rule_type',self::WARNING_TYPES);
        $hasRules = (clone $rulesQuery)->exists();
        $rules = $rulesQuery->whereIn('r.condition_id',$conditionIds)->orderBy('r.id')->limit(self::LIMIT+1)
            ->get(['r.id','c.name','r.rule_type','r.risk_level','r.comment','r.source','r.updated_at']);
        // Exact normalized name equality is only a signal for physician review, not a diagnosis mapping.
        // Read the full catalog list, within a visible bound; never infer safety from an empty result.
        $contra = DB::table('medicine_contraindications as m')->join('contraindications_types as c','c.id','=','m.contraindication_id')
            ->where('m.drug_id',$drugId)->orderBy('m.id')->limit(self::LIMIT+1)
            ->get(['m.id','m.type','c.name','c.description']);
        $sameDrug = collect($snapshot['medications'])->filter(fn ($m) => isset($m['drug_id']) && (int)$m['drug_id']===$drugId)->values();
        $unidentified = collect($snapshot['medications'])->contains(fn ($m) => empty($m['drug_id']));
        $contraRows = $contra->take(self::LIMIT)->map(function ($row) use ($conditionNames): array {
            $item = (array)$row;
            $item['name_match'] = $this->normalize($row->name)!=='' && in_array($this->normalize($row->name),$conditionNames,true);
            return $item;
        })->values()->all();
        $ruleRows = $rules->take(self::LIMIT)->map(fn ($row)=>(array)$row)->values()->all();
        $truncated = $rules->count()>self::LIMIT || $contra->count()>self::LIMIT || in_array(true,$snapshot['truncated'],true);
        return [
            'drug'=>$drug,'diagnosis_code'=>$reference['code'],'rules'=>$ruleRows,'contraindications'=>$contraRows,
            'same_drug'=>$sameDrug->all(),'truncated'=>$truncated,'has_warning_rules'=>$hasRules,
            'flags'=>[
                'catalog_warning_rule_match'=>$ruleRows!==[],
                'catalog_contraindication_name_match'=>collect($contraRows)->contains(fn ($row)=>$row['name_match']),
                'same_drug_active'=>$sameDrug->isNotEmpty(),
                'unidentified_active_medication'=>$unidentified,
                'catalog_warning_rules_present'=>$hasRules,
                'catalog_contraindications_present'=>$contraRows!==[],
                'review_truncated'=>$truncated,
            ],
        ];
    }

    private function normalize(?string $name): string
    {
        return mb_strtolower(trim((string)$name));
    }
}
