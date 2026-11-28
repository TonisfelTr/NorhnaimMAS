<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredVisitDocumentDraftTest extends TestCase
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

    private function completed(int $clinic,int $patient,Doctor $doctor,User $user,array $overrides=[]): int
    {
        $r=$this->visit($clinic,$patient,$doctor);
        $this->actingAs($user)->post(route('registration.clinical.encounters.save',$this->args($clinic,$patient,$r)),
            $this->payload(array_replace(['diagnosis_code'=>'F99','diagnosis_title'=>'SOURCE_DIAGNOSIS','complaints'=>'SOURCE_COMPLAINTS','conclusion'=>'SOURCE_CONCLUSION'], $overrides)))
            ->assertRedirect()->assertSessionHasNoErrors();
        return $r;
    }

    private function url(int $clinic,int $patient,int $record,string $kind='visit_extract'): string
    {
        return route('registration.clinical.document-drafts.index',$this->args($clinic,$patient,$record)+['kind'=>$kind]);
    }

    private function aiUrl(int $clinic,int $patient,int $record): string
    {
        return route('registration.clinical.document-drafts.ai',$this->args($clinic,$patient,$record));
    }

    private function enableDrafts(bool $ai=false): void
    {
        config(['registered_clinical.document_drafts_enabled'=>true,'registered_clinical.document_drafts_ai_enabled'=>$ai,
            'llm.ollama.base_url'=>'http://ollama:11434','llm.ollama.model'=>'test-local']);
        Http::preventStrayRequests();
    }

    private function aiPayload(string $token,array $overrides=[]): array
    {
        return array_replace(['kind'=>'visit_extract','snapshot_token'=>$token,'selected'=>['complaints'],'review_confirmed'=>'1'],$overrides);
    }

    public function test_disabled_default_and_unfinished_encounter_cannot_generate_draft(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor);
        config(['registered_clinical.document_drafts_enabled'=>false]);
        $this->actingAs($user)->getJson($this->url($clinic->id,$p,$r))->assertForbidden();
        $this->enableDrafts();
        $this->getJson($this->url($clinic->id,$p,$r))->assertStatus(409);
        $r=$this->completed($clinic->id,$p,$doctor,$user);
        $this->get($this->url($clinic->id,$p,$r))->assertOk()->assertSee('Черновик, не подписан.');
        $this->get(route('registration.clinical.encounters.edit',$this->args($clinic->id,$p,$r)))->assertOk()->assertSee('Сформировать черновик по приёму');
    }

    public function test_drafts_include_only_exact_visit_and_certificate_omits_clinical_text(): void
    {
        $this->enableDrafts();
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);
        $r=$this->completed($clinic->id,$p,$doctor,$user,['complaints'=>'<script>EXACT_SOURCE</script>','recommendations'=>'SOURCE_RECOMMENDATIONS']);
        $this->completed($clinic->id,$p,$doctor,$user,['complaints'=>'OTHER_VISIT_SECRET']);
        $count=DB::table('medicine_documents')->count();
        $before=DB::table('medical_encounters')->where('registry_record_id',$r)->first();
        $this->get($this->url($clinic->id,$p,$r))->assertOk()->assertSee('<script>EXACT_SOURCE</script>')->assertDontSee('<script>EXACT_SOURCE</script>',false)
            ->assertSee('SOURCE_DIAGNOSIS')->assertSee('SOURCE_RECOMMENDATIONS')->assertDontSee('OTHER_VISIT_SECRET')
            ->assertSee('Не заполнено в протоколе')->assertHeader('Referrer-Policy','no-referrer');
        $this->get($this->url($clinic->id,$p,$r,'visit_conclusion'))->assertOk()->assertSee('SOURCE_CONCLUSION')->assertDontSee('OTHER_VISIT_SECRET');
        $this->get($this->url($clinic->id,$p,$r,'visit_certificate'))->assertOk()->assertSee('Справка о факте приёма')
            ->assertDontSee('SOURCE_DIAGNOSIS')->assertDontSee('EXACT_SOURCE')->assertDontSee('SOURCE_RECOMMENDATIONS');
        $this->assertSame($count,DB::table('medicine_documents')->count());
        $this->assertEquals($before,DB::table('medical_encounters')->where('registry_record_id',$r)->first());
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'doctor_id'=>$doctor->id,'patient_id'=>$p,'clinic_id'=>$clinic->id,'mode'=>'visit-draft-preview']);
        Http::assertNothingSent();
    }

    public function test_same_doctor_in_another_clinic_cannot_open_foreign_context_and_license_is_checked(): void
    {
        $this->enableDrafts();
        [$a,$license]=$this->clinic('Клиника А'); [$b]=$this->clinic('Клиника Б'); [$user,$doctor]=$this->registered($a->id);
        $p=$this->patient($a->id,$doctor);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$b->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $this->attach($p,$b->id,$doctor); $r=$this->completed($a->id,$p,$doctor,$user);
        $this->getJson($this->url($b->id,$p,$r))->assertNotFound();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'suspended']);
        $this->getJson($this->url($a->id,$p,$r))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_private_doctors_are_isolated_even_for_same_patient(): void
    {
        $this->enableDrafts(true);
        [$a,$da]=$this->registered(0); [$b,$db]=$this->registered(0);
        $p=$this->patient(0,$da);$this->attach($p,0,$db);
        $r=$this->completed(0,$p,$da,$a);
        $token=$this->get($this->url(0,$p,$r))->assertOk()->viewData('snapshotToken');
        $this->actingAs($b)->getJson($this->url(0,$p,$r))->assertNotFound();
        $this->actingAs($b)->postJson($this->aiUrl(0,$p,$r),$this->aiPayload($token))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_ai_requires_consent_and_sends_only_selected_source_paragraphs(): void
    {
        $this->enableDrafts(true);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor,'PRIVATE_PATIENT_NAME');
        $r=$this->completed($clinic->id,$p,$doctor,$user,['complaints'=>"FIRST_PARAGRAPH\n\nSECOND_PARAGRAPH",'mental_status'=>'UNSELECTED_STATUS']);
        $token=$this->get($this->url($clinic->id,$p,$r))->assertOk()->viewData('snapshotToken');
        Http::fake(['http://ollama:11434/api/chat'=>Http::response(['message'=>['content'=>'{"ids":["p2"]}']])]);
        $this->postJson($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token,['review_confirmed'=>false]))->assertStatus(422);
        Http::assertNothingSent();
        $this->post($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertOk()->assertViewHas('highlights',function($highlights){
            return $highlights===[['label'=>'Жалобы','text'=>'SECOND_PARAGRAPH']];
        })->assertSee('FIRST_PARAGRAPH');
        Http::assertSent(function($request){
            $data=json_decode($request['messages'][1]['content'],true);
            return $request->url()==='http://ollama:11434/api/chat' && $data===['fragments'=>[
                ['id'=>'p1','text'=>'FIRST_PARAGRAPH'],['id'=>'p2','text'=>'SECOND_PARAGRAPH']]];
        });
        Http::assertSentCount(1);
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'mode'=>'visit-draft-ai-request']);
    }

    public function test_ai_unknown_ids_never_become_clinical_text_and_remote_endpoint_is_not_used(): void
    {
        $this->enableDrafts(true);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        $token=$this->get($this->url($clinic->id,$p,$r))->viewData('snapshotToken');
        Http::fake(['http://ollama:11434/api/chat'=>Http::response(['message'=>['content'=>'{"ids":["INVENTED_CLINICAL_TEXT"]}']])]);
        $this->post($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertOk()->assertViewHas('highlights',fn ($value)=>$value===null)
            ->assertDontSee('INVENTED_CLINICAL_TEXT')->assertSee('SOURCE_CONCLUSION');
        config(['llm.ollama.base_url'=>'https://external.example.test']);
        $this->post($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertOk()->assertViewHas('highlights',fn ($value)=>$value===null);
        Http::assertSentCount(1);
    }

    public function test_ai_rejects_stale_preview_before_network_and_changed_source_after_network(): void
    {
        $this->enableDrafts(true);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        $token=$this->get($this->url($clinic->id,$p,$r))->viewData('snapshotToken');
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['complaints'=>'CHANGED_SOURCE']);
        $this->postJson($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertStatus(409);
        Http::assertNothingSent();
        $token=$this->get($this->url($clinic->id,$p,$r))->viewData('snapshotToken');
        Http::fake(['http://ollama:11434/api/chat'=>function()use($r){
            DB::table('medical_encounters')->where('registry_record_id',$r)->update(['complaints'=>'NEWER_SOURCE']);
            return Http::response(['message'=>['content'=>'{"ids":["p1"]}']]);
        }]);
        $this->postJson($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_ai_checks_membership_again_after_inference(): void
    {
        $this->enableDrafts(true);
        [$clinic]=$this->clinic('Клиника А');[$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);$r=$this->completed($clinic->id,$p,$doctor,$user);
        $token=$this->get($this->url($clinic->id,$p,$r))->viewData('snapshotToken');
        Http::fake(['http://ollama:11434/api/chat'=>function()use($clinic,$doctor){
            DB::table('clinic_doctors')->where('clinic_id',$clinic->id)->where('doctor_id',$doctor->id)->update(['status'=>'suspended','is_primary'=>false]);
            return Http::response(['message'=>['content'=>'{"ids":["p1"]}']]);
        }]);
        $this->postJson($this->aiUrl($clinic->id,$p,$r),$this->aiPayload($token))->assertForbidden();
        Http::assertSentCount(1);
    }
}
