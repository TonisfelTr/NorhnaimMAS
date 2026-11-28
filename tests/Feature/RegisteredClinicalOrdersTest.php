<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\Anamnesis;
use App\Models\LabResearch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredClinicalOrdersTest extends TestCase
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
        $record=$this->visit($clinic,$patient,$doctor);
        $this->actingAs($user)->post(route('registration.clinical.encounters.save',$this->args($clinic,$patient,$record)),$this->payload())
            ->assertRedirect()->assertSessionHasNoErrors();
        return $record;
    }
    private function enabled(): void { config(['registered_clinical.orders_enabled'=>true]); }
    private function labUnit(int $clinic): int
    {
        return DB::table('laboratories')->insertGetId(['clinic_id'=>$clinic,'name'=>'Тестовая лаборатория','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
    }
    private function drug(): int
    {
        return DB::table('drugs')->insertGetId(['name'=>'Тестовый препарат','latin_name'=>'Testum','group'=>'1','ht_output_from'=>1,'ht_output_to'=>2,'forms'=>'[]','strict'=>false,'created_at'=>now(),'updated_at'=>now()]);
    }
    private function medication(int $drug): array
    {
        return ['drug_id'=>$drug,'starts_on'=>today()->toDateString(),'drug_form'=>'Тестовая форма','dosage'=>'Тестовая доза',
            'schedule'=>'Тестовая схема','doctor_instructions'=>'Тестовая инструкция','indication_text'=>'Тестовое показание',
            'contraindications_text'=>'Тестовая проверка','overdose_actions'=>'Тестовые действия','reviewed_safety'=>1];
    }
    private function orderUrl(int $clinic,int $patient,int $record,string $kind): string
    { return route('registration.clinical.orders.store',compact('clinic','patient','record','kind')); }

    public function test_disabled_by_default_and_unfinished_visit_denied(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor);
        config(['registered_clinical.orders_enabled'=>false]);
        $this->actingAs($user)->postJson($this->orderUrl($clinic->id,$p,$r,'medication'),[])->assertForbidden();
        $this->enabled();
        $this->postJson($this->orderUrl($clinic->id,$p,$r,'medication'),[])->assertStatus(409);
        $this->assertDatabaseCount('patient_medication_assignments',0);
    }

    public function test_manual_medication_keeps_its_scope_in_the_doctor_workspace(): void
    {
        $this->enabled(); [$user,$doctor]=$this->registered(0);
        $p=$this->patient(0,$doctor); $r=$this->completed(0,$p,$doctor,$user); $drug=$this->drug();
        $this->get(route('registration.clinical.orders.index',$this->args(0,$p,$r)))->assertOk();
        $this->post($this->orderUrl(0,$p,$r,'medication'),$this->medication($drug)+['doctor_id'=>999,'clinic_id'=>999,'patient_id'=>999])->assertRedirect()->assertSessionHasNoErrors();
        $id=DB::table('patient_medication_assignments')->where('patient_id',$p)->value('id');
        $this->assertDatabaseHas('patient_medication_assignments',['id'=>$id,'clinic_id'=>0,'doctor_id'=>$doctor->id,'created_by_user_id'=>$user->id]);
        $this->assertDatabaseHas('clinical_record_origins',['record_type'=>\App\Models\PatientMedicationAssignment::class,'record_id'=>$id,'registry_record_id'=>$r,'clinic_id'=>0,'source'=>'registered_context']);
        $this->get($this->cardUrl(0,$p,'assignments'))->assertOk()->assertSee('Тестовая инструкция');
        $this->get(route('registration.clinical.orders.index',$this->args(0,$p,$r)))
            ->assertOk()->assertSee('Тестовая инструкция');
    }

    public function test_patient_can_use_assignments_without_the_retired_orders_page(): void
    {
        $patientUser = User::factory()->create();
        $patientUser->assignRole(Role::findOrCreate('patients', 'web'));
        [$clinic] = $this->clinic('Клиника пациента');
        [, $doctor] = $this->registered($clinic->id);
        $patientId = $this->patient($clinic->id, $doctor);
        DB::table('patients')->where('id', $patientId)->update(['user_id' => $patientUser->id]);

        $this->actingAs($patientUser)->get(route('patients.assignments.index'))
            ->assertOk()->assertDontSee('/patient/registered-orders')->assertDontSee('из нового кабинета врача');
        $this->assertFalse(Route::has('patients.registered-orders.index'));
        $this->get('/patient/registered-orders')->assertNotFound();
    }

    public function test_foreign_doctor_and_strict_drug_cannot_create_orders(): void
    {
        $this->enabled(); [$user,$doctor]=$this->registered(0); [$other,$otherDoctor]=$this->registered(0);
        $p=$this->patient(0,$doctor); $r=$this->completed(0,$p,$doctor,$user);$drug=$this->drug();
        $this->attach($p,0,$otherDoctor);
        $this->actingAs($other)->postJson($this->orderUrl(0,$p,$r,'medication'),$this->medication($drug))->assertNotFound();
        DB::table('drugs')->where('id',$drug)->update(['strict'=>true]);
        $this->actingAs($user)->postJson($this->orderUrl(0,$p,$r,'medication'),$this->medication($drug))->assertUnprocessable();
        $this->assertDatabaseCount('patient_medication_assignments',0);
    }

    public function test_lab_order_targets_only_own_active_laboratory_and_matching_sample(): void
    {
        $this->enabled(); [$clinic]=$this->clinic('Клиника А'); [$other]=$this->clinic('Клиника Б'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);$lab=$this->labUnit($clinic->id);$foreign=$this->labUnit($other->id);$param=$this->labParameter('Тестовый параметр');
        $payload=['laboratory_id'=>$foreign,'planned_at'=>today()->toDateString(),'priority'=>'normal','sample_type'=>'кровь','param_ids'=>[$param]];
        $url=$this->orderUrl($clinic->id,$p,$r,'laboratory');
        $this->postJson($url,$payload)->assertNotFound();
        $payload['laboratory_id']=$lab;$payload['sample_type']='моча';$this->postJson($url,$payload)->assertUnprocessable();
        $payload['sample_type']='кровь';$this->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors();
        $id=DB::table('lab_researches')->where('patient_id',$p)->value('id');
        $this->assertDatabaseHas('lab_researches',['id'=>$id,'laboratory_id'=>$lab,'status'=>'ordered','doctor_id'=>$doctor->id]);
        $this->assertDatabaseHas('clinical_record_origins',['record_type'=>LabResearch::class,'record_id'=>$id,'registry_record_id'=>$r,'clinic_id'=>$clinic->id,'source'=>'registered_context']);
        $this->get($this->cardUrl($clinic->id,$p,'laboratory'))->assertOk()->assertSee('Исследование № '.$id);
    }

    public function test_instrumental_order_and_status_are_scoped_to_visit(): void
    {
        $this->enabled();[$user,$doctor]=$this->registered(0);$p=$this->patient(0,$doctor);$r=$this->completed(0,$p,$doctor,$user);$drug=$this->drug();
        $this->post($this->orderUrl(0,$p,$r,'instrumental'),['study_type'=>'ecg','name'=>'Тестовое исследование','priority'=>'normal','with_contrast'=>false,'indication'=>'Тестовое показание'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->cardUrl(0,$p,'instrumental'))->assertOk()->assertSee('Тестовое исследование');
        $this->post($this->orderUrl(0,$p,$r,'medication'),$this->medication($drug))->assertRedirect()->assertSessionHasNoErrors();
        $id=DB::table('patient_medication_assignments')->where('patient_id',$p)->value('id');
        $status=route('registration.clinical.orders.status',$this->args(0,$p,$r)+['assignment'=>$id]);
        [$other,$otherDoctor]=$this->registered(0);$this->attach($p,0,$otherDoctor);$otherRecord=$this->completed(0,$p,$otherDoctor,$other);
        $this->patchJson(route('registration.clinical.orders.status',$this->args(0,$p,$otherRecord)+['assignment'=>$id]),['status'=>'cancelled'])->assertNotFound();
        $this->actingAs($user)->patch($status,['status'=>'cancelled'])->assertRedirect();
        $this->assertDatabaseHas('patient_medication_assignments',['id'=>$id,'status'=>'cancelled']);
        $this->patchJson($status,['status'=>'completed'])->assertStatus(409);
    }

    private function draftFlags(): void
    {
        $this->enabled();
        config(['registered_clinical.prescription_drafts_enabled'=>true,'registered_clinical.reference_ai_enabled'=>false]);
    }

    private function draftArgs(): array
    {
        [$user,$doctor]=$this->registered(0);
        $patient=$this->patient(0,$doctor);
        $record=$this->completed(0,$patient,$doctor,$user);
        $drug=$this->drug();
        $this->post($this->orderUrl(0,$patient,$record,'medication'),$this->medication($drug))->assertRedirect()->assertSessionHasNoErrors();
        $assignment=(int)DB::table('patient_medication_assignments')->where('patient_id',$patient)->value('id');
        return [$user,$doctor,$patient,$record,$drug,$assignment];
    }

    private function draftPayload(): array
    {
        return ['quantity'=>1,'quantity_unit'=>'Тестовая единица','reviewed_safety'=>1];
    }

    public function test_prescription_draft_flags_and_completed_visit_are_required(): void
    {
        $this->enabled();
        [$user,$doctor]=$this->registered(0);$p=$this->patient(0,$doctor);$r=$this->visit(0,$p,$doctor);
        $url=route('registration.clinical.prescription-drafts.index',$this->args(0,$p,$r));
        config(['registered_clinical.prescription_drafts_enabled'=>false]);
        $this->actingAs($user)->get($url)->assertForbidden();
        $this->draftFlags();
        $this->get($url)->assertStatus(409);
        config(['registered_clinical.orders_enabled'=>false]);
        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('registered_prescription_drafts',0);
    }

    public function test_prescription_draft_is_not_an_issued_prescription_and_can_be_withdrawn(): void
    {
        $this->draftFlags();[$user,$doctor,$p,$r,$drug,$a]=$this->draftArgs();
        $args=$this->args(0,$p,$r);$target=$args+['assignment'=>$a];
        $store=route('registration.clinical.prescription-drafts.store',$target);
        $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertOk()->assertSee('Тестовый препарат')->assertSee('Не является рецептом');
        $this->postJson($store,['quantity'=>0,'quantity_unit'=>'test'])->assertUnprocessable();
        $this->post($store,$this->draftPayload()+['doctor_id'=>999,'patient_id'=>999,'clinic_id'=>999,'drug_id'=>999,'dosage'=>'Не должна сохраняться'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('registered_prescription_drafts',['assignment_id'=>$a,'created_by_user_id'=>$user->id,'quantity'=>1,'withdrawn_at'=>null]);
        $this->post($store,array_replace($this->draftPayload(),['quantity'=>2]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('registered_prescription_drafts',1);
        $this->assertDatabaseHas('registered_prescription_drafts',['assignment_id'=>$a,'quantity'=>2]);
        $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertOk()->assertSee('Черновик сохранён')->assertDontSee('Не должна сохраняться');
        $this->delete(route('registration.clinical.prescription-drafts.withdraw',$target))->assertRedirect();
        $this->assertNotNull(DB::table('registered_prescription_drafts')->where('assignment_id',$a)->value('withdrawn_at'));
        $this->assertDatabaseHas('patient_medication_assignments',['id'=>$a,'status'=>'active','dosage'=>'Тестовая доза']);
        $this->assertDatabaseCount('medical_prescriptions',0);
    }

    public function test_foreign_visit_and_foreign_private_doctor_cannot_open_or_save_draft(): void
    {
        $this->draftFlags();[$user,$doctor,$p,$r,$drug,$a]=$this->draftArgs();
        $args=$this->args(0,$p,$r);
        $anotherVisit=$this->completed(0,$p,$doctor,$user);
        $this->postJson(route('registration.clinical.prescription-drafts.store',$this->args(0,$p,$anotherVisit)+['assignment'=>$a]),$this->draftPayload())->assertNotFound();
        [$other,$otherDoctor]=$this->registered(0);$this->attach($p,0,$otherDoctor);
        $otherVisit=$this->completed(0,$p,$otherDoctor,$other);
        $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertNotFound();
        $this->postJson(route('registration.clinical.prescription-drafts.store',$this->args(0,$p,$otherVisit)+['assignment'=>$a]),$this->draftPayload())->assertNotFound();
        $this->assertDatabaseCount('registered_prescription_drafts',0);
    }

    public function test_cancelled_assignment_and_strict_drug_cannot_create_draft(): void
    {
        $this->draftFlags();[$user,$doctor,$p,$r,$drug,$a]=$this->draftArgs();
        $args=$this->args(0,$p,$r)+['assignment'=>$a];$url=route('registration.clinical.prescription-drafts.store',$args);
        DB::table('drugs')->where('id',$drug)->update(['strict'=>true]);
        $this->postJson($url,$this->draftPayload())->assertNotFound();
        DB::table('drugs')->where('id',$drug)->update(['strict'=>false]);
        $this->patch(route('registration.clinical.orders.status',$args),['status'=>'cancelled'])->assertRedirect();
        $this->postJson($url,$this->draftPayload())->assertNotFound();
        $this->assertDatabaseCount('registered_prescription_drafts',0);
    }

    private function referenceFixture(): array
    {
        $this->draftFlags();[$user,$doctor,$p,$r,$drug,$a]=$this->draftArgs();
        $code='F99';$diagnosis=DB::table('diagnoses')->where('code',$code)->value('id');
        if (!$diagnosis) $diagnosis=DB::table('diagnoses')->insertGetId(['code'=>$code,'title'=>'Тестовый диагноз','created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['diagnosis_code'=>$code]);
        $extra=$this->drug();DB::table('drugs')->where('id',$extra)->update(['name'=>'Тестовый строгий','strict'=>true]);
        $unlisted=$this->drug();DB::table('drugs')->where('id',$unlisted)->update(['name'=>'Тестовый FDA']);
        $deleted=$this->drug();DB::table('drugs')->where('id',$deleted)->update(['name'=>'Тестовый удалённый']);
        foreach ([$drug,$extra,$unlisted,$deleted] as $id) DB::table('medicine_indications')->insert([
            'medicine_id'=>$id,'diagnose_id'=>$diagnosis,'indicated_in_russia'=>$id!==$unlisted,'indicated_by_fda'=>true,
            'deleted_at'=>$id===$deleted?now():null,'created_at'=>now(),'updated_at'=>now(),
        ]);
        return [$p,$r,$drug];
    }

    public function test_reference_candidates_use_exact_encounter_code_and_exclude_strict_and_deleted_indications(): void
    {
        [$p,$r,$drug]=$this->referenceFixture();
        $reference=app(\App\Services\PrescriptionAiSelectionService::class)->referenceCandidates('F99');
        $this->assertSame([$drug],array_column($reference['items'],'id'));
        $this->assertSame([],app(\App\Services\PrescriptionAiSelectionService::class)->referenceCandidates('invalid clinical text')['items']);
        $this->get(route('registration.clinical.prescription-drafts.index',$this->args(0,$p,$r)))->assertOk()->assertSee('Код диагноза')->assertDontSee('Тестовый строгий')->assertDontSee('Тестовый FDA')->assertDontSee('Тестовый удалённый');
        $this->postJson(route('registration.clinical.prescription-drafts.reference-ai',$this->args(0,$p,$r)))->assertForbidden();
    }

    public function test_local_reference_ai_sends_only_reference_data_and_rejects_unknown_ids(): void
    {
        [$p,$r,$drug]=$this->referenceFixture();
        config(['registered_clinical.reference_ai_enabled'=>true,'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test']);
        $url=route('registration.clinical.prescription-drafts.reference-ai',$this->args(0,$p,$r));
        $http='http://ollama:11434/api/chat';
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([$http=>\Illuminate\Support\Facades\Http::sequence()
            ->push(['message'=>['content'=>json_encode(['ids'=>[$drug]])]])
            ->push(['message'=>['content'=>json_encode(['ids'=>[$drug+1000000]])]])]);
        $this->post($url,['patient_id'=>999,'diagnosis_code'=>'F00','prompt'=>'do not send'])->assertOk()->assertSee('выделено моделью');
        \Illuminate\Support\Facades\Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($http,$drug): bool {
            $data=$request->data();$sent=json_decode($data['messages'][1]['content'],true);
            return $request->url()===$http && array_keys($sent)===['diagnosis_code','reference_items']
                && $sent['diagnosis_code']==='F99' && array_column($sent['reference_items'],'id')===[$drug]
                && array_keys($sent['reference_items'][0])===['id','name','latin_name'];
        });
        $this->post($url)->assertOk()->assertSee('ИИ недоступен или ответ не прошёл проверку')->assertDontSee('выделено моделью');
        config(['llm.ollama.base_url'=>'https://example.test']);
        $this->post($url)->assertOk()->assertSee('ИИ недоступен или ответ не прошёл проверку');
        // The fourth request must still be rejected by the AI-specific limiter.
        $this->post($url)->assertStatus(429);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->assertDatabaseCount('registered_prescription_drafts',0);
    }

    private function reviewFixture(int $clinicId=0): array
    {
        $this->draftFlags();
        config(['registered_clinical.prescription_review_enabled'=>true]);
        [$user,$doctor]=$this->registered($clinicId);
        $p=$this->patient($clinicId,$doctor);$r=$this->completed($clinicId,$p,$doctor,$user);$drug=$this->drug();
        $this->post($this->orderUrl($clinicId,$p,$r,'medication'),$this->medication($drug))->assertRedirect()->assertSessionHasNoErrors();
        $a=(int)DB::table('patient_medication_assignments')->where('patient_id',$p)->value('id');
        $args=$this->args($clinicId,$p,$r);$target=$args+['assignment'=>$a];
        $this->post(route('registration.clinical.prescription-drafts.store',$target),$this->draftPayload())->assertRedirect()->assertSessionHasNoErrors();
        return [$user,$doctor,$p,$r,$drug,$a,$args,$target];
    }

    private function reviewPage(array $args,int $a): array
    {
        return $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertOk()->viewData('confirmations')[$a];
    }

    private function reviewPayload(string $token): array
    {
        return ['snapshot_token'=>$token,'reviewed_content'=>1,'acknowledge_not_issued'=>1];
    }

    public function test_review_requires_flags_and_explicit_acknowledgement(): void
    {
        [, , , , ,$a,$args,$target]=$this->reviewFixture();
        $url=route('registration.clinical.prescription-drafts.confirm',$target);
        $token=$this->reviewPage($args,$a)['token'];
        config(['registered_clinical.prescription_review_enabled'=>false]);
        $this->postJson($url,$this->reviewPayload($token))->assertForbidden();
        config(['registered_clinical.prescription_review_enabled'=>true]);
        $this->postJson($url,['snapshot_token'=>$token,'reviewed_content'=>1])->assertUnprocessable();
        $this->postJson($url,$this->reviewPayload(str_repeat('0',64)))->assertStatus(409);
        $this->assertDatabaseCount('registered_prescription_reviews',0);
    }

    public function test_review_is_idempotent_and_never_creates_an_issued_prescription(): void
    {
        [$user, , , , ,$a,$args,$target]=$this->reviewFixture();
        $url=route('registration.clinical.prescription-drafts.confirm',$target);
        $token=$this->reviewPage($args,$a)['token'];
        $this->post($url,$this->reviewPayload($token)+['doctor_id'=>999,'quantity'=>999])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url,$this->reviewPayload($token))->assertRedirect();
        $this->assertNotNull($this->reviewPage($args,$a)['confirmed_at']);
        $this->assertDatabaseCount('registered_prescription_reviews',1);
        $this->assertDatabaseHas('registered_prescription_reviews',['confirmed_by_user_id'=>$user->id,'fingerprint'=>$token]);
        $this->assertDatabaseHas('registered_prescription_drafts',['assignment_id'=>$a,'quantity'=>1]);
        $this->assertDatabaseCount('medical_prescriptions',0);
    }

    public function test_resaving_and_withdrawing_draft_invalidate_previous_review(): void
    {
        [, , , , ,$a,$args,$target]=$this->reviewFixture();
        $url=route('registration.clinical.prescription-drafts.confirm',$target);
        $token=$this->reviewPage($args,$a)['token'];
        $this->post($url,$this->reviewPayload($token))->assertRedirect();
        $store=route('registration.clinical.prescription-drafts.store',$target);
        $this->post($store,$this->draftPayload())->assertRedirect();
        $this->assertNull($this->reviewPage($args,$a)['confirmed_at']);
        $this->postJson($url,$this->reviewPayload($token))->assertStatus(409);
        $second=$this->reviewPage($args,$a)['token'];
        $this->post($url,$this->reviewPayload($second))->assertRedirect();
        $this->delete(route('registration.clinical.prescription-drafts.withdraw',$target))->assertRedirect();
        $this->postJson($url,$this->reviewPayload($second))->assertNotFound();
        $this->post($store,$this->draftPayload())->assertRedirect();
        $this->assertNull($this->reviewPage($args,$a)['confirmed_at']);
        $this->assertDatabaseCount('registered_prescription_reviews',2);
    }

    public function test_protocol_and_assignment_changes_require_a_fresh_confirmation(): void
    {
        [, , ,$r, ,$a,$args,$target]=$this->reviewFixture();
        $url=route('registration.clinical.prescription-drafts.confirm',$target);
        $token=$this->reviewPage($args,$a)['token'];
        $this->post($url,$this->reviewPayload($token))->assertRedirect();
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['conclusion'=>'Изменённый протокол']);
        $this->assertNull($this->reviewPage($args,$a)['confirmed_at']);
        $this->postJson($url,$this->reviewPayload($token))->assertStatus(409);
        $second=$this->reviewPage($args,$a)['token'];
        DB::table('patient_medication_assignments')->where('id',$a)->update(['schedule'=>'Изменённая схема']);
        $this->postJson($url,$this->reviewPayload($second))->assertStatus(409);
        $this->post($url,$this->reviewPayload($this->reviewPage($args,$a)['token']))->assertRedirect();
        $this->assertDatabaseCount('registered_prescription_reviews',2);
    }

    public function test_foreign_private_doctor_cannot_confirm_another_physicians_draft(): void
    {
        [$user,$doctor,$p,$r, ,$a,$args,$target]=$this->reviewFixture();
        $token=$this->reviewPage($args,$a)['token'];
        [$other,$otherDoctor]=$this->registered(0);$this->attach($p,0,$otherDoctor);
        $otherRecord=$this->completed(0,$p,$otherDoctor,$other);
        $this->postJson(route('registration.clinical.prescription-drafts.confirm',$target),$this->reviewPayload($token))->assertNotFound();
        $this->postJson(route('registration.clinical.prescription-drafts.confirm',$this->args(0,$p,$otherRecord)+['assignment'=>$a]),$this->reviewPayload($token))->assertNotFound();
        $this->assertDatabaseCount('registered_prescription_reviews',0);
    }

    public function test_clinic_review_rechecks_license_and_drug_eligibility(): void
    {
        [$clinic,$license]=$this->clinic('Тестовая клиника');
        [, , , ,$drug,$a,$args,$target]=$this->reviewFixture((int)$clinic->id);
        $url=route('registration.clinical.prescription-drafts.confirm',$target);
        $token=$this->reviewPage($args,$a)['token'];
        DB::table('drugs')->where('id',$drug)->update(['strict'=>true]);
        $this->postJson($url,$this->reviewPayload($token))->assertNotFound();
        DB::table('drugs')->where('id',$drug)->update(['strict'=>false]);
        $this->post($url,$this->reviewPayload($this->reviewPage($args,$a)['token']))->assertRedirect();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $this->postJson($url,$this->reviewPayload($token))->assertForbidden();
        $this->assertDatabaseCount('registered_prescription_reviews',1);
        $this->assertDatabaseCount('medical_prescriptions',0);
    }

    private function confirmedPrintFixture(int $clinicId=0): array
    {
        $fixture=$this->reviewFixture($clinicId);
        [, , , , ,$a,$args,$target]=$fixture;
        $token=$this->reviewPage($args,$a)['token'];
        $this->post(route('registration.clinical.prescription-drafts.confirm',$target),$this->reviewPayload($token))->assertRedirect();
        config(['registered_clinical.prescription_print_preview_enabled'=>true]);
        return [$fixture,$token,route('registration.clinical.prescription-drafts.print-preview',$target)];
    }

    public function test_print_preview_requires_all_flags_and_current_confirmation(): void
    {
        [, , , , ,$a,$args,$target]=$this->reviewFixture();
        $token=$this->reviewPage($args,$a)['token'];
        $url=route('registration.clinical.prescription-drafts.print-preview',$target);
        $this->post($url,['snapshot_token'=>$token])->assertForbidden();
        config(['registered_clinical.prescription_print_preview_enabled'=>true]);
        $this->post($url,['snapshot_token'=>$token])->assertStatus(409);
        $this->post($url,['snapshot_token'=>str_repeat('0',64)])->assertStatus(409);
        $this->post(route('registration.clinical.prescription-drafts.confirm',$target),$this->reviewPayload($token))->assertRedirect();
        config(['registered_clinical.prescription_review_enabled'=>false]);
        $this->post($url,['snapshot_token'=>$token])->assertForbidden();
        config(['registered_clinical.prescription_review_enabled'=>true,'registered_clinical.prescription_drafts_enabled'=>false]);
        $this->post($url,['snapshot_token'=>$token])->assertForbidden();
        config(['registered_clinical.prescription_drafts_enabled'=>true,'registered_clinical.orders_enabled'=>false]);
        $this->post($url,['snapshot_token'=>$token])->assertForbidden();
        $this->assertDatabaseCount('registered_prescription_print_previews',0);
    }

    public function test_private_print_preview_uses_confirmed_fields_and_actual_ip_identity(): void
    {
        [[$user,$doctor,$p,$r,$drug,$a,$args,$target],$token,$url]=$this->confirmedPrintFixture();
        $activation=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail()->payload['activation'];
        DB::table('medical_organizations')->where('id',$activation['medical_organization_id'])->update(['name'=>'ИП Проверенный','contact_phone'=>'+70000000000']);
        DB::table('medical_organization_licenses')->where('id',$activation['license_id'])->update([
            'issuer'=>'Тестовый орган','verification_payload'=>json_encode(['activity_address'=>'Адрес практики','secret'=>'НЕ ПОКАЗЫВАТЬ'])]);
        $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertOk()->assertSee('Контрольный лист для печати');
        $response=$this->post($url,['snapshot_token'=>$token,'quantity'=>999,'doctor_id'=>999,'organization_name'=>'ПОДМЕНА','dosage'=>'ПОДМЕНА']);
        $response->assertOk()->assertSee('НЕ РЕЦЕПТ')->assertSee('ИП Проверенный')->assertSee('Адрес практики')->assertSee('Тестовый орган')
            ->assertSee('Тестовая доза')->assertDontSee('ПОДМЕНА')->assertDontSee('НЕ ПОКАЗЫВАТЬ')->assertHeader('Referrer-Policy','no-referrer');
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $sheet=$response->viewData('sheet');
        $this->assertSame(1,$sheet['quantity']);$this->assertSame((int)$activation['medical_organization_id'],$sheet['identity']['organization_id']);
        $this->assertSame((int)$activation['license_id'],$sheet['identity']['license_id']);
        $this->assertContains('Единица дозы',$sheet['missing']);
        $this->assertDatabaseHas('registered_prescription_print_previews',['review_id'=>$sheet['review_id'],'user_id'=>$user->id]);
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->assertDatabaseCount('registered_prescription_reviews',1);
    }

    public function test_print_preview_never_uses_stale_review_after_source_change_or_withdrawal(): void
    {
        [[, , ,$r, ,$a,$args,$target],$token,$url]=$this->confirmedPrintFixture();
        $this->post($url,['snapshot_token'=>$token])->assertOk();
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['conclusion'=>'Новый текст протокола']);
        $this->post($url,['snapshot_token'=>$token])->assertStatus(409);
        $next=$this->reviewPage($args,$a)['token'];
        $this->post($url,['snapshot_token'=>$next])->assertStatus(409);
        $this->post(route('registration.clinical.prescription-drafts.confirm',$target),$this->reviewPayload($next))->assertRedirect();
        $this->post(route('registration.clinical.prescription-drafts.store',$target),$this->draftPayload())->assertRedirect();
        $this->post($url,['snapshot_token'=>$next])->assertStatus(409);
        $this->delete(route('registration.clinical.prescription-drafts.withdraw',$target))->assertRedirect();
        $this->post($url,['snapshot_token'=>$next])->assertNotFound();
        $this->assertDatabaseCount('registered_prescription_print_previews',1);
    }

    public function test_foreign_private_doctor_cannot_print_confirmed_assignment(): void
    {
        [[, ,$p, , ,$a, ,$target],$token,$url]=$this->confirmedPrintFixture();
        [$other,$otherDoctor]=$this->registered(0);$this->attach($p,0,$otherDoctor);
        $otherRecord=$this->completed(0,$p,$otherDoctor,$other);
        $this->post($url,['snapshot_token'=>$token])->assertNotFound();
        $this->post(route('registration.clinical.prescription-drafts.print-preview',$this->args(0,$p,$otherRecord)+['assignment'=>$a]),['snapshot_token'=>$token])->assertNotFound();
        $this->assertDatabaseCount('registered_prescription_print_previews',0);
    }

    public function test_clinic_print_uses_licensed_site_and_rechecks_license_and_drug(): void
    {
        [$clinic,$license]=$this->clinic('Клиника контрольного листа');
        [[, , , ,$drug, , ,$target],$token,$url]=$this->confirmedPrintFixture((int)$clinic->id);
        $response=$this->post($url,['snapshot_token'=>$token])->assertOk()->assertSee('Клиника контрольного листа')->assertSee('Тестовый адрес');
        $identity=$response->viewData('sheet')['identity'];
        $this->assertSame((int)$clinic->medical_organization_id,$identity['organization_id']);
        $this->assertSame($license,$identity['license_id']);
        DB::table('drugs')->where('id',$drug)->update(['strict'=>true]);
        $this->post($url,['snapshot_token'=>$token])->assertNotFound();
        DB::table('drugs')->where('id',$drug)->update(['strict'=>false]);
        DB::table('medical_organization_licenses')->where('id',$license)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $this->post($url,['snapshot_token'=>$token])->assertForbidden();
        $this->assertDatabaseCount('registered_prescription_print_previews',1);
    }

    public function test_missing_ip_identity_fields_are_explicit_and_no_network_or_prescription_write_occurs(): void
    {
        [[ $user, , , , , , , ],$token,$url]=$this->confirmedPrintFixture();
        $activation=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail()->payload['activation'];
        DB::table('medical_organization_licenses')->where('id',$activation['license_id'])->update(['issuer'=>null,'issued_at'=>null,'verification_payload'=>null]);
        \Illuminate\Support\Facades\Http::fake();
        $response=$this->post($url,['snapshot_token'=>$token])->assertOk()->assertSee('Не заполнены')->assertSee('Дата выдачи лицензии')->assertSee('Орган, выдавший лицензию');
        $this->assertContains('Адрес места медицинской деятельности',$response->viewData('sheet')['missing']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->assertDatabaseCount('registered_prescription_print_previews',1);
    }

    private function paperFixture(int $clinicId=0): array
    {
        [$fixture,,$preview]=$this->confirmedPrintFixture($clinicId);
        [$user,$doctor,$patient,$record,$drug,$assignment,$args,$target]=$fixture;
        // Complete the synthetic data missing from the original draft fixture.
        DB::table('patient_medication_assignments')->where('id',$assignment)->update(['dosage_unit'=>'Тестовая единица дозы']);
        $org=$clinicId===0 ? RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail()->payload['activation']['medical_organization_id'] : DB::table('clinics')->where('id',$clinicId)->value('medical_organization_id');
        DB::table('medical_organizations')->where('id',$org)->update(['contact_phone'=>'+70000000000']);
        DB::table('medical_organization_licenses')->where('medical_organization_id',$org)->update(['issuer'=>'Тестовый орган','verification_payload'=>json_encode(['activity_address'=>'Адрес практики'])]);
        $token=$this->reviewPage($args,$assignment)['token'];
        $this->post(route('registration.clinical.prescription-drafts.confirm',$target),$this->reviewPayload($token))->assertRedirect();
        config(['registered_clinical.paper_prescription_issue_enabled'=>true]);
        $paper=$this->post($preview,['snapshot_token'=>$token])->assertOk()->viewData('paper');
        $this->assertSame([],$paper['missing']);
        $payload=['snapshot_token'=>$token,'paper_token'=>$paper['token'],'form'=>'107-1/у','issued_on'=>$paper['day'],'validity_days'=>60,
            'dispensing_strength'=>'Тестовая дозировка формы','paper_use'=>'Тестовый способ применения','official_reference'=>'Тестовая ссылка на источник',
            'confirmed_ordinary_form'=>1,'confirmed_identity_and_content'=>1,'confirmed_signed_and_handed_over'=>1];
        return [$fixture,$payload,route('registration.clinical.prescription-drafts.paper-issue.store',$target),route('registration.clinical.prescription-drafts.paper-issue.show',$target)];
    }

    public function test_paper_issue_is_disabled_and_requires_human_attestations_and_supported_form(): void
    {
        [,$payload,$url]=$this->paperFixture();
        config(['registered_clinical.paper_prescription_issue_enabled'=>false]);
        $this->postJson($url,$payload)->assertForbidden();
        config(['registered_clinical.paper_prescription_issue_enabled'=>true]);
        $this->postJson($url,array_replace($payload,['confirmed_signed_and_handed_over'=>false]))->assertUnprocessable();
        $this->postJson($url,array_replace($payload,['form'=>'148-1/у-88']))->assertUnprocessable();
        $this->postJson($url,array_replace($payload,['validity_days'=>365]))->assertUnprocessable();
        $this->postJson($url,array_replace($payload,['issued_on'=>'2000-01-01']))->assertUnprocessable();
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
    }

    public function test_paper_issue_records_once_and_does_not_create_legacy_prescription(): void
    {
        [[$user,$doctor,$patient,$record,$drug,$assignment,$args,$target],$payload,$url,$show]=$this->paperFixture();
        \Illuminate\Support\Facades\Http::fake();
        $this->post($url,$payload+['patient_id'=>999,'doctor_id'=>999,'quantity'=>999])->assertRedirect($show);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->post($url,$payload)->assertRedirect($show);
        $this->postJson($url,array_replace($payload,['dispensing_strength'=>'Другая дозировка']))->assertStatus(409);
        $this->assertDatabaseCount('registered_paper_prescription_issues',1);
        $this->assertDatabaseCount('medical_prescriptions',0);
        $issue=DB::table('registered_paper_prescription_issues')->first();
        $this->assertSame($patient,(int)$issue->patient_id);$this->assertSame((int)$doctor->id,(int)$issue->doctor_id);
        $this->assertStringNotContainsString('Тестовая дозировка формы',$issue->encrypted_snapshot);
        $snapshot=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($issue->encrypted_snapshot),true);
        $this->assertSame(1,$snapshot['sheet']['quantity']);
        $this->assertSame('Тестовая дозировка формы',$snapshot['paper']['dispensing_strength']);
        $this->get($show)->assertOk()->assertSee('НЕ РЕЦЕПТ')->assertHeader('Referrer-Policy','no-referrer');
        $this->postJson(route('registration.clinical.prescription-drafts.store',$target),$this->draftPayload())->assertStatus(409);
        $this->deleteJson(route('registration.clinical.prescription-drafts.withdraw',$target))->assertStatus(409);
    }

    public function test_paper_issue_rejects_stale_identity_and_protocol(): void
    {
        [[$user, , ,$record],$payload,$url]=$this->paperFixture();
        $activation=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail()->payload['activation'];
        DB::table('medical_organizations')->where('id',$activation['medical_organization_id'])->update(['contact_phone'=>'+71111111111']);
        $this->postJson($url,$payload)->assertStatus(409);
        DB::table('medical_encounters')->where('registry_record_id',$record)->update(['conclusion'=>'Изменённый протокол']);
        $this->postJson($url,$payload)->assertStatus(409);
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
    }

    public function test_paper_issue_checks_clinic_license_and_blocks_foreign_doctor(): void
    {
        [$clinic,$license]=$this->clinic('Клиника бумажного рецепта');
        [[$user,$doctor,$patient,$record,$drug,$assignment,$args,$target],$payload,$url,$show]=$this->paperFixture((int)$clinic->id);
        $this->post($url,$payload)->assertRedirect($show);
        [$other,$otherDoctor]=$this->registered((int)$clinic->id);
        $this->actingAs($other)->postJson($url,$payload)->assertNotFound();
        $this->get($show)->assertNotFound();
        $this->actingAs($user);
        DB::table('medical_organization_licenses')->where('id',$license)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $this->postJson($url,$payload)->assertForbidden();
        $this->get($show)->assertForbidden();
        $this->assertDatabaseCount('registered_paper_prescription_issues',1);
    }

    public function test_paper_issue_refuses_incomplete_identity_and_strict_catalog_entries(): void
    {
        [[$user, , , ,$drug, , ,$target],$payload,$url]=$this->paperFixture();
        $activation=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail()->payload['activation'];
        DB::table('medical_organization_licenses')->where('id',$activation['license_id'])->update(['issuer'=>null]);
        $preview=$this->post(route('registration.clinical.prescription-drafts.print-preview',$target),['snapshot_token'=>$payload['snapshot_token']])->assertOk()->viewData('paper');
        $this->assertContains('Орган, выдавший лицензию',$preview['missing']);
        $this->postJson($url,array_replace($payload,['paper_token'=>$preview['token']]))->assertUnprocessable();
        DB::table('drugs')->where('id',$drug)->update(['strict'=>true]);
        $this->postJson($url,$payload)->assertNotFound();
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
    }

    public function test_paper_issue_checks_raw_birth_date_at_adult_age_boundary(): void
    {
        $this->freezeTime();
        [[$user,$doctor,$patient,$record,$drug,$assignment,$args,$target],$payload,$url,$show]=$this->paperFixture();
        $previewUrl=route('registration.clinical.prescription-drafts.print-preview',$target);
        $confirmUrl=route('registration.clinical.prescription-drafts.confirm',$target);
        $adultCutoff=now('Asia/Tomsk')->startOfDay()->subYearsNoOverflow(18);
        $message='Поддерживается только взрослый пациент с указанной датой рождения';
        foreach ([[$adultCutoff->copy()->addDay()->toDateString(),false],[$adultCutoff->toDateString(),true]] as [$birth,$adult]) {
            DB::table('patients')->where('id',$patient)->update(['birth_at'=>$birth]);
            $token=$this->reviewPage($args,$assignment)['token'];
            $this->post($confirmUrl,$this->reviewPayload($token))->assertRedirect();
            $paper=$this->post($previewUrl,['snapshot_token'=>$token])->assertOk()->viewData('paper');
            $request=array_replace($payload,['snapshot_token'=>$token,'paper_token'=>$paper['token'],'issued_on'=>$paper['day']]);
            if (!$adult) {
                $this->assertContains($message,$paper['missing']);
                $this->postJson($url,$request)->assertUnprocessable();
                $this->assertDatabaseCount('registered_paper_prescription_issues',0);
            } else {
                $this->assertSame([],$paper['missing']);
                $this->post($url,$request)->assertRedirect($show);
                $this->assertDatabaseCount('registered_paper_prescription_issues',1);
            }
        }
    }

    private function paperFormFixture(int $clinicId=0): array
    {
        [$fixture,$payload,,$show]=$this->paperFixture($clinicId);
        $target=$fixture[7];
        config(['registered_clinical.paper_prescription_form_enabled'=>true]);
        return [$fixture,$payload,route('registration.clinical.prescription-drafts.paper-form',$target),
            route('registration.clinical.prescription-drafts.paper-issue.prepared',$target),$show];
    }

    public function test_paper_form_is_disabled_by_default_and_requires_ordinary_form_review(): void
    {
        [,$payload,$prepare,$issue]=$this->paperFormFixture();
        config(['registered_clinical.paper_prescription_form_enabled'=>false]);
        $this->postJson($prepare,$payload)->assertForbidden();
        $this->postJson($issue,$payload)->assertForbidden();
        config(['registered_clinical.paper_prescription_form_enabled'=>true]);
        $this->postJson($prepare,array_replace($payload,['confirmed_ordinary_form'=>0]))->assertUnprocessable();
        $this->postJson($prepare,array_replace($payload,['form'=>'148-1/у-88']))->assertUnprocessable();
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
    }

    public function test_prepare_paper_form_does_not_issue_and_ignores_foreign_payload_identifiers(): void
    {
        [,$payload,$prepare]=$this->paperFormFixture();
        unset($payload['confirmed_signed_and_handed_over']);
        \Illuminate\Support\Facades\Http::fake();
        $count=DB::table('registered_prescription_print_previews')->count();
        $r=$this->post($prepare,$payload+['patient_id'=>999,'doctor_id'=>999,'quantity'=>999,'okpo'=>'1234567890'])->assertOk()
            ->assertSee('Оборотная сторона')->assertSee('1094н')->assertHeader('Referrer-Policy','no-referrer');
        $this->assertSame(1,$r->viewData('sheet')['quantity']);
        $this->assertSame('1234567890',$r->viewData('layout')['okpo']);
        $this->assertNotEmpty($r->viewData('layout')['patient_initials']);
        $this->assertDatabaseCount('registered_prescription_print_previews',$count+1);
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
        $this->assertDatabaseCount('medical_prescriptions',0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_prepared_paper_issue_requires_exact_prepared_content_and_is_idempotent(): void
    {
        [,$payload,$prepare,$issue,$show]=$this->paperFormFixture();
        $payload+=['okud'=>'1234567','okpo'=>'1234567890'];
        $payload['paper_use']="Тестовая строка 1\nТестовая строка 2";
        $r=$this->post($prepare,$payload)->assertOk();
        $data=$payload+['preparation_token'=>$r->viewData('preparationToken')];
        $data['paper_use']=str_replace("\n","\r\n",$data['paper_use']);
        $this->postJson($issue,$payload)->assertUnprocessable();
        $this->postJson($issue,array_replace($data,['paper_use'=>'Изменённый текст']))->assertStatus(409);
        $this->postJson($issue,array_replace($data,['okpo'=>'12345678']))->assertStatus(409);
        $this->postJson($issue,array_replace($data,['confirmed_signed_and_handed_over'=>0]))->assertUnprocessable();
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
        $this->post($issue,$data)->assertRedirect($show);
        $this->post($issue,$data)->assertRedirect($show);
        $this->assertDatabaseCount('registered_paper_prescription_issues',1);
        $snapshot=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('registered_paper_prescription_issues')->value('encrypted_snapshot')),true);
        $this->assertSame('1234567890',$snapshot['paper']['preparation']['okpo']);
        $this->assertSame($payload['paper_use'],$snapshot['paper']['paper_use']);
        $this->get($show)->assertOk()->assertSee('Подготовка бланка в системе');
        $this->postJson($prepare,$payload)->assertStatus(409);
    }

    public function test_prepared_paper_form_rechecks_membership_and_identity_before_recording(): void
    {
        [$clinic,$license]=$this->clinic('Клиника подготовки рецепта');
        [[$user, , , , , , , ],$payload,$prepare,$issue]=$this->paperFormFixture((int)$clinic->id);
        $r=$this->post($prepare,$payload)->assertOk();
        $data=$payload+['preparation_token'=>$r->viewData('preparationToken')];
        [$other]=$this->registered((int)$clinic->id);
        $this->actingAs($other)->postJson($prepare,$payload)->assertNotFound();
        $this->postJson($issue,$data)->assertNotFound();
        $this->actingAs($user);
        DB::table('medical_organizations')->where('id',$clinic->medical_organization_id)->update(['contact_phone'=>'+71111111111']);
        $this->postJson($issue,$data)->assertStatus(409);
        DB::table('medical_organization_licenses')->where('id',$license)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $this->postJson($prepare,$payload)->assertForbidden();
        $this->postJson($issue,$data)->assertForbidden();
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
    }

    public function test_recorded_paper_snapshot_survives_changes_and_is_not_visible_after_access_revocation(): void
    {
        [[$user,$doctor,$patient,$record,$drug,$assignment],$payload,$url,$show]=$this->paperFixture();
        $this->post($url,$payload)->assertRedirect($show);
        DB::table('patient_medication_assignments')->where('id',$assignment)->update(['schedule'=>'НОВАЯ СХЕМА','status'=>'cancelled','cancelled_at'=>now()]);
        $response=$this->get($show)->assertOk()->assertDontSee('НОВАЯ СХЕМА');
        $this->assertSame('Тестовая схема',$response->viewData('snapshot')['sheet']['schedule']);
        DB::table('private_practice_patients')->where('patient_id',$patient)->where('doctor_id',$doctor->id)->update(['is_active'=>false]);
        $this->get($show)->assertNotFound();
        $this->assertDatabaseCount('registered_paper_prescription_issues',1);
    }

    public function test_clinical_hold_denies_orders_and_paper_issue_without_changing_historical_records(): void
    {
        [$fixture,$payload,$prepare,$issue]=$this->paperFormFixture();
        [$user,$doctor,$patient,$record,$drug,$assignment,$args,$target]=$fixture;
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.clinical_hold_management_enabled'=>true]);
        $admin=User::factory()->create(); $admin->assignRole(Role::findOrCreate('admins','web'));
        $holds=app(\App\Services\RegistrationClinicalHolds::class);
        $id=(int)$doctor->id;
        $holds->decide($admin,'doctor',$id,['version'=>$holds->inspect($admin,'doctor',$id)['version'],
            'decision'=>'hold','reference'=>'Тестовый акт','checked'=>'1']);
        $this->get(route('registration.clinical.orders.index',$args))->assertOk();
        $this->get(route('registration.clinical.prescription-drafts.index',$args))->assertOk();
        $this->postJson($this->orderUrl(0,$patient,$record,'medication'),$this->medication($drug))->assertForbidden();
        $this->patchJson(route('registration.clinical.orders.status',$target),['status'=>'cancelled'])->assertForbidden();
        $this->postJson($prepare,$payload)->assertForbidden();
        $this->postJson($issue,$payload)->assertForbidden();
        $this->postJson(route('registration.clinical.prescription-drafts.store',$target),$this->draftPayload())->assertForbidden();
        $this->assertDatabaseCount('patient_medication_assignments',1);
        $this->assertDatabaseCount('registered_paper_prescription_issues',0);
        $this->assertDatabaseHas('patient_medication_assignments',['id'=>$assignment,'status'=>'active']);
    }
}
