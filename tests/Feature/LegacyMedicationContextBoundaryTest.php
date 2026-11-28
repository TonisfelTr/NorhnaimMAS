<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\GenerateMedicationAssignmentMedGemmaJob;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\PatientCondition;
use App\Models\PatientMedicationAssignment;
use App\Models\User;
use App\Services\MedicationAssignmentClinicalContextService;
use App\Services\MedicationAssignmentMedGemmaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyMedicationContextBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): array
    {
        $clinic = Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor = Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id]);
        $patient = DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        return [$user,$doctor,$clinic,$patient];
    }

    private function drug(): int
    {
        return DB::table('drugs')->insertGetId(['name'=>'Тестовый препарат','latin_name'=>'Testum',
            'group'=>'1','ht_output_from'=>1,'ht_output_to'=>2,'forms'=>'[]','strict'=>false,
            'created_at'=>now(),'updated_at'=>now()]);
    }

    private function startUrl(int $patient): string
    { return route('doctors.patients.medication-assignments.medgemma.start',$patient); }

    private function statusUrl(int $patient, string $task): string
    { return route('doctors.patients.medication-assignments.medgemma.status',[$patient,$task]); }

    private function startPayload(int $patient,int $drug): array
    {
        return ['patient_id'=>$patient,'drug_id'=>$drug,'drug_name'=>'CLIENT_NAME_NOT_TRUSTED',
            'dosage'=>'Тестовая доза','dosage_unit'=>'ед.','regimen'=>'Тестовая схема',
            'diagnosis_code'=>'CLIENT_DIAGNOSIS_NOT_TRUSTED','birth_at'=>'1990-01-01'];
    }

    private function queued(User $user,int $patient,int $drug): array
    {
        config(['medgemma.status_store'=>'array']);
        Bus::fake([GenerateMedicationAssignmentMedGemmaJob::class]);
        $response = $this->actingAs($user)->postJson($this->startUrl($patient), $this->startPayload($patient,$drug))->assertAccepted();
        $task = $response->json('task_id');
        $job = null;
        Bus::assertDispatched(GenerateMedicationAssignmentMedGemmaJob::class, function ($candidate) use ($task,&$job) {
            if ($candidate->taskId !== $task) return false;
            $job = $candidate;
            return true;
        });
        $this->assertInstanceOf(GenerateMedicationAssignmentMedGemmaJob::class,$job);
        return [$task,$job];
    }

    public function test_individual_prescription_ai_is_paused_before_http_calls(): void
    {
        [$user,,,$patient] = $this->fixture('А');
        Http::fake();
        $this->actingAs($user)->postJson(route('api.autofill.prescription'),['patient_id'=>$patient])
            ->assertStatus(503);
        Http::assertNothingSent();
        $this->expectException(\LogicException::class);
        app(MedicationAssignmentClinicalContextService::class)->build($patient);
    }

    public function test_medgemma_rejects_foreign_patient_before_queueing(): void
    {
        [$user] = $this->fixture('А'); [, , , $foreign] = $this->fixture('Б');
        config(['medgemma.status_store'=>'array']); Bus::fake();
        $this->actingAs($user)->postJson($this->startUrl($foreign), $this->startPayload($foreign,$this->drug()))->assertNotFound();
        Bus::assertNotDispatched(GenerateMedicationAssignmentMedGemmaJob::class);
    }

    public function test_reference_draft_uses_catalog_and_no_patient_history_or_model(): void
    {
        [$user,$doctor,$clinic,$patient] = $this->fixture('А');
        $drug = $this->drug();
        [$task,$job] = $this->queued($user,$patient,$drug);
        $this->assertSame((int)$doctor->id,$job->doctorId);
        $this->assertSame((int)$clinic->id,$job->clinicId);
        foreach (['diagnosis_code','birth_at','drug_name','patient_id'] as $key) {
            $this->assertArrayNotHasKey($key,$job->context);
        }
        Http::fake();
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = strtolower($query->sql); });
        $job->handle(app(MedicationAssignmentMedGemmaService::class),app(MedicationAssignmentClinicalContextService::class));
        $result = $this->getJson($this->statusUrl($patient,$task))->assertOk()
            ->assertJsonPath('status','completed')->assertJsonPath('result.reference_only',true)
            ->assertJsonPath('result.draft',true)->assertJsonPath('result.fields.indication','')
            ->assertJsonPath('result.fields.overdose_actions','')->assertJsonCount(7,'result.manual_review_fields');
        $this->assertStringContainsString('Тестовый препарат',$result->json('result.fields.doctor_instruction'));
        $this->assertStringNotContainsString('CLIENT_NAME_NOT_TRUSTED',json_encode($result->json()));
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(anamneses|epicrises|patient_diagnosis_history|patient_conditions|patient_medication_assignments|lab_researches|lab_research_results)\b/',$sql);
        }
        Http::assertNothingSent();
    }

    public function test_revocation_and_unversioned_jobs_block_cached_and_queued_results(): void
    {
        [$user,$doctor,$clinic,$patient] = $this->fixture('А');
        $drug = $this->drug();
        [$task,$job] = $this->queued($user,$patient,$drug);
        $legacyTask = (string) Str::uuid();
        $key = GenerateMedicationAssignmentMedGemmaJob::cacheKey($legacyTask);
        Cache::store('array')->put($key,['user_id'=>$user->id,'patient_id'=>$patient,'result'=>['fields'=>['indication'=>'OLD_SECRET']]],60);
        $this->getJson($this->statusUrl($patient,$legacyTask))->assertNotFound();
        $old = new GenerateMedicationAssignmentMedGemmaJob($legacyTask,$patient,(int)$user->id,['drug_id'=>$drug]);
        $old->handle(app(MedicationAssignmentMedGemmaService::class),app(MedicationAssignmentClinicalContextService::class));
        $this->assertNull(Cache::store('array')->get($key));
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'suspended',
            'is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $this->getJson($this->statusUrl($patient,$task))->assertForbidden();
        Http::fake();
        $job->handle(app(MedicationAssignmentMedGemmaService::class),app(MedicationAssignmentClinicalContextService::class));
        $status=Cache::store('array')->get(GenerateMedicationAssignmentMedGemmaJob::cacheKey($task));
        $this->assertSame('failed',$status['status']);
        $this->assertArrayNotHasKey('result',$status);
        Http::assertNothingSent();
    }

    public function test_contraindication_matches_require_own_historical_origin(): void
    {
        [$user,$doctor,$clinic,$patient] = $this->fixture('А'); [, $foreignDoctor,$foreignClinic] = $this->fixture('Б');
        $drug = $this->drug();
        foreach ([['Совпадение', $clinic->id, $doctor->id], ['Чужой контекст',$foreignClinic->id,$foreignDoctor->id], ['Без происхождения',null,null]] as $i => [$name,$clinicId,$doctorId]) {
            $condition = DB::table('clinical_conditions')->insertGetId(['name'=>$name,'slug'=>'test-condition-'.$i,'created_at'=>now(),'updated_at'=>now()]);
            $contra = DB::table('contraindications_types')->insertGetId(['code'=>900+$i,'name'=>$name,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('medicine_contraindications')->insert(['drug_id'=>$drug,'contraindication_id'=>$contra,'type'=>'1','created_at'=>now(),'updated_at'=>now()]);
            $record = DB::table('patient_conditions')->insertGetId(['patient_id'=>$patient,'condition_id'=>$condition,
                'created_by'=>$user->id,'status'=>'active','source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
            if ($clinicId !== null) DB::table('clinical_record_origins')->insert(['record_type'=>PatientCondition::class,'record_id'=>$record,
                'patient_id'=>$patient,'doctor_id'=>$doctorId,'clinic_id'=>$clinicId,'user_id'=>$user->id,
                'source'=>'created','captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $result=$this->actingAs($user)->getJson(route('doctors.patients.medication-assignments.reference',[$patient,$drug]))
            ->assertOk()->assertJsonPath('clinical_context_complete',false);
        $labels=collect($result->json('patient_warnings'))->pluck('label')->all();
        $this->assertContains('Клинические данные неполны',$labels);
        $this->assertContains('Совпадение',$labels);
        $this->assertNotContains('Чужой контекст',$labels);
        $this->assertNotContains('Без происхождения',$labels);
    }

    public function test_manual_assignment_uses_author_and_captures_origin(): void
    {
        [$user,$doctor,$clinic,$patient] = $this->fixture('А'); [, $foreignDoctor,,$foreign] = $this->fixture('Б');
        $payload=['drug_id'=>$this->drug(),'starts_on'=>today()->toDateString(),'dosage'=>'Тестовая доза',
            'schedule'=>'Тестовая схема','doctor_instructions'=>'Тестовая инструкция','indication_text'=>'Тестовое показание',
            'contraindications_text'=>'Врач проверил ограничения','overdose_actions'=>'Тестовые действия'];
        $url=route('doctors.patients.medication-assignments.store',$patient);
        $this->actingAs($user)->postJson(route('doctors.patients.medication-assignments.store',$foreign),$payload)->assertNotFound();
        $this->postJson($url,$payload+['doctor_id'=>$foreignDoctor->id])->assertForbidden();
        $this->assertDatabaseCount('patient_medication_assignments',0);
        $this->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors();
        $record=PatientMedicationAssignment::query()->where('patient_id',$patient)->sole();
        $this->assertDatabaseHas('patient_medication_assignments',['id'=>$record->id,'doctor_id'=>$doctor->id,
            'clinic_id'=>$clinic->id,'created_by_user_id'=>$user->id]);
        $this->assertDatabaseHas('clinical_record_origins',['record_type'=>PatientMedicationAssignment::class,'record_id'=>$record->id,
            'patient_id'=>$patient,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'user_id'=>$user->id,'source'=>'created']);
        $this->assertFalse($record->reference_snapshot['clinical_context_complete']);
    }
}
