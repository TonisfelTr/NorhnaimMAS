<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Drug;
use App\Models\InstrumentalResearch;
use App\Models\LabResearch;
use App\Models\MedicalEncounter;
use App\Models\Patient;
use App\Models\PatientMedicationAssignment;
use App\Models\RegistryRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Deliberately isolated, manual orders only. No legacy doctor/clinic inference. */
final class RegisteredClinicalOrders
{
    public const SAMPLE_TYPES = ['моча','кровь','кровь/моча','плазма','расчёт','сыворотка'];

    public function requireEnabled(): void
    {
        abort_unless(config('registered_clinical.orders_enabled') === true, 403, 'Модуль назначений пока закрыт для эксплуатации.');
    }

    public function requireCompleted(array $context, RegistryRecord $record): void
    {
        abort_unless(MedicalEncounter::query()->where('registry_record_id',$record->id)
            ->where('created_by_user_id',$context['doctor']->user_id)
            ->where('updated_by_user_id',$context['doctor']->user_id)
            ->where('attendance_status','present')->where('consultation_status','completed')
            ->whereNotNull('completed_at')->lockForUpdate()->first(),409,'Сначала сохраните состоявшийся приём.');
    }

    public function options(array $context): array
    {
        $drugs=Drug::query()->where('strict',false)->orderBy('name')->get(['id','name','latin_name']);
        $laboratories=$context['clinicId'] === 0 ? collect() : DB::table('laboratories')
            ->where('clinic_id',$context['clinicId'])->where('status','active')->whereNull('deleted_at')->orderBy('name')->get(['id','name']);
        $parameters=DB::table('lab_parameters')->whereIn('sample_type',self::SAMPLE_TYPES)
            ->orderBy('sample_type')->orderBy('name')->get(['id','name','sample_type','unit']);
        return compact('drugs','laboratories','parameters');
    }

    public function create(Request $request, array $context, Patient $patient, RegistryRecord $record, string $kind): int
    {
        abort_unless(DB::transactionLevel()>0,500);
        $this->requireEnabled();
        $this->requireCompleted($context,$record);
        $doctor=$context['doctor'];
        $base=['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()];
        $name=trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym);
        // Do not invoke old model observers: their inferred clinic may be wrong.
        // The explicit provenance and the order are committed together.
        switch ($kind) {
            case 'medication':
                $data=$request->validate([
                    'drug_id'=>['required','integer'],
                    'starts_on'=>['required','date_format:Y-m-d'],
                    'ends_on'=>['nullable','date_format:Y-m-d','after_or_equal:starts_on'],
                    'dosage'=>['required','string','max:255'],
                    'drug_form'=>['required','string','max:255'],
                    'dosage_unit'=>['nullable','string','max:50'],
                    'schedule'=>['required','string','max:4000'],
                    'doctor_instructions'=>['required','string','max:12000'],
                    'indication_text'=>['required','string','max:8000'],
                    'contraindications_text'=>['required','string','max:12000'],
                    'side_effects_text'=>['nullable','string','max:12000'],
                    'missed_dose_instructions'=>['nullable','string','max:8000'],
                    'overdose_actions'=>['required','string','max:12000'],
                    'warning_signs'=>['nullable','string','max:12000'],
                    'reviewed_safety'=>['accepted'],
                ]);
                $drug=Drug::query()->whereKey($data['drug_id'])->where('strict',false)->lockForUpdate()->first();
                if (!$drug) throw ValidationException::withMessages(['drug_id'=>'Выберите действующий препарат, не относящийся к специальному учёту в справочнике.']);
                unset($data['reviewed_safety']);
                $id=DB::table('patient_medication_assignments')->insertGetId($base+$data+[
                    'clinic_id'=>$context['clinicId'],'created_by_user_id'=>$doctor->user_id,
                    'drug_name_snapshot'=>$drug->name,'generic_name_snapshot'=>$drug->latin_name,
                    'doctor_name_snapshot'=>$name,'clinic_name_snapshot'=>$context['label'],'status'=>'active',
                ]);
                $type=PatientMedicationAssignment::class;
                break;
            case 'laboratory':
                abort_unless($context['clinicId']>0,403,'Для частной практики направление во внешнюю лабораторию ещё не подключено.');
                $data=$request->validate([
                    'laboratory_id'=>['required','integer'],
                    'planned_at'=>['required','date_format:Y-m-d'],
                    'priority'=>['required',Rule::in(['normal','urgent'])],
                    'comment'=>['nullable','string','max:5000'],
                    'sample_type'=>['required',Rule::in(self::SAMPLE_TYPES)],
                    'param_ids'=>['required','array','min:1','max:100'],
                    'param_ids.*'=>['required','integer','distinct','min:1'],
                ]);
                $lab=DB::table('laboratories')->where('id',$data['laboratory_id'])->where('clinic_id',$context['clinicId'])
                    ->where('status','active')->whereNull('deleted_at')->lockForUpdate()->first();
                abort_unless($lab,404);
                $ids=array_map('intval',$data['param_ids']);
                $params=DB::table('lab_parameters')->whereIn('id',$ids)->where('sample_type',$data['sample_type'])->lockForUpdate()->get(['id']);
                if ($params->count()!==count($ids)) throw ValidationException::withMessages(['param_ids'=>'Выбранный показатель отсутствует или не соответствует биоматериалу.']);
                $id=DB::table('lab_researches')->insertGetId($base+[
                    'laboratory_id'=>$lab->id,'laboratory'=>$lab->name,'planned_at'=>$data['planned_at'],
                    'priority'=>$data['priority'],'comment'=>$data['comment']??null,'sample_type'=>$data['sample_type'],
                    'parameters'=>json_encode($ids,JSON_THROW_ON_ERROR),'status'=>'ordered',
                ]);
                $type=LabResearch::class;
                break;
            case 'instrumental':
                $data=$request->validate([
                    'study_type'=>['required',Rule::in(array_keys(InstrumentalResearch::TYPES))],
                    'name'=>['required','string','max:255'],'body_area'=>['nullable','string','max:255'],
                    'priority'=>['required',Rule::in(array_keys(InstrumentalResearch::PRIORITIES))],
                    'planned_at'=>['nullable','date_format:Y-m-d'],'with_contrast'=>['required','boolean'],
                    'organization'=>['nullable','string','max:255'],'indication'=>['required','string','max:5000'],
                ]);
                $id=DB::table($this->instrumentalTable())->insertGetId($base+$data+['status'=>'ordered']);
                $type=InstrumentalResearch::class;
                break;
            default: abort(404);
        }
        DB::table('clinical_record_origins')->insert($base+[
            'record_type'=>$type,'record_id'=>$id,'registry_record_id'=>$record->id,
            'clinic_id'=>$context['clinicId'],'user_id'=>$doctor->user_id,
            'doctor_name_snapshot'=>$name,'clinic_name_snapshot'=>$context['label'],
            'captured_at'=>now(),'source'=>'registered_context',
        ]);
        return $id;
    }

