<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Anamnesis;
use App\Models\Epicrisis;
use App\Models\InstrumentalResearch;
use App\Models\LabResearch;
use App\Models\MedicalPrescription;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Models\PatientClinicalDocument;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only card. Never infer historical context from a doctor's current workplace. */
final class RegisteredMedicalCard
{
    public const TABS = [
        'encounters'=>'Приёмы', 'diagnoses'=>'Диагнозы', 'anamneses'=>'Анамнезы',
        'epicrises'=>'Эпикризы', 'assignments'=>'Назначения', 'prescriptions'=>'Рецепты',
        'laboratory'=>'Лабораторные исследования', 'instrumental'=>'Инструментальные исследования',
        'documents'=>'Документы', 'clinical_documents'=>'Медицинские заключения',
    ];

    /** Scope records without their own immutable workplace field by explicit provenance only. */
    private function originated(string $table, string $type, array $context, Patient $patient, bool $nativeClinic = false): Builder
    {
        $doctor = $context['doctor'];
        $query = DB::table($table.' as r')->join('clinical_record_origins as o', function ($join) use ($type) {
            $join->on('o.record_id','=','r.id')->where('o.record_type','=',$type);
        })->where('r.patient_id',$patient->id)->where('r.doctor_id',$doctor->id)
            ->where('o.patient_id',$patient->id)->where('o.doctor_id',$doctor->id)
            ->where('o.clinic_id',$context['clinicId'])->where('o.user_id',$doctor->user_id)
            ->whereNotNull('o.captured_at');

        // Legacy observer could infer clinic from doctors.clinic_id. Only permit its
        // 'created' snapshot when a matching native clinic column also exists.
        if ($nativeClinic) {
            $query->where('r.clinic_id',$context['clinicId'])->whereIn('o.source',['created','registered_context']);
        } else {
            $query->where('o.source','registered_context');
        }
        return $query;
    }

    /** All query inputs are validated, server-derived context and patient. */
    public function page(array $context, Patient $patient, string $tab): array
    {
        $doctor = $context['doctor'];
        $uid = $doctor->user_id;
        $cid = $context['clinicId'];
        $query = match ($tab) {
            'encounters' => DB::table('medical_encounters as r')->join('registry_records as v','v.id','=','r.registry_record_id')
                ->where('v.patient_id',$patient->id)->where('v.doctor_id',$doctor->id)->where('v.clinic_id',$cid)
                ->where('v.appointment_format','in_person')->whereNull('v.deleted_at')
                ->where('r.created_by_user_id',$uid)->where('r.updated_by_user_id',$uid),
            'diagnoses' => DB::table('patient_diagnosis_history as r')->join('diagnoses as d','d.id','=','r.diagnose_id')
                ->where('r.patient_id',$patient->id)->where('r.doctor_id',$doctor->id)->where('r.clinic_id',$cid)
                ->where('r.user_id',$uid)->whereIn('r.source',['registered_context','clinic_anamnesis_current','clinic_manual_current']),
            'anamneses' => $this->originated('anamneses',Anamnesis::class,$context,$patient)->leftJoin('diagnoses as d','d.id','=','r.diagnose_id'),
            'epicrises' => $this->originated('epicrises',Epicrisis::class,$context,$patient)->leftJoin('diagnoses as d','d.id','=','r.diagnose_id'),
            'assignments' => DB::table('patient_medication_assignments as r')->where('r.patient_id',$patient->id)
                ->where('r.doctor_id',$doctor->id)->where('r.clinic_id',$cid)->where('r.created_by_user_id',$uid),
            'prescriptions' => $this->originated('medical_prescriptions',MedicalPrescription::class,$context,$patient,true)->whereNull('r.deleted_at'),
            'laboratory' => $this->originated('lab_researches',LabResearch::class,$context,$patient),
            'instrumental' => $this->originated(Schema::hasTable('instrumental_researches') ? 'instrumental_researches' : 'instrumental_research',InstrumentalResearch::class,$context,$patient),
            'documents' => $this->originated('medicine_documents',MedicineDocument::class,$context,$patient)
                ->whereNull('r.deleted_at')->where('r.source','clinic')->where('r.uploaded_by_user_id',$uid),
            'clinical_documents' => $this->originated('patient_clinical_documents',PatientClinicalDocument::class,$context,$patient)->where('r.author_id',$uid),
            default => abort(404),
        };
        $select = match ($tab) {
            'encounters' => ['r.id','r.registry_record_id','v.for_datetime','v.appointment_starts_at_utc','r.created_at','r.attendance_status','r.consultation_status','r.visit_type','r.complaints','r.disease_history','r.life_history','r.social_history','r.mental_status','r.diagnosis_code','r.diagnosis_title','r.conclusion','r.recommendations'],
            'diagnoses' => ['r.id','r.set_at as created_at','d.code','d.title'],
            'anamneses' => ['r.id','r.created_at','r.title','r.text','d.code','d.title as diagnosis_title'],
            'epicrises' => ['r.id','r.created_at','r.text','d.code','d.title as diagnosis_title'],
            'assignments' => ['r.id','r.created_at','r.drug_name_snapshot','r.generic_name_snapshot','r.status','r.starts_on','r.ends_on','r.dosage','r.schedule','r.doctor_instructions'],
            'prescriptions' => ['r.id','r.created_at','r.issued_at','r.generic_name','r.drug_form','r.dosage','r.quantity','r.usage_instructions','r.prescription_form','r.validity_period'],
            'laboratory' => ['r.id','r.created_at','r.research_date','r.sample_type','r.status'],
            'instrumental' => ['r.id','r.created_at','r.name','r.study_type','r.body_area','r.status','r.result_at',DB::raw("CASE WHEN r.status = 'ready' THEN r.description ELSE NULL END AS description"),DB::raw("CASE WHEN r.status = 'ready' THEN r.conclusion ELSE NULL END AS conclusion"),DB::raw("CASE WHEN r.status = 'ready' THEN r.recommendations ELSE NULL END AS recommendations")],
            'documents' => ['r.id','r.created_at','r.name','r.description','r.category'],
            'clinical_documents' => ['r.id','r.created_at','r.issued_at','r.type','r.status'],
        };
        $rows = $query->select($select)->orderByDesc($tab==='diagnoses'?'r.set_at':'r.created_at')->orderByDesc('r.id')->paginate(20)->appends(['tab'=>$tab]);
        return ['rows'=>$rows];
    }

    /** A separate page of ready results, with parent and child patient identifiers checked. */
    public function labResult(array $context, Patient $patient, int $research): array
    {
        $item = $this->originated('lab_researches',LabResearch::class,$context,$patient)
            ->where('r.id',$research)->where('r.status','ready')->lockForUpdate()->first(['r.id','r.research_date','r.sample_type']);
        abort_unless($item,404);
        $rows=DB::table('lab_research_results as r')->leftJoin('lab_parameters as p','p.id','=','r.lab_parameter_id')
            ->where('r.lab_research_id',$item->id)->where('r.patient_id',$patient->id)
            ->select('r.id','r.lab_parameter_id','p.name','p.unit','r.value')->orderBy('r.id')->paginate(50);
        return compact('item','rows');
    }

    public function audit(array $context, Patient $patient): void
    {
        DB::table('hospital_medcard_view_audits')->insert([
            'user_id'=>$context['doctor']->user_id,'patient_id'=>$patient->id,
            'clinic_id'=>$context['clinicId'],'doctor_id'=>$context['doctor']->id,
            'mode'=>'registered-medcard','accessed_at'=>now(),
        ]);
    }
}
