<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredRegistrarActivationTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name): array
    {
        $clinic=Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient',
            'registration_status'=>'active','timezone'=>'UTC']);
        $admin=User::factory()->create();
        $admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin',
            'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$admin];
    }

    private function application(Clinic $clinic, string $status='awaiting_clinic'): array
    {
        $user=User::factory()->create();
        $application=RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,
            'request_type'=>'registrar','status'=>$status,'payload'=>['private'=>Crypt::encryptString(json_encode([
                'surname'=>'Тестов','name'=>'Регистратор','phone'=>'+70000000000',
            ],JSON_THROW_ON_ERROR))],'submitted_at'=>now()]);
        return [$user,$application];
    }

    private function confirm(User $actor, RegistrationRequest $application)
    {
        return $this->actingAs($actor)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1']);
    }

    private function staff(Clinic $clinic, User $admin): User
    {
        [$user,$application]=$this->application($clinic);
        $this->confirm($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        return $user->fresh();
    }

    private function fixture(Clinic $clinic, string $surname='СвояКарта'): array
    {
        config(['doctor_appointment_availability.default_duration_minutes'=>30,'doctor_appointment_availability.slot_step_minutes'=>15]);
        // Direct doctors.clinic_id intentionally remains NULL: the registrar uses the pivot.
        $doctor=Doctor::factory()->create(['clinic_id'=>null,'surname'=>$surname.'Врач']);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>true,
            'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $patientId=DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Тест','birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patientId,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $date=now('UTC')->addDays(7)->startOfWeek()->addWeek()->toDateString();
        $buildingId = DB::table('clinic_buildings')->insertGetId([
            'clinic_id' => $clinic->id,
            'number' => '1',
            'name' => 'Основной корпус',
            'address' => 'Тестовый адрес',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('clinic_cabinets')->insert(['clinic_id'=>$clinic->id,'building_id'=>$buildingId,'doctor_id'=>$doctor->id,'cabinet'=>'101',
            'cabinet_type'=>'doctor','enabled'=>true,'count_107'=>0,'count_148'=>0,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('employee_work_schedules')->insert(['clinic_id'=>$clinic->id,'employee_type'=>'doctor','employee_id'=>$doctor->id,
            'day_number'=>1,'enabled'=>true,'start_time'=>'09:00:00','end_time'=>'12:00:00','created_at'=>now(),'updated_at'=>now()]);
        return [$doctor,$patientId,$date];
    }

    private function data(Clinic $clinic, Doctor $doctor, int $patientId, string $date, string $time='09:00'): array
    {
        return ['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'patient_id'=>$patientId,'appointment_datetime'=>$date.'T'.$time];
    }

    public function test_approval_by_own_clinic_and_revocation(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника A');
        [$other,$foreign]=$this->clinic('Клиника B');
        [$user,$application]=$this->application($clinic);
        $this->actingAs($user)->getJson(route('registration.registrar.index'))->assertForbidden();
        $this->confirm($foreign,$application)->assertForbidden();
        $platform=User::factory()->create();$platform->assignRole(Role::findOrCreate('admins','web'));
        $this->confirm($platform,$application)->assertForbidden();
        $this->assertFalse($user->fresh()->hasRole('registrar'));
        $this->confirm($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($user->fresh()->hasRole('registrar'));
        $this->assertDatabaseHas('clinic_user_memberships',['user_id'=>$user->id,'clinic_id'=>$clinic->id,'role'=>'registrar','status'=>'active']);
        $this->confirm($admin,$application)->assertStatus(409);
        $this->actingAs($user->fresh())->get(route('registration.registrar.index'))->assertOk();
        $this->getJson(route('registration.registrar.index',['clinic_id'=>$other->id]))->assertForbidden();
        $this->getJson('/api/doctors/search-patients')->assertForbidden();
        $this->getJson('/api/patients')->assertForbidden();
        $this->getJson(route('registration.review.index'))->assertForbidden();
        DB::table('clinic_user_memberships')->where('user_id',$user->id)->update(['status'=>'suspended']);
        $this->getJson(route('registration.registrar.index'))->assertForbidden();
    }

    public function test_already_confirmed_application_can_be_activated_without_duplicate_membership(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника ранее подтверждённых заявок');
        [$user,$application]=$this->application($clinic,'clinic_confirmed');
        $this->actingAs($admin)->get(route('registration.review.index'))->assertOk()->assertSee('Регистратор');
        $this->confirm($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertSame(1,DB::table('clinic_user_memberships')->where('user_id',$user->id)->count());
    }

    public function test_book_and_cancel_with_audit_and_no_double_booking(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника записи');
        $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $this->actingAs($staff)->get(route('registration.registrar.index',['clinic_id'=>$clinic->id,'date'=>$date,
            'q'=>'СвояКарта','patient_id'=>$patient,'doctor_id'=>$doctor->id]))->assertOk()->assertSee('09:00')->assertSee('СвояКарта');
        $data=$this->data($clinic,$doctor,$patient,$date);
        $this->post(route('registration.registrar.store'),$data)->assertRedirect()->assertSessionHasNoErrors();
        $record=RegistryRecord::query()->where('patient_id',$patient)->where('doctor_id',$doctor->id)->firstOrFail();
        $this->assertSame((int)$clinic->id,(int)$record->clinic_id);
        $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,'actor_user_id'=>$staff->id,'action'=>'created']);
        $this->postJson(route('registration.registrar.store'),$data)->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->postJson(route('registration.registrar.store'),$this->data($clinic,$doctor,$patient,$date,'09:15'))->assertUnprocessable();
        $this->get(route('registration.registrar.index',['clinic_id'=>$clinic->id,'date'=>$date]))->assertOk()->assertSee('СвояКарта');
        $this->delete(route('registration.registrar.cancel',$record->id),['clinic_id'=>$clinic->id])->assertRedirect();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,'actor_user_id'=>$staff->id,'action'=>'cancelled']);
    }

    public function test_cross_clinic_patient_doctor_and_record_are_not_accessible(): void
    {
        [$clinic,$admin]=$this->clinic('Своя клиника');[$foreign,$foreignAdmin]=$this->clinic('Чужая клиника');
        $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic,'СвояКарта');
        [$otherDoctor,$otherPatient]=$this->fixture($foreign,'ЧужаяКарта');
        $foreignRecord=new RegistryRecord(['patient_id'=>$otherPatient,'doctor_id'=>$otherDoctor->id,'clinic_id'=>$foreign->id,
            'appointment_format'=>'in_person','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($foreignRecord,ClinicAppointmentTime::parseLocal($date.'T09:00',$foreign),(int)$foreign->id);$foreignRecord->save();
        $this->actingAs($staff)->get(route('registration.registrar.index',['clinic_id'=>$clinic->id,'date'=>$date,'q'=>'Карта']))
            ->assertOk()->assertSee('СвояКарта')->assertDontSee('ЧужаяКарта');
        $this->getJson(route('registration.registrar.index',['clinic_id'=>$clinic->id,'patient_id'=>$otherPatient,'date'=>$date]))->assertNotFound();
        $this->postJson(route('registration.registrar.store'),$this->data($clinic,$otherDoctor,$patient,$date))->assertNotFound();
        $this->postJson(route('registration.registrar.store'),$this->data($clinic,$doctor,$otherPatient,$date))->assertNotFound();
        $this->postJson(route('registration.registrar.store'),$this->data($foreign,$otherDoctor,$otherPatient,$date))->assertForbidden();
        $this->deleteJson(route('registration.registrar.cancel',$foreignRecord->id),['clinic_id'=>$clinic->id])->assertNotFound();
        $this->assertDatabaseHas('registry_records',['id'=>$foreignRecord->id,'deleted_at'=>null]);
    }

    public function test_closed_schedule_and_clinically_documented_visit_cannot_be_modified(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника с закрытым расписанием');$staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $this->actingAs($staff)->postJson(route('registration.registrar.store'),$this->data($clinic,$doctor,$patient,$date,'18:00'))
            ->assertUnprocessable();
        $this->post(route('registration.registrar.store'),$this->data($clinic,$doctor,$patient,$date))->assertRedirect()->assertSessionHasNoErrors();
        $record=RegistryRecord::query()->where('patient_id',$patient)->firstOrFail();
        DB::table('medical_encounters')->insert(['registry_record_id'=>$record->id,'created_at'=>now(),'updated_at'=>now()]);
        $this->deleteJson(route('registration.registrar.cancel',$record->id),['clinic_id'=>$clinic->id])->assertStatus(409);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->update(['is_primary'=>false,'status'=>'suspended']);
        $this->postJson(route('registration.registrar.store'),$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertNotFound();
    }

    private function eligibleDoctor(Doctor $doctor,string $until): void
    {
        $doctor->forceFill(['accreditation_status'=>'verified','accreditation_number'=>'TEST-BOOKING-ACC',
            'accreditation_speciality'=>$doctor->profession,'accreditation_valid_until'=>$until,
            'professional_verified_at'=>now()])->save();
        $doctor->credentials()->create(['kind'=>'accreditation','title'=>'Тестовая аккредитация',
            'registry_number'=>'TEST-BOOKING-ACC','speciality'=>$doctor->profession,'valid_until'=>$until,
            'verification_status'=>'verified','verified_at'=>now()]);
    }

    private function licensedSite(Clinic $clinic,?string $until): array
    {
        $orgId=DB::table('medical_organizations')->insertGetId(['organization_type'=>'legal_entity',
            'name'=>'Тестовая организация','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $clinic->forceFill(['medical_organization_id'=>$orgId])->save();
        $licenseId=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$orgId,
            'license_number'=>'TEST-BOOKING-LIC','status'=>'active','verified_at'=>now(),
            'issued_at'=>today()->subYear()->toDateString(),'valid_until'=>$until,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id'=>$orgId,
            'medical_organization_license_id'=>$licenseId,'clinic_id'=>$clinic->id,'activity_address'=>$clinic->address,
            'created_at'=>now(),'updated_at'=>now()]);
        return [$orgId,$licenseId];
    }

    public function test_strict_booking_gate_requires_current_document_and_exact_licensed_site(): void
    {
        config(['registration_registry.booking_eligibility_required'=>true]);
        [$clinic,$admin]=$this->clinic('Контроль полномочий'); $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $url=route('registration.registrar.store'); $payload=$this->data($clinic,$doctor,$patient,$date);
        $this->actingAs($staff)->postJson($url,$payload)->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->eligibleDoctor($doctor,today()->addYear()->toDateString());
        $this->postJson($url,$payload)->assertUnprocessable(); // no organization
        [$orgId,$licenseId]=$this->licensedSite($clinic,$date);
        [$other]=$this->clinic('Другая площадка');
        $other->forceFill(['medical_organization_id'=>$orgId])->save();
        DB::table('medical_organization_license_clinics')->where('medical_organization_license_id',$licenseId)->update(['clinic_id'=>$other->id]);
        $this->postJson($url,$payload)->assertUnprocessable(); // another site is insufficient
        DB::table('medical_organization_license_clinics')->where('medical_organization_license_id',$licenseId)->update(['clinic_id'=>$clinic->id]);
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient]);
        $this->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors(); // inclusive expiry date
        $this->assertDatabaseHas('registry_records',['patient_id'=>$patient,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id]);
    }

    public function test_strict_booking_gate_keeps_existing_records_and_allows_scoped_cancellation_after_license_expiry(): void
    {
        config(['registration_registry.booking_eligibility_required'=>true]);
        [$clinic,$admin]=$this->clinic('Отмена после истечения'); $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $this->eligibleDoctor($doctor,today()->addYear()->toDateString());
        [$orgId,$licenseId]=$this->licensedSite($clinic,null); // open-ended verified license
        $url=route('registration.registrar.store');
        $this->actingAs($staff)->post($url,$this->data($clinic,$doctor,$patient,$date))->assertRedirect()->assertSessionHasNoErrors();
        $record=RegistryRecord::query()->where('patient_id',$patient)->firstOrFail();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['valid_until'=>today('UTC')->toDateString()]);
        $this->postJson($url,$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertUnprocessable();
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->get(route('registration.registrar.index',['clinic_id'=>$clinic->id,'date'=>$date]))->assertOk();
        $this->delete(route('registration.registrar.cancel',$record->id),['clinic_id'=>$clinic->id])->assertRedirect();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,'action'=>'cancelled']);
        $this->assertDatabaseHas('clinic_user_memberships',['clinic_id'=>$clinic->id,'user_id'=>$staff->id,'status'=>'active']);
    }

    public function test_strict_booking_gate_rejects_future_issued_or_suspended_license_and_changed_doctor_document(): void
    {
        config(['registration_registry.booking_eligibility_required'=>true]);
        [$clinic,$admin]=$this->clinic('Сроки документов'); $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $this->eligibleDoctor($doctor,today()->addYear()->toDateString());
        [$orgId,$licenseId]=$this->licensedSite($clinic,null);
        $url=route('registration.registrar.store'); $payload=$this->data($clinic,$doctor,$patient,$date);
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['issued_at'=>today('UTC')->addDay()->toDateString()]);
        $this->actingAs($staff)->postJson($url,$payload)->assertUnprocessable();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['issued_at'=>null,'status'=>'suspended']);
        $this->postJson($url,$payload)->assertUnprocessable();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'active']);
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>today()->addYears(2)->toDateString()]);
        $this->postJson($url,$payload)->assertUnprocessable();
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>today()->addYear()->toDateString(),
            'accreditation_valid_from'=>today('UTC')->addDay()->toDateString()]);
        $this->postJson($url,$payload)->assertUnprocessable();
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_from'=>null]);
        DB::table('medical_organizations')->where('id',$orgId)->update(['status'=>'suspended']);
        $this->postJson($url,$payload)->assertUnprocessable();
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient]);
    }

    public function test_strict_booking_gate_is_disabled_by_default_and_rechecks_direct_assert(): void
    {
        [$clinic,$admin]=$this->clinic('Прямая проверка интервалов');
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $service=app(\App\Services\DoctorAppointmentAvailability::class);
        $this->assertFalse(\App\Services\RegistrationBookingEligibility::enabled());
        $this->assertContains('09:00',$service->day($doctor,$clinic->id,$date,30,'in_person',true)['slots']);
        config(['registration_registry.booking_eligibility_required'=>true]);
        $this->eligibleDoctor($doctor,today()->addYear()->toDateString());
        [$orgId,$licenseId]=$this->licensedSite($clinic,null);
        $this->assertContains('09:00',$service->day($doctor,$clinic->id,$date,30,'in_person',true)['slots']);
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'suspended']);
        $this->assertSame([],$service->day($doctor,$clinic->id,$date,30,'in_person',true)['slots']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->assert($doctor,$clinic->id,ClinicAppointmentTime::parseLocal($date.'T09:00',$clinic),30,'in_person',true);
    }

    public function test_administrative_booking_hold_blocks_registrar_without_erasing_existing_record(): void
    {
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.booking_hold_management_enabled'=>true,'registration_registry.booking_eligibility_required'=>false]);
        $platform=User::factory()->create(); $platform->assignRole(Role::findOrCreate('admins','web'));
        [$clinic,$admin]=$this->clinic('Административное ограничение'); $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $doctorUser=User::factory()->create(); $doctorUser->assignRole(Role::findOrCreate('doctors','web'));
        $doctor->forceFill(['user_id'=>$doctorUser->id])->save();
        $this->eligibleDoctor($doctor,today()->addYear()->toDateString());
        [$orgId,$licenseId]=$this->licensedSite($clinic,null);
        $url=route('registration.registrar.store');
        $this->actingAs($staff)->post($url,$this->data($clinic,$doctor,$patient,$date))->assertRedirect()->assertSessionHasNoErrors();
        $record=RegistryRecord::query()->where('patient_id',$patient)->firstOrFail();
        $holds=app(\App\Services\RegistrationBookingHolds::class);
        $decide=function(string $type,int $id,string $decision) use ($holds,$platform): void {
            $holds->decide($platform,$type,$id,['version'=>$holds->inspect($platform,$type,$id)['version'],
                'decision'=>$decision,'reference'=>'Тестовое решение','checked'=>'1']);
        };
        $decide('organization',$orgId,'hold');
        $decide('doctor',$doctor->id,'hold');
        $availability=app(\App\Services\DoctorAppointmentAvailability::class);
        $this->assertSame([],$availability->day($doctor,$clinic->id,$date,30,'in_person',true)['slots']);
        $this->postJson($url,$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $decide('organization',$orgId,'release');
        $this->postJson($url,$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertUnprocessable();
        config(['registration_registry.booking_hold_management_enabled'=>false]);
        $this->postJson($url,$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertUnprocessable();
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->delete(route('registration.registrar.cancel',$record->id),['clinic_id'=>$clinic->id])->assertRedirect();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        config(['registration_registry.booking_hold_management_enabled'=>true]);
        $decide('doctor',$doctor->id,'release');
        $this->post($url,$this->data($clinic,$doctor,$patient,$date,'10:00'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_user_memberships',['clinic_id'=>$clinic->id,'user_id'=>$staff->id,'status'=>'active']);
    }

    private function attachTestDoctorAccount(Doctor $doctor): User
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor->forceFill(['user_id'=>$user->id])->save();
        return $user;
    }

    private function createTestBan(User $doctor, string $from, ?string $to): void
    {
        $admin=User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admins','web'));
        $ruleId=DB::table('rules')->insertGetId(['point'=>'HTTP-BAN','text'=>'Проверка записи при блокировке',
            'created_at'=>now(),'updated_at'=>now()]);
        \App\Models\Banned::query()->forceCreate(['user_id'=>$doctor->id,'admin_id'=>$admin->id,
            'rule_id'=>$ruleId,'from'=>$from,'to'=>$to]);
    }

    public function test_http_booking_rejects_future_partial_ban_and_accepts_nonoverlapping_slots(): void
    {
        config(['app.timezone'=>'UTC','registration_registry.booking_eligibility_required'=>false]);
        [$clinic,$admin]=$this->clinic('Будущая блокировка врача');
        $staff=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        $doctorUser=$this->attachTestDoctorAccount($doctor);
        $this->createTestBan($doctorUser,$date.' 09:45:00',$date.' 10:30:00');
        $url=route('registration.registrar.store');
        $this->actingAs($staff);
        foreach (['09:30','10:00','10:30'] as $clock) {
            $this->postJson($url,$this->data($clinic,$doctor,$patient,$date,$clock))
                ->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        }
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient]);
        $this->assertDatabaseMissing('registry_scheduling_audits',['clinic_id'=>$clinic->id,'actor_user_id'=>$staff->id,'action'=>'created']);
        foreach (['09:00','10:45'] as $clock) {
            $this->post($url,$this->data($clinic,$doctor,$patient,$date,$clock))
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(2,RegistryRecord::query()->where('patient_id',$patient)->where('clinic_id',$clinic->id)->count());
        $this->assertSame(2,DB::table('registry_scheduling_audits')->where('clinic_id',$clinic->id)
            ->where('actor_user_id',$staff->id)->where('action','created')->count());
    }

    public function test_http_booking_is_restored_automatically_after_ban_expires(): void
    {
        config(['app.timezone'=>'UTC','registration_registry.booking_eligibility_required'=>false]);
        $this->travelTo(now('UTC')->startOfDay()->addHours(8));
        try {
            [$clinic,$admin]=$this->clinic('Истечение блокировки врача');
            $staff=$this->staff($clinic,$admin);
            [$doctor,$patient,$date]=$this->fixture($clinic);
            $doctorUser=$this->attachTestDoctorAccount($doctor);
            $this->createTestBan($doctorUser,now('UTC')->subHour()->toDateTimeString(),now('UTC')->toDateTimeString());
            $url=route('registration.registrar.store');
            $payload=$this->data($clinic,$doctor,$patient,$date);
            $this->assertTrue(\App\Models\Banned::isActiveFor($doctorUser->id));
            $this->actingAs($staff)->postJson($url,$payload)->assertNotFound();
            $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient]);
            $this->travel(1)->seconds();
            $this->assertFalse(\App\Models\Banned::isActiveFor($doctorUser->id));
            $this->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('registry_records',['patient_id'=>$patient,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id]);
            $this->assertDatabaseHas('banned',['user_id'=>$doctorUser->id,'deleted_at'=>null]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_shared_patient_can_book_in_two_clinics_and_revocation_is_local(): void
    {
        config(['registration_registry.booking_eligibility_required'=>false]);
        [$first,$firstAdmin]=$this->clinic('Прикрепление A');
        [$second,$secondAdmin]=$this->clinic('Прикрепление B');
        $firstStaff=$this->staff($first,$firstAdmin);
        $secondStaff=$this->staff($second,$secondAdmin);
        [$firstDoctor,$patient,$date]=$this->fixture($first,'ОбщаяКарта');
        [$secondDoctor]=$this->fixture($second,'ДругаяКарта');
        DB::table('patient_clinics')->where('patient_id',$patient)->where('clinic_id',$first->id)
            ->update(['is_primary'=>true,'attached_at'=>now()]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patient,'clinic_id'=>$second->id,
            'doctor_id'=>$secondDoctor->id,'is_primary'=>false,'is_active'=>true,'attached_at'=>now(),
            'created_at'=>now(),'updated_at'=>now()]);
        $identity=DB::table('patients')->where('id',$patient)->first(['clinic_id','doctor_id','surname','name']);
        $url=route('registration.registrar.store');
        $this->actingAs($firstStaff)->post($url,$this->data($first,$firstDoctor,$patient,$date,'09:00'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($secondStaff)->post($url,$this->data($second,$secondDoctor,$patient,$date,'10:00'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($identity,DB::table('patients')->where('id',$patient)->first(['clinic_id','doctor_id','surname','name']));
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient,'clinic_id'=>$first->id,
            'doctor_id'=>$firstDoctor->id,'is_active'=>true,'is_primary'=>true]);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient,'clinic_id'=>$second->id,
            'doctor_id'=>$secondDoctor->id,'is_active'=>true,'is_primary'=>false]);
        $secondRecord=RegistryRecord::query()->where('patient_id',$patient)->where('clinic_id',$second->id)->firstOrFail();
        // This simulates the persisted result of a future authorized detach operation.
        // No new application-level attachment or detachment permission is granted here.
        DB::table('patient_clinics')->where('patient_id',$patient)->where('clinic_id',$second->id)
            ->update(['is_active'=>false,'detached_at'=>now(),'updated_at'=>now()]);
        $this->getJson(route('registration.registrar.index',['clinic_id'=>$second->id,'patient_id'=>$patient,'date'=>$date]))->assertNotFound();
        $this->postJson($url,$this->data($second,$secondDoctor,$patient,$date,'11:00'))->assertNotFound();
        $this->deleteJson(route('registration.registrar.cancel',$secondRecord->id),['clinic_id'=>$second->id])->assertNotFound();
        $this->assertDatabaseHas('registry_records',['id'=>$secondRecord->id,'deleted_at'=>null]);
        $this->actingAs($firstStaff)->post($url,$this->data($first,$firstDoctor,$patient,$date,'11:00'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient,'clinic_id'=>$first->id,'is_active'=>true]);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient,'clinic_id'=>$second->id,'is_active'=>false]);
        $this->assertSame(2,DB::table('patient_clinics')->where('patient_id',$patient)->count());
    }

    public function test_extra_registrar_membership_does_not_expand_original_application_scope(): void
    {
        [$clinic,$admin]=$this->clinic('Свой участок');
        [$other,$otherAdmin]=$this->clinic('Чужой участок');
        $user=$this->staff($clinic,$admin);
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$other->id,'user_id'=>$user->id,'role'=>'registrar','status'=>'active',
            'granted_by_user_id'=>$otherAdmin->id,'accepted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($user)->get(route('registration.registrar.index'))->assertOk()->assertSee('Свой участок')->assertDontSee('Чужой участок');
        $this->getJson(route('registration.registrar.index',['clinic_id'=>$other->id]))->assertForbidden();
        $this->assertSame([(int)$clinic->id],app(\App\Services\RegisteredRegistrarAccess::class)->clinics($user)->pluck('id')->map(fn($id)=>(int)$id)->all());
        DB::table('clinic_user_memberships')->where('clinic_id',$clinic->id)->where('user_id',$user->id)->update(['status'=>'suspended']);
        $this->getJson(route('registration.registrar.index'))->assertForbidden();
    }

    public function test_registrar_reloads_identity_and_rejects_mixed_role(): void
    {
        [$clinic,$admin]=$this->clinic('Проверка прав');
        $user=$this->staff($clinic,$admin);
        $this->actingAs($user)->get(route('registration.registrar.index'))->assertOk()->assertHeader('X-Frame-Options','DENY');
        $user->assignRole(Role::findOrCreate('admins','web'));
        $this->getJson(route('registration.registrar.index'))->assertForbidden();
        $user->removeRole('admins');
        DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>null]);
        try {
            app(\App\Services\RegisteredRegistrarAccess::class)->clinic($user,(int)$clinic->id);
            $this->fail('Stale verified identity was accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $this->assertSame(403,$error->getStatusCode()); }
    }

    public function test_licensed_site_must_still_be_valid_for_new_registrar_booking_when_optional_gate_off(): void
    {
        config(['registration_registry.booking_eligibility_required'=>false]);
        [$clinic,$admin]=$this->clinic('Проверка лицензии');
        $user=$this->staff($clinic,$admin);
        [$doctor,$patient,$date]=$this->fixture($clinic);
        [$org,$license]=$this->licensedSite($clinic,null);
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'suspended']);
        $this->actingAs($user)->postJson(route('registration.registrar.store'),$this->data($clinic,$doctor,$patient,$date))
            ->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient]);
        $this->get(route('registration.registrar.index'))->assertOk(); // existing scheduling/cancellation not disabled
    }

    public function test_same_doctor_cannot_be_double_booked_across_two_clinic_timezones(): void
    {
        config(['registration_registry.booking_eligibility_required'=>false]);
        [$first,$admin]=$this->clinic('UTC'); [$second,$adminB]=$this->clinic('UTC плюс семь');
        $second->update(['timezone'=>'Asia/Tomsk']);
        $firstStaff=$this->staff($first,$admin);$secondStaff=$this->staff($second,$adminB);
        [$doctor,$patient,$date]=$this->fixture($first);
        [$otherDoctor,$otherPatient]=$this->fixture($second);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$second->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        DB::table('clinic_cabinets')->where('clinic_id',$second->id)->where('doctor_id',$otherDoctor->id)->update(['doctor_id'=>$doctor->id]);
        DB::table('employee_work_schedules')->where('clinic_id',$second->id)->where('employee_id',$otherDoctor->id)->update(['employee_id'=>$doctor->id,'start_time'=>'16:00:00','end_time'=>'19:00:00']);
        DB::table('patient_clinics')->where('clinic_id',$second->id)->where('patient_id',$otherPatient)->update(['doctor_id'=>$doctor->id]);
        $url=route('registration.registrar.store');
        $this->actingAs($firstStaff)->post($url,$this->data($first,$doctor,$patient,$date,'09:00'))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($secondStaff)->postJson($url,$this->data($second,$doctor,$otherPatient,$date,'16:00'))->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->postJson($url,$this->data($second,$doctor,$otherPatient,$date,'16:15'))->assertUnprocessable();
        $this->post($url,$this->data($second,$doctor,$otherPatient,$date,'16:30'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2,RegistryRecord::query()->where('doctor_id',$doctor->id)->count());
    }
}
