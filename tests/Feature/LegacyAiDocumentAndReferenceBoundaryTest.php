<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\GenerateMedicalDocumentAiTask;
use App\Models\AiMedicalDocumentTask;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientCondition;
use App\Models\User;
use App\Services\AnamnesisAnalyzeService;
use App\Services\MedicalDocumentAiTaskRunner;
use App\Services\MedicalDocuments\PatientMedicalContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyAiDocumentAndReferenceBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): array
    {
        $clinic=Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk']);
        $user=User::factory()->create(); $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id]);
        $patient=DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент','birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        return [$user,$doctor,$clinic,$patient];
    }

    private function referenceDrug(string $name): int
    {
        return DB::table('drugs')->insertGetId(['name'=>$name,'latin_name'=>$name.'Latin','group'=>'1','ht_output_from'=>1,'ht_output_to'=>2,'forms'=>'[]','strict'=>false,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function diagnosis(string $code): int
    {
        return DB::table('diagnoses')->where('code',$code)->value('id') ?: DB::table('diagnoses')->insertGetId(['title'=>'Тест '.$code,'code'=>$code,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function task(User $user,int $patient,string $status): AiMedicalDocumentTask
    {
        return AiMedicalDocumentTask::query()->create(['user_id'=>$user->id,'patient_id'=>$patient,'mode'=>'medical_extract','status'=>$status,'progress'=>5,'request_payload'=>['mode'=>'medical_extract'],'result_payload'=>$status==='completed'?['document'=>['draft'=>['text'=>'SECRET_OLD_DOCUMENT']]]:null]);
    }

    public function test_reference_search_uses_only_clinic_diagnosis_not_global_diagnosis(): void
    {
        [$user,$doctor,$clinic,$patient]=$this->fixture('А'); [,,$foreignClinic]=$this->fixture('Б');
        $own=$this->diagnosis('F98.8');$foreign=$this->diagnosis('F99');
        DB::table('patients')->where('id',$patient)->update(['diagnose_id'=>$foreign]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patient,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        foreach ([[$clinic->id,$own],[$foreignClinic->id,$foreign]] as [$clinicId,$diagnosisId]) {
            DB::table('patient_diagnosis_history')->insert(['patient_id'=>$patient,'diagnose_id'=>$diagnosisId,'clinic_id'=>$clinicId,'doctor_id'=>$doctor->id,'user_id'=>$user->id,'source'=>'clinic_manual_current','set_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $a=$this->referenceDrug('SCOPE_OWN');$b=$this->referenceDrug('SCOPE_OTHER');
        foreach ([[$a,$own],[$b,$foreign]] as [$id,$diagnosisId]) {
            DB::table('medicine_indications')->insert(['medicine_id'=>$id,'diagnose_id'=>$diagnosisId,'indicated_in_russia'=>true,'created_at'=>now(),'updated_at'=>now()]);
        }
        $url=route('api.drugs.search',['patient_id'=>$patient,'indication_source'=>'russia','q'=>'SCOPE','diagnosis_code'=>'F99']);
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$a)->assertJsonPath('clinical_context_complete',false);
        DB::table('patient_diagnosis_history')->where('patient_id',$patient)->where('clinic_id',$clinic->id)->delete();
        $this->getJson($url)->assertOk()->assertJsonCount(0,'results')->assertJsonPath('clinical_context_complete',false);
    }

    public function test_reference_search_conditions_do_not_depend_on_other_clinics_or_unknown_origin(): void
    {
        [$user,$doctor,$clinic,$patient]=$this->fixture('А'); [,,$otherClinic,$otherPatient]=$this->fixture('Б');
        $ids=[];
        foreach ([['OWN',$clinic->id],['FOREIGN',$otherClinic->id],['UNKNOWN',null]] as $i=>[$name,$cid]) {
            $drug=$this->referenceDrug('SCOPE_'.$name);$ids[]=$drug;
            $condition=DB::table('clinical_conditions')->insertGetId(['name'=>$name,'slug'=>'scope-'.strtolower($name),'created_at'=>now(),'updated_at'=>now()]);
            $contra=DB::table('contraindications_types')->insertGetId(['code'=>950+$i,'name'=>$name,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('medicine_contraindications')->insert(['drug_id'=>$drug,'contraindication_id'=>$contra,'type'=>'1','created_at'=>now(),'updated_at'=>now()]);
            $record=DB::table('patient_conditions')->insertGetId(['patient_id'=>$patient,'condition_id'=>$condition,'created_by'=>$user->id,'status'=>'active','source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
            if ($cid!==null) DB::table('clinical_record_origins')->insert(['record_type'=>PatientCondition::class,'record_id'=>$record,'patient_id'=>$patient,'doctor_id'=>$doctor->id,'clinic_id'=>$cid,'user_id'=>$user->id,'source'=>'created','captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $result=$this->actingAs($user)->getJson(route('api.drugs.search',['patient_id'=>$patient,'q'=>'SCOPE']))->assertOk()->assertJsonPath('clinical_context_complete',false);
        $visible=collect($result->json('results'))->pluck('id')->all();
        $this->assertNotContains($ids[0],$visible);$this->assertContains($ids[1],$visible);$this->assertContains($ids[2],$visible);
        $this->getJson(route('api.drugs.search',['patient_id'=>$otherPatient]))->assertNotFound();
        $this->getJson(route('api.drugs.search',['q'=>'SCOPE']))->assertOk()->assertJsonCount(3,'results');
    }

    public function test_reference_search_paginates_without_skipping_extra_row(): void
    {
        [$user]=$this->fixture('А');
        for ($i=0;$i<21;$i++) $this->referenceDrug(sprintf('PAGE_SCOPE_%02d',$i));
        $first=$this->actingAs($user)->getJson(route('api.drugs.search',['q'=>'PAGE_SCOPE_','page'=>1]))->assertOk()->assertJsonCount(20,'results')->assertJsonPath('pagination.more',true);
        $second=$this->getJson(route('api.drugs.search',['q'=>'PAGE_SCOPE_','page'=>2]))->assertOk()->assertJsonCount(1,'results')->assertJsonPath('pagination.more',false);
        $this->assertNotContains($second->json('results.0.id'),collect($first->json('results'))->pluck('id')->all());
    }

    public function test_document_tasks_and_direct_generators_do_not_read_or_enqueue_legacy_context(): void
    {
        [$user,,,$patient]=$this->fixture('А'); [,,,$other]=$this->fixture('Б');
        Bus::fake();Http::fake();
        $this->actingAs($user)->postJson(route('doctors.patients.ai-document-tasks.store',$patient),['mode'=>'medical_extract'])->assertStatus(503)->assertJsonPath('error','CLINICAL_CONTEXT_UNAVAILABLE');
        $this->postJson(route('doctors.patients.ai-document-tasks.store',$other),['mode'=>'medical_extract'])->assertForbidden();
        foreach (['psychiatrist_conclusion','medical_extract','epicrisis','medical_certificate','continue_treatment'] as $mode) {
            $this->postJson(route('doctors.patients.analyze.anamnesis'),['mode'=>$mode,'patient_id'=>$patient])->assertStatus(503)->assertJsonPath('error','CLINICAL_CONTEXT_UNAVAILABLE');
        }
        Bus::assertNotDispatched(GenerateMedicalDocumentAiTask::class);Http::assertNothingSent();
        $this->assertDatabaseCount('ai_medical_document_tasks',0);
        $this->expectException(\LogicException::class);
        app(PatientMedicalContextService::class)->build(Patient::query()->findOrFail($patient));
    }

    public function test_unscoped_old_results_are_not_exposed_or_confirmed_and_owner_can_cancel(): void
    {
        [$user,,,$patient]=$this->fixture('А'); [$other,,,$foreign]=$this->fixture('Б');
        $complete=$this->task($user,$patient,'completed');$queued=$this->task($user,$patient,'queued');
        $show=route('doctors.patients.ai-document-tasks.show',[$patient,$complete->id]);
        $this->actingAs($user)->getJson($show)->assertStatus(503)->assertDontSee('SECRET_OLD_DOCUMENT');
        $this->postJson(route('doctors.patients.ai-document-tasks.anamneses.confirm',[$patient,$complete->id]),['items'=>[]])->assertStatus(503);
        $this->assertDatabaseCount('anamneses',0);
        $this->actingAs($other)->getJson($show)->assertNotFound();
        $this->actingAs($user)->postJson(route('doctors.patients.ai-document-tasks.cancel',[$patient,$queued->id]))->assertOk()->assertJsonPath('status','cancelled');
        $this->assertSame('completed',$complete->fresh()->status);
        $this->assertSame('SECRET_OLD_DOCUMENT',$complete->fresh()->result_payload['document']['draft']['text']);
    }

    public function test_workers_and_cli_fail_pending_tasks_without_model_or_erasing_completed_results(): void
    {
        [$user,,,$patient]=$this->fixture('А');$queued=$this->task($user,$patient,'queued');$running=$this->task($user,$patient,'running');$completed=$this->task($user,$patient,'completed');$cancelled=$this->task($user,$patient,'cancelled');
        Http::fake();
        (new GenerateMedicalDocumentAiTask($queued->id))->handle();
        $runner=app(MedicalDocumentAiTaskRunner::class);
        $this->assertSame(0,$runner->run($running->id));
        $this->assertSame(0,$runner->run($completed->id));
        $this->assertSame(0,$runner->run($cancelled->id));
        $this->assertSame('failed',$queued->fresh()->status);$this->assertSame('failed',$running->fresh()->status);
        $this->assertSame('completed',$completed->fresh()->status);$this->assertSame('cancelled',$cancelled->fresh()->status);
        $this->assertSame('SECRET_OLD_DOCUMENT',$completed->fresh()->result_payload['document']['draft']['text']);
        Http::assertNothingSent();
    }

    public function test_text_anamnesis_analysis_authorizes_patient_before_calling_service(): void
    {
        [$user,,,$patient]=$this->fixture('А'); [,,,$foreign]=$this->fixture('Б');
        $service=\Mockery::mock(AnamnesisAnalyzeService::class);$service->shouldReceive('process')->once()->with('Тестовый анамнез',$patient)->andReturn(['error'=>'ANAMNESIS_TOO_SHORT','message'=>'Тестовый ответ']);
        $this->instance(AnamnesisAnalyzeService::class,$service);
        $url=route('doctors.patients.analyze.anamnesis');
        $this->actingAs($user)->postJson($url,['text'=>'Тестовый анамнез','patient_id'=>$foreign])->assertNotFound();
        $this->postJson($url,['text'=>'Тестовый анамнез','patient_id'=>$patient])->assertUnprocessable()->assertJsonPath('message','Тестовый ответ');
    }
}
