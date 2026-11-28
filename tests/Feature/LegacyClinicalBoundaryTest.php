<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalPrescription;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\ClinicAccessService;
use App\Services\PrescriptionAiSelectionService;
use App\Support\HospitalPatientAccess;
use App\Support\LegacyPrescriptionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyClinicalBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk']);
    }

    private function doctor(Clinic $clinic): array
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id]);
        return [$user,$doctor];
    }

    private function patient(Doctor $doctor, string $surname='Тестовый'): Patient
    {
        $id=DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$doctor->clinic_id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        return Patient::query()->findOrFail($id);
    }

    private function prescription(Doctor $doctor, Patient $patient): MedicalPrescription
    {
        return MedicalPrescription::query()->create(['doctor_id'=>$doctor->id,'clinic_id'=>$doctor->clinic_id,
            'patient_id'=>$patient->id,'doctor_name'=>'Тестовый врач','patient_name'=>'Тестовый пациент',
            'generic_name'=>'Fixture','drug_form'=>'Таблетки','dosage'=>'1','quantity'=>1,'standards'=>1,
            'usage_instructions'=>'Тестовая запись','prescription_form'=>'№ 107-1/у',
            'issued_at'=>today()->toDateString(),'validity_period'=>'30','birth_at'=>'1990-01-01','is_strict'=>false]);
    }

    public function test_clinic_admin_membership_is_not_medical_authority(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б');
        [, $d]=$this->doctor($a); [, $foreign]=$this->doctor($b);
        $p=$this->patient($d); $other=$this->patient($foreign);
        $admin=User::factory()->create();
        $admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$a->id,'user_id'=>$admin->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        RegistrationRequest::query()->create(['user_id'=>$admin->id,'clinic_id'=>$a->id,
            'request_type'=>'clinic','status'=>'approved','submitted_at'=>now()]);
        $this->assertTrue(app(ClinicAccessService::class)->canManageClinic($admin,$a));
        $access=app(HospitalPatientAccess::class);
        foreach ([$p,$other] as $patient) {
            $this->assertFalse($access->canRead($admin,$patient));
            $this->assertFalse($access->canEdit($admin,$patient));
            $this->actingAs($admin)->get(route('doctors.patients.medical_card',$patient->id))->assertForbidden();
            $this->post(route('doctors.patients.medical_card.update',$patient->id),['surname'=>'Заменено'])->assertForbidden();
        }
        $this->assertDatabaseHas('patients',['id'=>$p->id,'surname'=>'Тестовый']);
    }

    public function test_old_doctor_preserves_own_patient_access_and_cannot_edit_other_doctor_patient(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б');
        [$u,$d]=$this->doctor($a); [, $same]=$this->doctor($a); [, $foreign]=$this->doctor($b);
        $p=$this->patient($d); $other=$this->patient($same); $outside=$this->patient($foreign);
        $access=app(HospitalPatientAccess::class);
        $this->assertTrue($access->canRead($u,$p));
        $this->assertTrue($access->canEdit($u,$p));
        $this->assertFalse($access->canEdit($u,$other));
        $this->assertFalse($access->canRead($u,$outside));
        $this->actingAs($u)->post(route('doctors.patients.medical_card.update',$other->id),['surname'=>'Заменено'])->assertForbidden();
        $this->assertDatabaseHas('patients',['id'=>$other->id,'surname'=>'Тестовый']);
    }

    public function test_direct_prescription_print_and_repeat_reject_foreign_ids(): void
    {
        $a=$this->clinic('А'); [$u,$d]=$this->doctor($a); [, $other]=$this->doctor($a);
        $p=$this->patient($d); $foreign=$this->patient($other);
        $rx=$this->prescription($other,$foreign);
        $this->actingAs($u)->get(route('doctors.prescriptions.print.from_table',$rx->id))->assertNotFound();
        $this->post(route('doctors.prescriptions.repeat',$rx->id))->assertNotFound();
        $this->post(route('doctors.prescriptions.print'),['patient_id'=>$foreign->id])->assertNotFound();
        $this->assertDatabaseCount('medical_prescriptions',1);
        $own=$this->prescription($d,$p);
        app(LegacyPrescriptionAccess::class)->prescription($d,$own);
        $this->assertSame($p->id, app(LegacyPrescriptionAccess::class)->patient($d,$p->id)->id);
        $own->update(['number'=>'TEST-NUMBER']);
        $this->post(route('doctors.prescriptions.repeat',$own->id))->assertStatus(422);
        $this->assertDatabaseCount('medical_prescriptions',2);
    }

    public function test_guest_and_non_physician_cannot_query_patient_api(): void
    {
        $a=$this->clinic('А'); [, $d]=$this->doctor($a); $p=$this->patient($d);
        $url=route('api.patients.for.search',['param'=>$p->id]);
        $this->getJson($url)->assertUnauthorized();
        $this->getJson(route('api.patients.search',['q'=>'Тестовый']))->assertUnauthorized();
        $this->getJson(route('api.autofill.prescription',['patient_id'=>$p->id]))->assertUnauthorized();
        $u=User::factory()->create();$u->assignRole(Role::findOrCreate('clinic_admin','web'));
        $this->actingAs($u)->getJson($url)->assertForbidden();
    }

    public function test_patient_lookup_is_scoped_to_legacy_assigned_doctor(): void
    {
        $a=$this->clinic('А'); [$u,$d]=$this->doctor($a); [, $other]=$this->doctor($a);
        $p=$this->patient($d,'ТестовыйСвой'); $foreign=$this->patient($other,'ТестовыйЧужой');
        $this->actingAs($u)->getJson(route('api.patients.search',['q'=>'Тестовый']))
            ->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$p->id);
        $this->getJson(route('api.patients.for.search',['param'=>$foreign->id]))->assertNotFound();
        $this->getJson(route('api.patients.for.search',['param'=>$p->id]))->assertOk()->assertJsonPath('id',$p->id);
    }

    public function test_legacy_ai_checks_patient_before_service_and_does_not_reuse_session_result(): void
    {
        $a=$this->clinic('А'); [$u,$d]=$this->doctor($a); [, $other]=$this->doctor($a);
        $p=$this->patient($d); $p2=$this->patient($d); $foreign=$this->patient($other);
        $service=\Mockery::mock(PrescriptionAiSelectionService::class);
        $service->shouldReceive('process')->once()->with(['patient_id'=>$p->id])->andReturn(['items'=>[['id'=>1]]]);
        $service->shouldReceive('process')->once()->with(['patient_id'=>$p2->id])->andReturn(['items'=>[['id'=>2]]]);
        $this->instance(PrescriptionAiSelectionService::class,$service);
        $this->actingAs($u)->postJson(route('api.autofill.prescription'),['patient_id'=>$p->id])->assertOk()->assertJsonPath('items.0.id',1);
        $this->postJson(route('api.autofill.prescription'),['patient_id'=>$p2->id])->assertOk()->assertJsonPath('items.0.id',2);
        $this->postJson(route('api.autofill.prescription'),['patient_id'=>$foreign->id])->assertNotFound();
    }
}
