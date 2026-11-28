<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PrescriptionsJob;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalPrescription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyClinicalActionHoldTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org=DB::table('medical_organizations')->insertGetId(['organization_type'=>'legal_entity','name'=>'Тестовая организация','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес','clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk','medical_organization_id'=>$org]);
        $user=User::factory()->create();$user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id]);
        $patient=DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент','birth_at'=>'1990-01-01','doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'created_at'=>now(),'updated_at'=>now()]);
        return [$user,$doctor,$clinic,$patient,$org];
    }

    private function drug(): int
    {
        return DB::table('drugs')->insertGetId(['name'=>'Тестовый препарат','latin_name'=>'Testum','group'=>'1','ht_output_from'=>1,'ht_output_to'=>2,'forms'=>'[]','strict'=>false,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function payload(int $patient,int $drug): array
    {
        return ['patient_id'=>(string)$patient,'drug_id'=>(string)$drug,'drug_form'=>'Таблетки','dosage'=>1,'quantity'=>1,
            'standard'=>1,'taking_drug'=>1,'taking_count'=>1,'taking_time_meal'=>1,'usage_instructions'=>'Тестовая запись','validity_period'=>'30','birth_at'=>'1990-01-01'];
    }

    private function event(string $type,int $id,string $decision='hold',string $table='registration_clinical_hold_events'): void
    {
        DB::table($table)->insert(['target_type'=>$type,'target_id'=>$id,'actor_user_id'=>User::factory()->create()->id,
            'decision'=>$decision,'encrypted_reference'=>Crypt::encryptString('Тестовый акт'),'subject_fingerprint'=>str_repeat('a',64),'decided_at'=>now()]);
    }

    private function queued(User $actor,int $patient,int $drug): PrescriptionsJob
    {
        Bus::fake([PrescriptionsJob::class]);
        $this->actingAs($actor)->post(route('doctors.prescriptions.store'),$this->payload($patient,$drug))->assertRedirect()->assertSessionHasNoErrors();
        $job=null;
        Bus::assertDispatched(PrescriptionsJob::class,function ($candidate) use (&$job) {$job=$candidate;return true;});
        $this->assertInstanceOf(PrescriptionsJob::class,$job);
        return $job;
    }

    public function test_hold_blocks_store_print_and_repeat_without_changing_saved_prescription(): void
    {
        [$actor,$doctor,$clinic,$patient]=$this->fixture();$drug=$this->drug();
        $job=$this->queued($actor,$patient,$drug);$job->handle();
        $rx=MedicalPrescription::query()->where('patient_id',$patient)->sole();
        $this->event('doctor',(int)$doctor->id);
        config(['registration_registry.clinical_hold_management_enabled'=>false]);
        Bus::fake([PrescriptionsJob::class]);
        $this->postJson(route('doctors.prescriptions.store'),$this->payload($patient,$drug))->assertForbidden();
        $this->postJson(route('doctors.prescriptions.print'),$this->payload($patient,$drug))->assertForbidden();
        $this->getJson(route('doctors.prescriptions.print.from_table',$rx->id))->assertForbidden();
        $this->postJson(route('doctors.prescriptions.repeat',$rx->id))->assertForbidden();
        Bus::assertNotDispatched(PrescriptionsJob::class);
        $this->assertDatabaseCount('medical_prescriptions',1);
        $this->assertDatabaseHas('medical_prescriptions',['id'=>$rx->id,'patient_id'=>$patient,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id]);
    }

    public function test_queued_prescription_cannot_survive_organization_hold_and_release(): void
    {
        [$actor,$doctor,$clinic,$patient,$org]=$this->fixture();$drug=$this->drug();
        $job=$this->queued($actor,$patient,$drug);
        $this->event('organization',$org);$job->handle();
        $this->assertDatabaseCount('medical_prescriptions',0);
        $this->event('organization',$org,'release');$job->handle();
        $this->assertDatabaseCount('medical_prescriptions',0);
        $fresh=$this->queued($actor,$patient,$drug);$fresh->handle();
        $this->assertDatabaseHas('medical_prescriptions',['patient_id'=>$patient,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id]);
    }

    public function test_old_job_and_revoked_membership_cannot_create_prescription(): void
    {
        [$actor,$doctor,$clinic,$patient]=$this->fixture();$drug=$this->drug();
        $job=$this->queued($actor,$patient,$drug);
        (new PrescriptionsJob(['doctor_id'=>$doctor->id,'patient_id'=>$patient]))->handle();
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'suspended','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $job->handle();
        $this->assertDatabaseCount('medical_prescriptions',0);
    }

    public function test_legacy_encounter_hold_preserves_protocol_and_does_not_block_other_doctor(): void
    {
        [$actor,$doctor,$clinic,$patient]=$this->fixture();[$other,$otherDoctor,$otherClinic,$otherPatient]=$this->fixture();
        $visit=static fn($d,$c,$p)=>DB::table('registry_records')->insertGetId(['clinic_id'=>$c->id,'patient_id'=>$p,'doctor_id'=>$d->id,'appointment_format'=>'in_person','for_datetime'=>now()->subHours(2)->format('Y-m-d H:i:sP'),'created_at'=>now(),'updated_at'=>now()]);
        $record=$visit($doctor,$clinic,$patient);$otherRecord=$visit($otherDoctor,$otherClinic,$otherPatient);
        $url=route('doctors.patients.visits.encounter.save',[$patient,$record]);
        $payload=['attendance_status'=>'present','consultation_status'=>'completed','visit_type'=>'initial','complaints'=>'Тестовые жалобы','mental_status'=>'Тестовый статус','conclusion'=>'Тестовое заключение'];
        $this->actingAs($actor)->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->event('doctor',(int)$doctor->id);
        $this->postJson($url,array_replace($payload,['conclusion'=>'Запрещённое изменение']))->assertForbidden();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$record,'conclusion'=>'Тестовое заключение']);
        $this->get(route('doctors.patients.visits.protocol.print',[$patient,$record]))
            ->assertOk()->assertViewIs('doctors.reception.visit_protocol_print')
            ->assertSee('Тестовое заключение')->assertSee('Тестовые жалобы')->assertSee('Тестовый статус')
            ->assertSee('Неподписанная печатная копия')->assertDontSee('Запрещённое изменение');
        $this->actingAs($other)->post(route('doctors.patients.visits.encounter.save',[$otherPatient,$otherRecord]),$payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$otherRecord,'conclusion'=>'Тестовое заключение']);
    }

    public function test_legacy_protocol_print_requires_completed_visit_and_escapes_saved_text(): void
    {
        [$actor,$doctor,$clinic,$patient]=$this->fixture();
        [$other,$otherDoctor,$otherClinic,$otherPatient]=$this->fixture();
        $record=DB::table('registry_records')->insertGetId([
            'clinic_id'=>$clinic->id,'patient_id'=>$patient,'doctor_id'=>$doctor->id,
            'appointment_format'=>'in_person','for_datetime'=>now()->subHours(2)->format('Y-m-d H:i:sP'),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $print=route('doctors.patients.visits.protocol.print',[$patient,$record]);
        $save=route('doctors.patients.visits.encounter.save',[$patient,$record]);
        $this->actingAs($actor)->get($print)->assertNotFound();
        $this->post($save,['attendance_status'=>'absent','consultation_status'=>'not_held'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($print)->assertNotFound();
        $marker='<script>alert("protocol-test")</script>';
        $this->post($save,['attendance_status'=>'present','consultation_status'=>'completed','visit_type'=>'initial','conclusion'=>$marker])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($print)->assertOk()->assertViewIs('doctors.reception.visit_protocol_print')
            ->assertSee($marker)->assertDontSee($marker,false);
        $this->actingAs($other)->get($print)->assertForbidden();
    }

    public function test_benefit_draft_and_issue_denied_during_hold(): void
    {
        [$actor,$doctor,$clinic,$patient]=$this->fixture();
        config(['benefit_prescriptions.enabled'=>true]);
        $this->event('doctor',(int)$doctor->id);
        foreach (['draft','issue'] as $action) {
            $this->actingAs($actor)->postJson(route('doctors.prescriptions.benefit.store',$patient),['benefit'=>['request_key'=>(string)Str::uuid(),'action'=>$action]])->assertForbidden();
        }
        $this->assertDatabaseCount('benefit_prescriptions',0);
        $this->assertDatabaseCount('benefit_prescription_events',0);
    }
}
