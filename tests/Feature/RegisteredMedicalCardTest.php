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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredMedicalCardTest extends TestCase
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

    public function test_card_has_own_encounter_and_audits_the_exact_workplace(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor);
        $this->actingAs($user)->post(route('registration.clinical.encounters.save',$this->args($clinic->id,$p,$r)),
            $this->payload(['conclusion'=>'Собственный протокол']))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('registration.clinical.patients.show',['clinic'=>$clinic->id,'patient'=>$p]))->assertOk()->assertSee('Открыть медицинскую карту');
        $response = $this->get($this->cardUrl($clinic->id,$p))->assertOk()->assertHeader('Referrer-Policy','no-referrer')->assertSee('Собственный протокол');
        $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private',(string)$response->headers->get('Cache-Control'));
        $this->assertDatabaseHas('hospital_medcard_view_audits',['user_id'=>$user->id,'patient_id'=>$p,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'mode'=>'registered-medcard']);
    }

    public function test_all_card_sections_are_accessible_for_authorized_physician_only(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);
        $this->actingAs($user);
        foreach (array_keys(\App\Services\RegisteredMedicalCard::TABS) as $tab) {
            $this->get($this->cardUrl($clinic->id,$p,$tab))->assertOk()->assertSee('Медицинская карта');
        }
        $this->getJson($this->cardUrl($clinic->id,$p,'unknown'))->assertNotFound();
    }

    public function test_same_doctor_cannot_see_records_from_another_clinic_or_unknown_origin(): void
    {
        [$a]=$this->clinic('Клиника А'); [$b]=$this->clinic('Клиника Б'); [$user,$doctor]=$this->registered($a->id);
        $p=$this->patient($a->id,$doctor);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$b->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $this->attach($p,$b->id,$doctor);
        $r1=$this->anamnesis($p,$doctor,'Содержание А'); $this->origin(Anamnesis::class,$r1,$p,$doctor,$a->id);
        $r2=$this->anamnesis($p,$doctor,'Содержание Б'); $this->origin(Anamnesis::class,$r2,$p,$doctor,$b->id);
        $r3=$this->anamnesis($p,$doctor,'Нет достоверного контекста'); $this->origin(Anamnesis::class,$r3,$p,$doctor,$a->id,'created');
        $this->anamnesis($p,$doctor,'Нет происхождения');
        $this->actingAs($user)->get($this->cardUrl($a->id,$p,'anamneses'))->assertOk()->assertSee('Содержание А')->assertDontSee('Содержание Б')->assertDontSee('Нет достоверного контекста')->assertDontSee('Нет происхождения');
        $this->get($this->cardUrl($b->id,$p,'anamneses'))->assertOk()->assertSee('Содержание Б')->assertDontSee('Содержание А');
    }

    public function test_private_physicians_with_same_patient_have_separate_medical_cards(): void
    {
        [$u1,$d1]=$this->registered(0); [$u2,$d2]=$this->registered(0); $p=$this->patient(0,$d1); $this->attach($p,0,$d2);
        $a=$this->anamnesis($p,$d1,'Частная запись А');$this->origin(Anamnesis::class,$a,$p,$d1,0);
        $b=$this->anamnesis($p,$d2,'Частная запись Б');$this->origin(Anamnesis::class,$b,$p,$d2,0);
        $bad=$this->anamnesis($p,$d1,'Запись с неизвестным контекстом');$this->origin(Anamnesis::class,$bad,$p,$d1,null);
        $this->actingAs($u1)->get($this->cardUrl(0,$p,'anamneses'))->assertOk()->assertSee('Частная запись А')->assertDontSee('Частная запись Б')->assertDontSee('Запись с неизвестным контекстом');
        $this->actingAs($u2)->get($this->cardUrl(0,$p,'anamneses'))->assertOk()->assertSee('Частная запись Б')->assertDontSee('Частная запись А');
    }

    public function test_ready_lab_result_checks_provenance_and_child_patient_and_no_html_execution(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id); [,$other]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $foreign=$this->patient($clinic->id,$other);
        $lab=$this->lab($p,$doctor);$this->origin(LabResearch::class,$lab,$p,$doctor,$clinic->id);
        $param=$this->labParameter('Показатель А');$param2=$this->labParameter('Показатель Б');
        DB::table('lab_research_results')->insert([
            ['lab_research_id'=>$lab,'patient_id'=>$p,'lab_parameter_id'=>$param,'value'=>'<script>test()</script>','created_at'=>now(),'updated_at'=>now()],
            ['lab_research_id'=>$lab,'patient_id'=>$foreign,'lab_parameter_id'=>$param2,'value'=>'Чужой результат','created_at'=>now(),'updated_at'=>now()],
        ]);
        $notReady=$this->lab($p,$doctor,'processing');$this->origin(LabResearch::class,$notReady,$p,$doctor,$clinic->id);
        $noOrigin=$this->lab($p,$doctor);
        $foreignLab=$this->lab($p,$other);$this->origin(LabResearch::class,$foreignLab,$p,$other,$clinic->id);
        $url=fn(int $r)=>route('registration.clinical.lab-result',['clinic'=>$clinic->id,'patient'=>$p,'research'=>$r]);
        $this->actingAs($user)->get($this->cardUrl($clinic->id,$p,'laboratory'))->assertOk()->assertSee('Результаты исследования');
        $this->get($url($lab))->assertOk()->assertSee('Показатель А')->assertSee('<script>test()</script>')->assertDontSee('<script>test()</script>',false)->assertDontSee('Чужой результат');
        foreach ([$notReady,$noOrigin,$foreignLab] as $r) $this->getJson($url($r))->assertNotFound();
    }

    public function test_denial_is_rechecked_and_failed_access_is_not_logged_as_success(): void
    {
        [$clinic,$license]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $url=$this->cardUrl($clinic->id,$p);
        $other=User::factory()->create();$other->assignRole(Role::findOrCreate('registrar','web'));
        $this->actingAs($other)->getJson($url)->assertForbidden();
        $this->actingAs($user)->get($url)->assertOk();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'suspended']);
        $this->getJson($url)->assertForbidden();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'active']);
        DB::table('patient_clinics')->where('patient_id',$p)->update(['is_active'=>false]);
        $this->getJson($url)->assertNotFound();
        $this->assertSame(1,DB::table('hospital_medcard_view_audits')->where('patient_id',$p)->where('mode','registered-medcard')->count());
    }
}
