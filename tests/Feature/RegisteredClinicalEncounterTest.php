<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredClinicalEncounterTest extends TestCase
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

    public function test_clinic_doctor_saves_own_encounter_using_existing_writer_and_audit(): void
    {
        [$clinic]=$this->clinic('Клиника А');
        [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor); $args=$this->args($clinic->id,$p,$r);
        $this->actingAs($user)->get(route('registration.clinical.patients.show',['clinic'=>$clinic->id,'patient'=>$p]))->assertOk()->assertSee('Открыть протокол');
        $this->get(route('registration.clinical.encounters.edit',$args))->assertOk()->assertSee('Протокол очного приёма');
        $this->post(route('registration.clinical.encounters.save',$args),$this->payload(['doctor_id'=>999,'clinic_id'=>999]))
            ->assertRedirect(route('registration.clinical.encounters.edit',$args))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$r,'created_by_user_id'=>$user->id,'updated_by_user_id'=>$user->id,'conclusion'=>'Тестовое заключение']);
        $encounter=DB::table('medical_encounters')->where('registry_record_id',$r)->first();
        $this->assertDatabaseHas('medical_encounter_audits',['medical_encounter_id'=>$encounter->id,'user_id'=>$user->id]);
        $this->get(route('registration.clinical.encounters.edit',$args))->assertOk()->assertSee('Тестовое заключение');
        $this->post(route('registration.clinical.encounters.save',$args),$this->payload(['conclusion'=>'Уточнённое заключение']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1,DB::table('medical_encounters')->where('registry_record_id',$r)->count());
        $this->assertSame(2,DB::table('medical_encounter_audits')->where('medical_encounter_id',$encounter->id)->count());
    }

    public function test_other_doctor_patient_and_other_clinic_are_denied(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$foreign]=$this->clinic('Клиника Б');
        [$user,$doctor]=$this->registered($clinic->id); [,$other]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $foreignPatient=$this->patient($clinic->id,$other);
        $r=$this->visit($clinic->id,$p,$other); $args=$this->args($clinic->id,$p,$r);
        $this->actingAs($user)->getJson(route('registration.clinical.encounters.edit',$args))->assertNotFound();
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertNotFound();
        $this->getJson(route('registration.clinical.patients.show',['clinic'=>$clinic->id,'patient'=>$foreignPatient]))->assertNotFound();
        $this->getJson(route('registration.clinical.patients.show',['clinic'=>$foreign->id,'patient'=>$p]))->assertForbidden();
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$r]);
    }

    public function test_future_deleted_and_remote_visits_and_invalid_clinical_outcome_are_denied(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id); $p=$this->patient($clinic->id,$doctor);
        $future=$this->visit($clinic->id,$p,$doctor,['appointment_starts_at_utc'=>now('UTC')->addDay()->format('Y-m-d H:i:sP')]);
        $deleted=$this->visit($clinic->id,$p,$doctor,['deleted_at'=>now()]);
        $remote=$this->visit($clinic->id,$p,$doctor,['appointment_format'=>'telemedicine']);
        $valid=$this->visit($clinic->id,$p,$doctor);
        $this->actingAs($user)->postJson(route('registration.clinical.encounters.save',$this->args($clinic->id,$p,$future)),$this->payload())->assertStatus(409);
        foreach ([$deleted,$remote] as $id) $this->postJson(route('registration.clinical.encounters.save',$this->args($clinic->id,$p,$id)),$this->payload())->assertNotFound();
        $this->postJson(route('registration.clinical.encounters.save',$this->args($clinic->id,$p,$valid)),$this->payload(['attendance_status'=>'absent']))->assertUnprocessable();
        $this->post(route('registration.clinical.encounters.save',$this->args($clinic->id,$p,$valid)),$this->payload(['conclusion'=>'']))
            ->assertRedirect()->assertSessionHasErrors('conclusion',null,'encounter');
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$valid]);
    }

    public function test_license_membership_and_patient_link_are_checked_again(): void
    {
        [$clinic,$license]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor); $args=$this->args($clinic->id,$p,$r);
        $this->actingAs($user)->get(route('registration.clinical.encounters.edit',$args))->assertOk();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'suspended']);
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertForbidden();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'active']);
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->update(['status'=>'suspended','is_primary'=>false]);
        $this->getJson(route('registration.clinical.encounters.edit',$args))->assertForbidden();
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->update(['status'=>'active']);
        DB::table('patient_clinics')->where('patient_id',$p)->update(['is_active'=>false]);
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertNotFound();
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$r]);
    }

    public function test_private_practitioners_sharing_patient_cannot_read_or_edit_each_others_encounters(): void
    {
        [$u1,$d1,$a1]=$this->registered(0); [$u2,$d2]=$this->registered(0);
        $p=$this->patient(0,$d1); $this->attach($p,0,$d2);
        $r1=$this->visit(0,$p,$d1); $r2=$this->visit(0,$p,$d2);
        $args1=$this->args(0,$p,$r1); $args2=$this->args(0,$p,$r2);
        $this->actingAs($u1)->post(route('registration.clinical.encounters.save',$args1),$this->payload(['conclusion'=>'Заключение первого врача']))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($u2)->getJson(route('registration.clinical.encounters.edit',$args1))->assertNotFound();
        $this->postJson(route('registration.clinical.encounters.save',$args1),$this->payload())->assertNotFound();
        $this->post(route('registration.clinical.encounters.save',$args2),$this->payload(['conclusion'=>'Заключение второго врача']))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('registration.clinical.encounters.edit',$args2))->assertOk()->assertSee('Заключение второго врача')->assertDontSee('Заключение первого врача');
        DB::table('medical_organization_licenses')->where('id',$a1['license_id'])->update(['status'=>'suspended']);
        $this->actingAs($u1)->getJson(route('registration.clinical.encounters.edit',$args1))->assertForbidden();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$r1,'conclusion'=>'Заключение первого врача']);
    }

    public function test_existing_foreign_authored_protocol_and_legacy_endpoints_remain_closed(): void
    {
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $other=User::factory()->create(); $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor);
        DB::table('medical_encounters')->insert(['registry_record_id'=>$r,'created_by_user_id'=>$other->id,'updated_by_user_id'=>$other->id,'conclusion'=>'Чужая запись','created_at'=>now(),'updated_at'=>now()]);
        $args=$this->args($clinic->id,$p,$r);
        $this->actingAs($user)->getJson(route('registration.clinical.encounters.edit',$args))->assertNotFound();
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertNotFound();
        $this->getJson(route('doctors.patients.medical_card',['patient'=>$p]))->assertForbidden();
        $other->assignRole(Role::findOrCreate('registrar','web'));
        $this->actingAs($other)->getJson(route('registration.clinical.encounters.edit',$args))->assertForbidden();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$r,'conclusion'=>'Чужая запись']);
    }

    public function test_clinical_hold_blocks_protocol_writes_but_preserves_existing_protocol_and_other_practice(): void
    {
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.booking_hold_management_enabled'=>true,'registration_registry.clinical_hold_management_enabled'=>true]);
        $admin=User::factory()->create(); $admin->assignRole(Role::findOrCreate('admins','web'));
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor); $r=$this->visit($clinic->id,$p,$doctor); $args=$this->args($clinic->id,$p,$r);
        [$private,$other,$activation]=$this->registered(0); $p2=$this->patient(0,$other); $r2=$this->visit(0,$p2,$other); $args2=$this->args(0,$p2,$r2);
        $booking=app(\App\Services\RegistrationBookingHolds::class); $clinical=app(\App\Services\RegistrationClinicalHolds::class);
        $org=(int)$clinic->medical_organization_id;
        $decide=static function ($service,string $type,int $id) use ($admin): void {
            $service->decide($admin,$type,$id,['version'=>$service->inspect($admin,$type,$id)['version'],
                'decision'=>'hold','reference'=>'Тестовый акт','checked'=>'1']);
        };
        $decide($booking,'doctor',(int)$doctor->id);
        // Booking-only hold does not stop an already authorized encounter.
        $this->actingAs($user)->post(route('registration.clinical.encounters.save',$args),$this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $decide($clinical,'organization',$org);
        config(['registration_registry.clinical_hold_management_enabled'=>false]);
        $saved=DB::table('medical_encounters')->where('registry_record_id',$r)->first();
        $auditCount=DB::table('medical_encounter_audits')->where('medical_encounter_id',$saved->id)->count();
        $this->get(route('registration.clinical.encounters.edit',$args))->assertOk()
            ->assertSee('Медицинские полномочия приостановлены')
            ->assertSee('Сохранённый протокол — только чтение')
            ->assertSee('Тестовое заключение')->assertSee('Тестовые жалобы')->assertSee('Тестовый статус')
            ->assertDontSee('Заполнение недоступно до назначенного времени')
            ->assertDontSee('<form',false)->assertDontSee('Сохранить протокол');
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload(['conclusion'=>'Запрещённое изменение']))->assertForbidden();
        $this->assertSame($auditCount,DB::table('medical_encounter_audits')->where('medical_encounter_id',$saved->id)->count());
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$r,'conclusion'=>'Тестовое заключение']);
        $this->actingAs($private)->post(route('registration.clinical.encounters.save',$args2),$this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$r2,'created_by_user_id'=>$private->id]);
    }

    public function test_read_only_encounter_without_protocol_distinguishes_future_visit_from_clinical_hold(): void
    {
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.clinical_hold_management_enabled'=>true]);
        $admin=User::factory()->create(); $admin->assignRole(Role::findOrCreate('admins','web'));
        [$clinic]=$this->clinic('Клиника А'); [$user,$doctor]=$this->registered($clinic->id);
        $p=$this->patient($clinic->id,$doctor);
        $future=now('UTC')->addDay()->format('Y-m-d H:i:sP');
        $r=$this->visit($clinic->id,$p,$doctor,['for_datetime'=>$future,'appointment_starts_at_utc'=>$future]);
        $args=$this->args($clinic->id,$p,$r);
        $this->actingAs($user)->get(route('registration.clinical.encounters.edit',$args))->assertOk()
            ->assertSee('Заполнение недоступно до назначенного времени')->assertSee('Протокол ещё не создан.')
            ->assertDontSee('Медицинские полномочия приостановлены')->assertDontSee('<form',false);
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertStatus(409);
        $clinical=app(\App\Services\RegistrationClinicalHolds::class);
        $id=(int)$doctor->id;
        $clinical->decide($admin,'doctor',$id,['version'=>$clinical->inspect($admin,'doctor',$id)['version'],
            'decision'=>'hold','reference'=>'Тестовый акт','checked'=>'1']);
        $this->get(route('registration.clinical.encounters.edit',$args))->assertOk()
            ->assertSee('Медицинские полномочия приостановлены')->assertSee('Протокол ещё не создан.')
            ->assertDontSee('Заполнение недоступно до назначенного времени')->assertDontSee('<form',false)
            ->assertDontSee('Сохранённый протокол — только чтение');
        $this->postJson(route('registration.clinical.encounters.save',$args),$this->payload())->assertForbidden();
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$r]);
    }
}
