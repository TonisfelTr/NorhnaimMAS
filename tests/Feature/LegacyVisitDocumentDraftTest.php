<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalEncounter;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyVisitDocumentDraftTest extends TestCase
{
    use RefreshDatabase;

    private function setupClinic(): Clinic
    {
        return Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk']);
    }

    private function setupPhysician(Clinic $clinic): array
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor = Doctor::factory()->create(['clinic_id'=>$clinic->id,'user_id'=>$user->id,'registration_status'=>null]);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'active',
            'is_primary'=>true,'source'=>'legacy','created_at'=>now(),'updated_at'=>now()]);
        $patient = DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент','birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        return [$user, $doctor, $patient];
    }

    private function setupVisit(Clinic $clinic, Doctor $doctor, User $user, int $patient, array $override=[]): int
    {
        $start = now('UTC')->subHours(2);
        $record = DB::table('registry_records')->insertGetId(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'patient_id'=>$patient,
            'appointment_format'=>'in_person','for_datetime'=>$start->format('Y-m-d H:i:sP'),
            'appointment_starts_at_utc'=>$start->format('Y-m-d H:i:sP'),'appointment_timezone'=>'Asia/Tomsk','created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_encounters')->insert(array_replace(['registry_record_id'=>$record,'attendance_status'=>'present',
            'consultation_status'=>'completed','visit_type'=>'initial','complaints'=>'<script>OWN_VISIT_TEXT</script>',
            'diagnosis_code'=>'F99','conclusion'=>'OWN_CONCLUSION','created_by_user_id'=>$user->id,'updated_by_user_id'=>$user->id,
            'completed_at'=>now()->subHour(),'created_at'=>now(),'updated_at'=>now()],$override));
        return $record;
    }

    private function draftUrl(int $patient,int $record,string $kind='visit_extract'): string
    {
        return route('registration.legacy-document-drafts.index',compact('patient','record','kind'));
    }

    public function test_enabled_legacy_preview_uses_only_exact_visit_and_no_network_or_medical_writes(): void
    {
        config(['registered_clinical.legacy_document_drafts_enabled'=>true,'registered_clinical.document_drafts_ai_enabled'=>true]);
        Http::preventStrayRequests();
        $clinic=$this->setupClinic(); [$user,$doctor,$p]=$this->setupPhysician($clinic);
        $r=$this->setupVisit($clinic,$doctor,$user,$p);
        $this->setupVisit($clinic,$doctor,$user,$p,['complaints'=>'OTHER_VISIT_SECRET']);
        $before=DB::table('medical_encounters')->where('registry_record_id',$r)->first();
        $count=DB::table('medicine_documents')->count();
        $this->actingAs($user)->get($this->draftUrl($p,$r))->assertOk()->assertSee('Черновик, не подписан.')
            ->assertSee('OWN_CONCLUSION')->assertSee('<script>OWN_VISIT_TEXT</script>')->assertDontSee('<script>OWN_VISIT_TEXT</script>',false)
            ->assertDontSee('OTHER_VISIT_SECRET')->assertDontSee('Предложить фрагменты для проверки')->assertHeader('Referrer-Policy','no-referrer');
        $this->get($this->draftUrl($p,$r,'visit_certificate'))->assertOk()->assertDontSee('OWN_CONCLUSION')->assertDontSee('OWN_VISIT_TEXT');
        $this->get($this->draftUrl($p,$r,'visit_conclusion'))->assertOk()->assertSee('OWN_CONCLUSION');
        $this->assertEquals($before,DB::table('medical_encounters')->where('registry_record_id',$r)->first());
        $this->assertDatabaseCount('medicine_documents',$count);
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,
            'patient_id'=>$p,'mode'=>'legacy-visit-draft']);
        Http::assertNothingSent();
    }

    public function test_default_disabled_and_foreign_patient_or_visit_not_accessible(): void
    {
        $a=$this->setupClinic(); [$u,$d,$p]=$this->setupPhysician($a); [$v,$other,$q]=$this->setupPhysician($a);
        $r=$this->setupVisit($a,$d,$u,$p); $foreign=$this->setupVisit($a,$other,$v,$q);
        config(['registered_clinical.legacy_document_drafts_enabled'=>false]);
        $this->actingAs($u)->getJson($this->draftUrl($p,$r))->assertForbidden();
        config(['registered_clinical.legacy_document_drafts_enabled'=>true]);
        $this->getJson($this->draftUrl($q,$foreign))->assertNotFound();
        $this->getJson($this->draftUrl($p,$foreign))->assertNotFound();
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['updated_by_user_id'=>$v->id]);
        $this->getJson($this->draftUrl($p,$r))->assertNotFound();
        $this->assertDatabaseMissing('hospital_medcard_view_audits',['mode'=>'legacy-visit-draft']);
    }

    public function test_clinic_or_patient_membership_revocation_is_enforced(): void
    {
        config(['registered_clinical.legacy_document_drafts_enabled'=>true]);
        $c=$this->setupClinic(); [$u,$d,$p]=$this->setupPhysician($c); $r=$this->setupVisit($c,$d,$u,$p);
        $this->actingAs($u)->get($this->draftUrl($p,$r))->assertOk();
        DB::table('patient_clinics')->insert(['clinic_id'=>$c->id,'patient_id'=>$p,'doctor_id'=>$d->id,'is_active'=>false,
            'is_primary'=>false,'attached_at'=>now()->subDay(),'detached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->getJson($this->draftUrl($p,$r))->assertNotFound();
        DB::table('patient_clinics')->where('patient_id',$p)->update(['is_active'=>true,'detached_at'=>null]);
        DB::table('clinic_doctors')->where('doctor_id',$d->id)->update(['status'=>'suspended','is_primary'=>false]);
        $this->getJson($this->draftUrl($p,$r))->assertForbidden();
    }

    public function test_registered_accounts_cannot_use_legacy_preview_even_with_legacy_pointers(): void
    {
        config(['registered_clinical.legacy_document_drafts_enabled'=>true]);
        $c=$this->setupClinic(); [$u,$d,$p]=$this->setupPhysician($c); $r=$this->setupVisit($c,$d,$u,$p);
        RegistrationRequest::query()->create(['user_id'=>$u->id,'clinic_id'=>$c->id,'request_type'=>'doctor',
            'status'=>'approved','payload'=>['activation'=>['doctor_id'=>$d->id]],'submitted_at'=>now()]);
        $this->actingAs($u)->getJson($this->draftUrl($p,$r))->assertForbidden();
    }

    public function test_unfinished_cancelled_and_foreign_context_visit_are_not_exposed(): void
    {
        config(['registered_clinical.legacy_document_drafts_enabled'=>true]);
        $a=$this->setupClinic(); $b=$this->setupClinic(); [$u,$d,$p]=$this->setupPhysician($a);
        $r=$this->setupVisit($a,$d,$u,$p,['consultation_status'=>'not_held','attendance_status'=>'absent','completed_at'=>null]);
        $this->actingAs($u)->getJson($this->draftUrl($p,$r))->assertNotFound();
        $r=$this->setupVisit($a,$d,$u,$p); DB::table('registry_records')->where('id',$r)->update(['deleted_at'=>now()]);
        $this->getJson($this->draftUrl($p,$r))->assertNotFound();
        $r=$this->setupVisit($b,$d,$u,$p);
        $this->getJson($this->draftUrl($p,$r))->assertNotFound();
        $r=$this->setupVisit($a,$d,$u,$p);
        $encounter=DB::table('medical_encounters')->where('registry_record_id',$r)->value('id');
        DB::table('clinical_record_origins')->insert(['record_type'=>MedicalEncounter::class,'record_id'=>$encounter,
            'patient_id'=>$p,'doctor_id'=>$d->id,'user_id'=>$u->id,'clinic_id'=>$b->id,'registry_record_id'=>$r,
            'source'=>'created','captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->getJson($this->draftUrl($p,$r))->assertNotFound();
        $this->assertDatabaseMissing('hospital_medcard_view_audits',['mode'=>'legacy-visit-draft']);
    }

    public function test_private_practice_does_not_grant_access_to_another_private_physician(): void
    {
        config(['registered_clinical.legacy_document_drafts_enabled'=>true]);
        DB::table('clinics')->updateOrInsert(['id'=>0],['name'=>'Частная практика','address'=>'Системный контекст',
            'clinic_type'=>'outpatient','registration_status'=>'active','medical_organization_id'=>null,
            'system_code'=>'private_practice','created_at'=>now(),'updated_at'=>now()]);
        $clinic=Clinic::query()->findOrFail(0);
        [$u,$d,$p]=$this->setupPhysician($clinic); [$v,$other,$q]=$this->setupPhysician($clinic);
        $r=$this->setupVisit($clinic,$d,$u,$p);
        $this->actingAs($u)->get($this->draftUrl($p,$r))->assertOk();
        $this->actingAs($v)->getJson($this->draftUrl($p,$r))->assertNotFound();
        DB::table('private_practice_patients')->insert(['patient_id'=>$p,'doctor_id'=>$d->id,'is_active'=>false,
            'source'=>'legacy','attached_at'=>now()->subDay(),'detached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($u)->getJson($this->draftUrl($p,$r))->assertNotFound();
    }
}