    private function instrumentalTable(): string
    {
        return Schema::hasTable('instrumental_researches') ? 'instrumental_researches' : 'instrumental_research';
    }

    public function changeMedicationStatus(Request $request,array $context,Patient $patient,RegistryRecord $record,int $assignment): void
    {
        abort_unless(DB::transactionLevel()>0,500);
        $this->requireEnabled();
        $doctor=$context['doctor'];
        abort_unless(DB::table('clinical_record_origins')->where('record_type',PatientMedicationAssignment::class)
            ->where('record_id',$assignment)->where('registry_record_id',$record->id)->where('patient_id',$patient->id)
            ->where('doctor_id',$doctor->id)->where('clinic_id',$context['clinicId'])->where('user_id',$doctor->user_id)
            ->where('source','registered_context')->lockForUpdate()->first(),404);
        $row=DB::table('patient_medication_assignments')->where('id',$assignment)->where('patient_id',$patient->id)
            ->where('doctor_id',$doctor->id)->where('clinic_id',$context['clinicId'])->where('created_by_user_id',$doctor->user_id);
        $item=(clone $row)->lockForUpdate()->first();
        abort_unless($item,404);
        abort_unless($item->status==='active',409);
        $data=$request->validate(['status'=>['required',Rule::in(['cancelled','completed'])]]);
        $row->update(['status'=>$data['status'],'completed_at'=>$data['status']==='completed'?now():null,
            'cancelled_at'=>$data['status']==='cancelled'?now():null,'updated_at'=>now()]);
    }

    public function patientOrders(int $patientId, array $context, int $recordId): array
    {
        $queries=[];
        foreach ([
            'medications'=>['patient_medication_assignments',PatientMedicationAssignment::class],
            'laboratory'=>['lab_researches',LabResearch::class],
            'instrumental'=>[$this->instrumentalTable(),InstrumentalResearch::class],
        ] as $key=>[$table,$type]) {
            $query=DB::table($table.' as r')->join('clinical_record_origins as o',function ($join) use ($type) {
                $join->on('o.record_id','=','r.id')->where('o.record_type',$type);
            })->where('o.source','registered_context')->whereNotNull('o.registry_record_id')->whereNotNull('o.captured_at')
                ->where('r.patient_id',$patientId)->where('o.patient_id',$patientId)->whereColumn('r.doctor_id','o.doctor_id')
                ->where('o.clinic_id',$context['clinicId'])->where('o.doctor_id',$context['doctor']->id)
                ->where('o.user_id',$context['doctor']->user_id)->where('o.registry_record_id',$recordId);
            if ($key==='medications') $query->whereColumn('r.clinic_id','o.clinic_id')->whereColumn('r.created_by_user_id','o.user_id');
            $columns=match($key){
                'medications'=>['r.id','r.drug_name_snapshot','r.generic_name_snapshot','r.dosage','r.drug_form','r.dosage_unit','r.schedule','r.doctor_instructions','r.indication_text','r.contraindications_text','r.side_effects_text','r.missed_dose_instructions','r.overdose_actions','r.warning_signs','r.starts_on','r.ends_on','r.status'],
                'laboratory'=>['r.id','r.laboratory','r.sample_type','r.parameters','r.planned_at','r.priority','r.comment','r.status'],
                'instrumental'=>['r.id','r.name','r.study_type','r.body_area','r.indication','r.organization','r.with_contrast','r.planned_at','r.priority','r.status'],
            };
            $queries[$key]=$query->select([...$columns,'o.doctor_name_snapshot','o.clinic_name_snapshot','o.captured_at'])
                ->orderByDesc('r.created_at')->orderByDesc('r.id')->paginate(20,['*'],$key.'_page')->withQueryString();
        }
        $parameterIds=$queries['laboratory']->getCollection()->flatMap(fn($item)=>json_decode((string)$item->parameters,true)?:[])->unique()->values();
        $queries['parameterNames']=DB::table('lab_parameters')->whereIn('id',$parameterIds)->pluck('name','id');
        return $queries;
    }
}
