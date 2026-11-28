<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\Anamnesis;
use App\Models\LabResearch;
use App\Models\PatientCondition;
use App\Models\PatientMedicationAssignment;
use App\Services\RegisteredClinicalContextReview;
use Illuminate\Support\Facades\Http;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredClinicalContextReviewTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $type, string $name): array
    {
        $org=DB::table('medical_organizations')->insertGetId(['organization_type'=>$type,'name'=>$name,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $license=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$org,'license_number'=>'TEST-'.$org,'status'=>'active',
            'verification_source'=>'manual_review','verified_at'=>now(),'issued_at'=>today()->subYear(),'valid_until'=>today()->addYear(),'created_at'=>now(),'updated_at'=>now()]);
        return [$org,$license];
    }

    private function clinic(string $name): array
    {
        [$org,$license]=$this->organization('legal_entity',$name);
        $clinic=Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient',
            'registration_status'=>'active','medical_organization_id'=>$org,'timezone'=>'Asia/Tomsk']);
        DB::table('medical_organization_license_clinics')->insert(['clinic_id'=>$clinic->id,'medical_organization_id'=>$org,
            'medical_organization_license_id'=>$license,'activity_address'=>'Тестовый адрес','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$license];
    }

    private function registered(int $clinicId): array
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['clinic_id'=>null,'user_id'=>$user->id,'registration_status'=>'approved',
            'accreditation_status'=>'verified','accreditation_valid_until'=>today()->addYear()->toDateString(),
            'professional_verified_at'=>now(),'appointment_timezone'=>'Asia/Tomsk']);
        $activation=['doctor_id'=>$doctor->id];
        if ($clinicId===0) {
            DB::table('clinics')->updateOrInsert(['id'=>0],['name'=>'Частная практика','address'=>'Системный контекст',
                'clinic_type'=>'outpatient','registration_status'=>'active','medical_organization_id'=>null,'system_code'=>'private_practice','created_at'=>now(),'updated_at'=>now()]);
            [$org,$license]=$this->organization('individual_entrepreneur','ИП Тест');
            DB::table('organization_memberships')->insert(['medical_organization_id'=>$org,'user_id'=>$user->id,'role'=>'owner',
                'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
            $activation+=['medical_organization_id'=>$org,'license_id'=>$license];
        }
        RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinicId===0?null:$clinicId,
            'request_type'=>$clinicId===0?'private_doctor':'doctor','status'=>'approved','payload'=>['activation'=>$activation],'submitted_at'=>now()]);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinicId,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>true,
            'source'=>'self_request','created_at'=>now(),'updated_at'=>now()]);
        return [$user,$doctor,$activation];
    }

    private function patient(int $clinicId, Doctor $doctor, string $surname='Тестовый'): int
    {
        $id=DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Пациент','birth_at'=>'1990-01-01','clinic_id'=>$clinicId,
            'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        $this->attach($id,$clinicId,$doctor);
        return $id;
    }

    private function attach(int $patientId,int $clinicId,Doctor $doctor): void
    {
        $data=['patient_id'=>$patientId,'doctor_id'=>$doctor->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()];
        if ($clinicId===0) DB::table('private_practice_patients')->insert($data+['source'=>'legacy']);
        else DB::table('patient_clinics')->insert($data+['clinic_id'=>$clinicId]);
    }

    private function visit(int $clinicId,int $patientId,Doctor $doctor,array $overrides=[]): int
    {
        $start=now('UTC')->subHours(2);
        return DB::table('registry_records')->insertGetId(array_replace(['clinic_id'=>$clinicId,'patient_id'=>$patientId,'doctor_id'=>$doctor->id,
            'appointment_format'=>'in_person','for_datetime'=>$start->format('Y-m-d H:i:sP'),'appointment_starts_at_utc'=>$start->format('Y-m-d H:i:sP'),
            'appointment_timezone'=>'Asia/Tomsk','created_at'=>now(),'updated_at'=>now()],$overrides));
    }

    private function args(int $clinic,int $patient,int $record): array {return compact('clinic','patient','record');}
    private function payload(array $overrides=[]): array
    {
        return array_replace(['attendance_status'=>'present','consultation_status'=>'completed','visit_type'=>'initial',
            'complaints'=>'Тестовые жалобы','mental_status'=>'Тестовый статус','conclusion'=>'Тестовое заключение'], $overrides);
    }

    private function cardUrl(int $clinic,int $patient,string $tab='encounters'): string
    {
        return route('registration.clinical.card',compact('clinic','patient','tab'));
    }

    private function origin(string $type,int $record,int $patient,Doctor $doctor,?int $clinic,string $source='registered_context',?int $uid=null): void
    {
        DB::table('clinical_record_origins')->insert(['record_type'=>$type,'record_id'=>$record,'patient_id'=>$patient,
            'doctor_id'=>$doctor->id,'clinic_id'=>$clinic,'user_id'=>$uid??$doctor->user_id,'source'=>$source,'captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    }

    private function anamnesis(int $patient,Doctor $doctor,string $text): int
    {
        $diagnosis = DB::table('diagnoses')->where('code','F99')->value('id');
        if (!$diagnosis) $diagnosis=DB::table('diagnoses')->insertGetId(['title'=>'Тестовый диагноз','code'=>'F99','created_at'=>now(),'updated_at'=>now()]);
        return DB::table('anamneses')->insertGetId(['patient_id'=>$patient,'doctor_id'=>$doctor->id,'diagnose_id'=>$diagnosis,'text'=>$text,
            'title'=>'Запись анамнеза','category'=>0,'source'=>'manual','is_current'=>false,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function lab(int $patient,Doctor $doctor,string $status='ready'): int
    {
        return DB::table('lab_researches')->insertGetId(['patient_id'=>$patient,'doctor_id'=>$doctor->id,'research_date'=>today()->toDateString(),
            'planned_at'=>today()->toDateString(),'status'=>$status,'priority'=>'normal','parameters'=>'[]','sample_type'=>'кровь','created_at'=>now(),'updated_at'=>now()]);
    }

    private function labParameter(string $name): int
    {
        return DB::table('lab_parameters')->insertGetId(['name'=>$name,'unit'=>'ед.','data_type'=>'text','sample_type'=>'кровь','group'=>'Тестовая группа','created_at'=>now(),'updated_at'=>now()]);
    }

    private function completed(int $clinic,int $patient,Doctor $doctor,User $user): int
    {
        $r=$this->visit($clinic,$patient,$doctor);
        $this->actingAs($user)->post(route('registration.clinical.encounters.save',$this->args($clinic,$patient,$r)),
            $this->payload(['diagnosis_code'=>'F99','diagnosis_title'=>'SECRET_DIAGNOSIS','complaints'=>'SECRET_NARRATIVE']))
            ->assertRedirect()->assertSessionHasNoErrors();
        return $r;
    }

    private function reviewUrl(int $clinic,int $patient,int $record,bool $ai=false): string
    {
        return route('registration.clinical.context-review.'.($ai?'ai':'index'),$this->args($clinic,$patient,$record));
    }

    private function linkedOrigin(string $type,int $id,int $p,Doctor $doctor,int $clinic,int $r,string $source='registered_context'): void
    {
        $this->origin($type,$id,$p,$doctor,$clinic,$source);
        DB::table('clinical_record_origins')->where('record_type',$type)->where('record_id',$id)->update(['registry_record_id'=>$r]);
    }

    private function condition(int $p,Doctor $doctor,string $name): int
    {
        $condition=DB::table('clinical_conditions')->insertGetId(['name'=>$name,'slug'=>strtolower(str_replace('_','-',$name)),'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('patient_conditions')->insertGetId(['patient_id'=>$p,'condition_id'=>$condition,'created_by'=>$doctor->user_id,
            'status'=>'active','source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
    }

    private function medication(int $p,Doctor $doctor,int $clinic,string $name): int
    {
        return DB::table('patient_medication_assignments')->insertGetId(['patient_id'=>$p,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic,
            'created_by_user_id'=>$doctor->user_id,'drug_name_snapshot'=>$name,'doctor_name_snapshot'=>'Тестовый врач',
            'status'=>'active','starts_on'=>today()->subDay()->toDateString(),'dosage'=>'Тестовая доза','schedule'=>'Тестовая схема',
            'doctor_instructions'=>'Тестовая инструкция','indication_text'=>'Тестовое показание','contraindications_text'=>'Тест',
            'overdose_actions'=>'Тест','created_at'=>now(),'updated_at'=>now()]);
    }

    private function createLabResult(int $p,int $lab,string $name,string $value): void
    {
        DB::table('lab_research_results')->insert(['patient_id'=>$p,'lab_research_id'=>$lab,
            'lab_parameter_id'=>$this->labParameter($name),'value'=>$value,'created_at'=>now(),'updated_at'=>now()]);
    }

    public function test_review_is_disabled_by_default_and_requires_completed_visit(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor);
        config(['registered_clinical.context_review_enabled'=>false]);
        $this->actingAs($user)->getJson($this->reviewUrl($clinic->id,$p,$r))->assertForbidden();
        config(['registered_clinical.context_review_enabled'=>true]);
        $this->getJson($this->reviewUrl($clinic->id,$p,$r))->assertStatus(409);
        $r=$this->completed($clinic->id,$p,$doctor,$user);
        $this->get($this->reviewUrl($clinic->id,$p,$r))->assertOk()->assertSee('Клинические данные неполны');
        $this->get(route('registration.clinical.encounters.edit',$this->args($clinic->id,$p,$r)))->assertOk()->assertSee('Проверить доступные медицинские сведения');
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'mode'=>'clinical-context-review']);
        $this->postJson($this->reviewUrl($clinic->id,$p,$r,true),['review_confirmed'=>1])->assertForbidden();
    }

    public function test_evidence_requires_same_clinic_author_patient_and_completed_origin_visit(): void
    {
        config(['registered_clinical.context_review_enabled'=>true]);
        [$a]=$this->clinic('Клиника А'); [$b]=$this->clinic('Клиника Б'); [$user,$doctor]=$this->registered($a->id);
        $p=$this->patient($a->id,$doctor);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$b->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $this->attach($p,$b->id,$doctor);
        $ra=$this->completed($a->id,$p,$doctor,$user); $rb=$this->completed($b->id,$p,$doctor,$user);
        $uncompleted=$this->visit($a->id,$p,$doctor);
        foreach ([['OWN_CONDITION',$a->id,$ra,'registered_context'],['FOREIGN_CONDITION',$b->id,$rb,'registered_context'],['WRONG_VISIT',$a->id,$rb,'registered_context'],['UNFINISHED_CONDITION',$a->id,$uncompleted,'registered_context'],['LEGACY_CONDITION',$a->id,$ra,'created']] as [$name,$cid,$r,$source]) {
            $this->linkedOrigin(PatientCondition::class,$this->condition($p,$doctor,$name),$p,$doctor,$cid,$r,$source);
        }
        $this->condition($p,$doctor,'UNKNOWN_ORIGIN');
        $this->linkedOrigin(PatientMedicationAssignment::class,$this->medication($p,$doctor,$a->id,'OWN_MEDICATION'),$p,$doctor,$a->id,$ra);
        $this->linkedOrigin(PatientMedicationAssignment::class,$this->medication($p,$doctor,$b->id,'FOREIGN_MEDICATION'),$p,$doctor,$b->id,$rb);
        $lab=$this->lab($p,$doctor);$this->linkedOrigin(LabResearch::class,$lab,$p,$doctor,$a->id,$ra);$this->createLabResult($p,$lab,'OWN_LAB','<script>secret()</script>');
        $foreign=$this->lab($p,$doctor);$this->linkedOrigin(LabResearch::class,$foreign,$p,$doctor,$b->id,$rb);$this->createLabResult($p,$foreign,'FOREIGN_LAB','999');
        $bad=$this->lab($p,$doctor);$this->linkedOrigin(LabResearch::class,$bad,$p,$doctor,$a->id,$ra);$this->createLabResult($p,$bad,'CORRUPT_LAB','111');
        $other=$this->patient($a->id,$doctor,'Другой');$this->createLabResult($other,$bad,'FOREIGN_RESULT','222');
        $response=$this->actingAs($user)->get($this->reviewUrl($a->id,$p,$ra))->assertOk()
            ->assertSee('OWN_CONDITION')->assertSee('OWN_MEDICATION')->assertSee('OWN_LAB')->assertSee('<script>secret()</script>')->assertDontSee('<script>secret()</script>',false);
        foreach (['FOREIGN_CONDITION','WRONG_VISIT','UNFINISHED_CONDITION','LEGACY_CONDITION','UNKNOWN_ORIGIN','FOREIGN_MEDICATION','FOREIGN_LAB','CORRUPT_LAB','FOREIGN_RESULT'] as $secret) $response->assertDontSee($secret);
        $this->getJson($this->reviewUrl($a->id,$p,$rb))->assertNotFound();
    }

    public function test_private_practice_does_not_share_evidence_or_access_with_other_doctor(): void
    {
        config(['registered_clinical.context_review_enabled'=>true]);
        [$a,$doctorA]=$this->registered(0); [$b,$doctorB]=$this->registered(0);
        $p=$this->patient(0,$doctorA);$this->attach($p,0,$doctorB);
        $ra=$this->completed(0,$p,$doctorA,$a);$rb=$this->completed(0,$p,$doctorB,$b);
        $this->linkedOrigin(PatientCondition::class,$this->condition($p,$doctorA,'PRIVATE_A'),$p,$doctorA,0,$ra);
        $this->linkedOrigin(PatientCondition::class,$this->condition($p,$doctorB,'PRIVATE_B'),$p,$doctorB,0,$rb);
        $this->actingAs($a)->get($this->reviewUrl(0,$p,$ra))->assertOk()->assertSee('PRIVATE_A')->assertDontSee('PRIVATE_B');
        $this->getJson($this->reviewUrl(0,$p,$rb))->assertNotFound();
    }

    public function test_local_ai_sends_only_presence_flags_and_cannot_remove_checks(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.context_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor,'SECRET_PATIENT');$r=$this->completed($clinic->id,$p,$doctor,$user);
        $this->linkedOrigin(PatientCondition::class,$this->condition($p,$doctor,'SECRET_CONDITION'),$p,$doctor,$clinic->id,$r);
        $ids=array_reverse(array_keys(RegisteredClinicalContextReview::CHECKS));$url=$this->reviewUrl($clinic->id,$p,$r,true);
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>Http::sequence()
            ->push(['message'=>['content'=>json_encode(['ids'=>$ids])]])
            ->push(['message'=>['content'=>json_encode(['ids'=>['allergies']])]])]);
        $this->post($url,['review_confirmed'=>1,'patient_id'=>999,'prompt'=>'SECRET_CLIENT'])->assertOk()->assertSee('Порядок списка изменён локальной моделью');
        Http::assertSent(static function (\Illuminate\Http\Client\Request $request) use ($ids): bool {
            $sent=json_decode($request->data()['messages'][1]['content'],true);
            return $request->url()==='http://ollama:11434/api/chat' && $sent===['availability'=>[
                'diagnosis_present'=>true,'conditions_present'=>true,'medications_present'=>false,'labs_present'=>false,'context_complete'=>false,
            ],'checklist_ids'=>array_reverse($ids)];
        });
        $response=$this->post($url,['review_confirmed'=>1])->assertOk()->assertSee('Ответ модели недоступен');
        foreach (RegisteredClinicalContextReview::CHECKS as $label) $response->assertSee($label);
        config(['llm.ollama.base_url'=>'https://example.test']);
        $this->post($url,['review_confirmed'=>1])->assertOk()->assertSee('Ответ модели недоступен');
        $this->post($url,['review_confirmed'=>1])->assertStatus(429);
        Http::assertSentCount(2);
    }

    public function test_ai_result_is_not_returned_when_membership_is_revoked_during_request(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.context_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>function () use ($doctor,$clinic) {
            DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',$clinic->id)->update(['status'=>'suspended','is_primary'=>false]);
            return Http::response(['message'=>['content'=>json_encode(['ids'=>array_keys(RegisteredClinicalContextReview::CHECKS)])]]);
        }]);
        $this->postJson($this->reviewUrl($clinic->id,$p,$r,true),['review_confirmed'=>1])->assertForbidden();
        $this->assertDatabaseMissing('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'mode'=>'clinical-context-review']);
    }
    public function test_changed_evidence_discards_model_order(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.context_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        $condition=$this->condition($p,$doctor,'REMOVED_CONDITION');
        $this->linkedOrigin(PatientCondition::class,$condition,$p,$doctor,$clinic->id,$r);
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>function () use ($condition) {
            DB::table('patient_conditions')->where('id',$condition)->update(['status'=>'resolved']);
            return Http::response(['message'=>['content'=>json_encode(['ids'=>array_keys(RegisteredClinicalContextReview::CHECKS)])]]);
        }]);
        $this->post($this->reviewUrl($clinic->id,$p,$r,true),['review_confirmed'=>1])->assertOk()
            ->assertSee('Ответ модели недоступен')->assertDontSee('REMOVED_CONDITION');
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->assertDatabaseCount('registered_prescription_drafts',0);
    }

    private function reviewDrug(string $name, bool $strict=false, bool $russia=true): int
    {
        $diagnosis=DB::table('diagnoses')->where('code','F99')->value('id');
        if (!$diagnosis) $diagnosis=DB::table('diagnoses')->insertGetId(['code'=>'F99','title'=>'Тестовый диагноз','created_at'=>now(),'updated_at'=>now()]);
        $drug=DB::table('drugs')->insertGetId(['name'=>$name,'latin_name'=>'Testum','group'=>'1','ht_output_from'=>1,'ht_output_to'=>2,'forms'=>'[]','strict'=>$strict,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medicine_indications')->insert(['medicine_id'=>$drug,'diagnose_id'=>$diagnosis,'indicated_in_russia'=>$russia,'indicated_by_fda'=>true,'created_at'=>now(),'updated_at'=>now()]);
        return $drug;
    }

    private function medicationReviewUrl(int $clinic,int $patient,int $record,bool $ai=false): string
    {
        return route('registration.clinical.context-review.'.($ai?'medication-ai':'medication'),$this->args($clinic,$patient,$record));
    }

    private function warningRule(int $drug,int $patientCondition,string $comment): void
    {
        $condition=DB::table('patient_conditions')->where('id',$patientCondition)->value('condition_id');
        DB::table('drug_conditions_rules')->insert(['drug_id'=>$drug,'condition_id'=>$condition,'rule_type'=>'caution','risk_level'=>'high','comment'=>$comment,'source'=>'label','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
    }

    public function test_medication_review_is_disabled_and_rejects_non_reference_drugs(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>false]);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        $drug=$this->reviewDrug('REFERENCE_MEDICATION');$strict=$this->reviewDrug('STRICT_MEDICATION',true);$foreign=$this->reviewDrug('FDA_ONLY_MEDICATION',false,false);
        $url=$this->medicationReviewUrl($clinic->id,$p,$r);
        $this->postJson($url,['drug_id'=>$drug])->assertForbidden();
        config(['registered_clinical.medication_review_enabled'=>true]);
        $this->get($this->reviewUrl($clinic->id,$p,$r))->assertOk()->assertSee('REFERENCE_MEDICATION')->assertDontSee('STRICT_MEDICATION')->assertDontSee('FDA_ONLY_MEDICATION');
        foreach ([$strict,$foreign,999999] as $id) $this->postJson($url,['drug_id'=>$id])->assertNotFound();
        $this->postJson($this->medicationReviewUrl($clinic->id,$p,$r,true),['drug_id'=>$drug,'medication_review_confirmed'=>1])->assertForbidden();
    }

    public function test_medication_review_matches_only_scoped_conditions_and_assignments(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>true]);
        [$clinic]=$this->clinic('Клиника А');[$otherClinic]=$this->clinic('Клиника Б');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$otherClinic->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $this->attach($p,$otherClinic->id,$doctor);$other=$this->completed($otherClinic->id,$p,$doctor,$user);
        $drug=$this->reviewDrug('REFERENCE_MEDICATION');
        $own=$this->condition($p,$doctor,'OWN_STATE');$this->linkedOrigin(PatientCondition::class,$own,$p,$doctor,$clinic->id,$r);
        $outside=$this->condition($p,$doctor,'OTHER_STATE');$this->linkedOrigin(PatientCondition::class,$outside,$p,$doctor,$otherClinic->id,$other);
        $this->warningRule($drug,$own,'OWN_RULE');$this->warningRule($drug,$outside,'OTHER_RULE');
        $assignment=$this->medication($p,$doctor,$clinic->id,'OWN_ACTIVE');DB::table('patient_medication_assignments')->where('id',$assignment)->update(['drug_id'=>$drug]);
        $this->linkedOrigin(PatientMedicationAssignment::class,$assignment,$p,$doctor,$clinic->id,$r);
        $foreignAssignment=$this->medication($p,$doctor,$otherClinic->id,'OTHER_ACTIVE');DB::table('patient_medication_assignments')->where('id',$foreignAssignment)->update(['drug_id'=>$drug]);
        $this->linkedOrigin(PatientMedicationAssignment::class,$foreignAssignment,$p,$doctor,$otherClinic->id,$other);
        $contra=DB::table('contraindications_types')->insertGetId(['code'=>123,'name'=>'OWN_STATE','created_at'=>now(),'updated_at'=>now()]);
        DB::table('medicine_contraindications')->insert(['drug_id'=>$drug,'contraindication_id'=>$contra,'type'=>'1','created_at'=>now(),'updated_at'=>now()]);
        $this->post($this->medicationReviewUrl($clinic->id,$p,$r),['drug_id'=>$drug])->assertOk()
            ->assertSee('OWN_RULE')->assertSee('OWN_ACTIVE')->assertSee('Совпадение названия с доступным состоянием')
            ->assertDontSee('OTHER_RULE')->assertDontSee('OTHER_STATE')->assertDontSee('OTHER_ACTIVE');
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'mode'=>'medication-context']);
        $this->assertDatabaseCount('registered_prescription_drafts',0);
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->postJson($this->medicationReviewUrl($clinic->id,$p,$other),['drug_id'=>$drug])->assertNotFound();
    }

    public function test_medication_review_flags_gaps_without_claiming_safety(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>true]);
        [$user,$doctor]=$this->registered(0);$p=$this->patient(0,$doctor);$r=$this->completed(0,$p,$doctor,$user);
        $drug=$this->reviewDrug('REFERENCE_MEDICATION');
        $assignment=$this->medication($p,$doctor,0,'UNIDENTIFIED_ACTIVE');$this->linkedOrigin(PatientMedicationAssignment::class,$assignment,$p,$doctor,0,$r);
        $this->post($this->medicationReviewUrl(0,$p,$r),['drug_id'=>$drug])->assertOk()
            ->assertSee('Это пробел справочника')->assertSee('Безопасность не установлена')->assertSee('Есть активные назначения без идентификатора справочника');
        [$other,$otherDoctor]=$this->registered(0);$this->attach($p,0,$otherDoctor);
        $this->actingAs($other)->postJson($this->medicationReviewUrl(0,$p,$r),['drug_id'=>$drug])->assertNotFound();
    }

    public function test_medication_review_ai_receives_only_boolean_flags_and_rejects_invalid_output(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>true,'registered_clinical.medication_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);$p=$this->patient($clinic->id,$doctor,'SECRET_PATIENT');$r=$this->completed($clinic->id,$p,$doctor,$user);
        $drug=$this->reviewDrug('SECRET_DRUG');$own=$this->condition($p,$doctor,'SECRET_STATE');$this->linkedOrigin(PatientCondition::class,$own,$p,$doctor,$clinic->id,$r);$this->warningRule($drug,$own,'SECRET_RULE');
        $ids=array_reverse(array_keys(RegisteredClinicalContextReview::CHECKS));$url=$this->medicationReviewUrl($clinic->id,$p,$r,true);
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>Http::sequence()->push(['message'=>['content'=>json_encode(['ids'=>$ids])]])->push(['message'=>['content'=>json_encode(['ids'=>['allergies','made_up']])]])]);
        $this->postJson($url,['drug_id'=>$drug])->assertUnprocessable();
        $this->post($url,['drug_id'=>$drug,'medication_review_confirmed'=>1,'prompt'=>'SECRET_CLIENT'])->assertOk()->assertSee('Порядок списка изменён локальной моделью');
        Http::assertSent(static function (\Illuminate\Http\Client\Request $request) use ($ids): bool {
            $sent=json_decode($request->data()['messages'][1]['content'],true);
            return $request->url()==='http://ollama:11434/api/chat' && $sent===['availability'=>[
                'diagnosis_present'=>true,'conditions_present'=>true,'medications_present'=>false,'labs_present'=>false,'context_complete'=>false,
                'catalog_warning_rule_match'=>true,'catalog_contraindication_name_match'=>false,'same_drug_active'=>false,
                'unidentified_active_medication'=>false,'catalog_warning_rules_present'=>true,'catalog_contraindications_present'=>false,'review_truncated'=>false,
            ],'checklist_ids'=>array_reverse($ids)];
        });
        $response=$this->post($url,['drug_id'=>$drug,'medication_review_confirmed'=>1])->assertOk()->assertSee('Ответ модели недоступен');
        foreach (RegisteredClinicalContextReview::CHECKS as $label) $response->assertSee($label);
        $this->post($url,['drug_id'=>$drug,'medication_review_confirmed'=>1])->assertStatus(429);
        Http::assertSentCount(2);
    }

    public function test_medication_review_rechecks_access_after_local_ai(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>true,'registered_clinical.medication_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);$p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);$drug=$this->reviewDrug('REFERENCE_MEDICATION');
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>function () use ($clinic,$doctor) {
            DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',$clinic->id)->update(['status'=>'suspended','is_primary'=>false]);
            return Http::response(['message'=>['content'=>json_encode(['ids'=>array_keys(RegisteredClinicalContextReview::CHECKS)])]]);
        }]);
        $this->postJson($this->medicationReviewUrl($clinic->id,$p,$r,true),['drug_id'=>$drug,'medication_review_confirmed'=>1])->assertForbidden();
        $this->assertDatabaseMissing('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'mode'=>'medication-context']);
    }

    public function test_changed_medication_rule_discards_model_order(): void
    {
        config(['registered_clinical.context_review_enabled'=>true,'registered_clinical.medication_review_enabled'=>true,'registered_clinical.medication_review_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);$p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);$drug=$this->reviewDrug('REFERENCE_MEDICATION');
        $own=$this->condition($p,$doctor,'OWN_STATE');$this->linkedOrigin(PatientCondition::class,$own,$p,$doctor,$clinic->id,$r);$this->warningRule($drug,$own,'RULE_BEFORE');
        Http::preventStrayRequests();Http::fake(['http://ollama:11434/api/chat'=>function () use ($drug) {
            DB::table('drug_conditions_rules')->where('drug_id',$drug)->update(['comment'=>'RULE_AFTER']);
            return Http::response(['message'=>['content'=>json_encode(['ids'=>array_keys(RegisteredClinicalContextReview::CHECKS)])]]);
        }]);
        $this->post($this->medicationReviewUrl($clinic->id,$p,$r,true),['drug_id'=>$drug,'medication_review_confirmed'=>1])->assertOk()->assertSee('Ответ модели недоступен')->assertSee('RULE_AFTER')->assertDontSee('RULE_BEFORE');
    }
}
