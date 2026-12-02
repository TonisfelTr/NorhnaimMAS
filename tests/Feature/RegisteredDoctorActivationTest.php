<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredDoctorActivationTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name): array
    {
        $clinic = Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$admin];
    }

    private function application(Clinic $clinic, array $overrides = []): array
    {
        $user = User::factory()->create();
        $fields = array_replace(['surname'=>'Тестов','name'=>'Врач','phone'=>'+70000000000','profession'=>'Психиатр',
            'birth_at'=>'1990-01-01','snils'=>'11223344595','accreditation_number'=>'TEST-A','accreditation_valid_until'=>today()->addYear()->toDateString()], $overrides);
        $application = RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,'request_type'=>'doctor',
            'status'=>'manual_review','payload'=>['private'=>Crypt::encryptString(json_encode($fields, JSON_THROW_ON_ERROR))],'submitted_at'=>now()]);
        return [$user,$application];
    }

    private function platform(): User
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admins','web'));
        return $user;
    }

    private function decision(User $actor, RegistrationRequest $application)
    {
        return $this->actingAs($actor)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1']);
    }

    public function test_activation_creates_profile_and_limits_access_to_active_clinic(): void
    {
        [$clinic,$admin] = $this->clinic('Клиника А');
        // This test covers the clinic opt-in scenario: doctors may manage personal price lists.
        $clinic->update(['pricelist_mode' => Clinic::PRICELIST_MODE_INDIVIDUAL]);
        [$foreignClinic,$foreignAdmin] = $this->clinic('Клиника Б');
        [$user,$application] = $this->application($clinic);
        $platform = $this->platform();
        $this->decision($admin,$application)->assertForbidden();
        $this->decision($platform,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertFalse($user->fresh()->hasRole('doctors'));
        $this->decision($foreignAdmin,$application)->assertForbidden();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$application->fresh()->status);
        $doctor = $user->fresh()->doctor;
        $this->assertNotNull($doctor);
        $this->assertNull($doctor->clinic_id);
        $this->assertTrue($user->fresh()->hasRole('doctors'));
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'active']);
        $this->assertDatabaseHas('doctor_credentials',['doctor_id'=>$doctor->id,'verification_source'=>'manual','verification_status'=>'verified']);
        $this->decision($admin,$application)->assertStatus(409);
        $this->actingAs($user->fresh())->get(route('registration.doctor.index'))->assertOk();
        $this->get(route('doctors.settings.pricelist', ['clinic_id' => $clinic->id]))
            ->assertOk()
            ->assertSee('Индивидуальный прайс врача');
        $this->post(route('doctors.settings.pricelist.save'), [
            'clinic_id' => $clinic->id,
            'items' => [[
                'group' => 'Консультации',
                'name' => 'Консультация зарегистрированного врача',
                'price' => 2900,
                'discount_price' => 0,
            ]],
        ])->assertRedirect();
        $this->assertDatabaseHas('doctor_pricelists', [
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'name' => 'Консультация зарегистрированного врача',
            'price' => 2900,
        ]);
        $this->get(route('doctors.settings.index', ['clinic_id' => $clinic->id]))->assertForbidden();
        $this->getJson(route('registration.doctor.index',['clinic_id'=>$foreignClinic->id]))->assertForbidden();
        $this->getJson('/api/doctors/search-patients')->assertForbidden();
        $this->getJson('/api/patients')->assertForbidden();
        $this->get(route('doctors.main'))->assertRedirect(route('registration.doctor.index'));
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->update(['status'=>'suspended','is_primary'=>false]);
        $this->getJson(route('registration.doctor.index'))->assertForbidden();
    }

    public function test_duplicate_normalized_snils_prevents_activation_and_keeps_application_pending_clinic(): void
    {
        [$clinic,$admin] = $this->clinic('Клиника для проверки');
        [$user,$application] = $this->application($clinic);
        Doctor::factory()->create(['clinic_id'=>$clinic->id,'snils'=>'112-233-445 95']);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertSessionHasErrors('checked');
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
        $this->assertFalse($user->fresh()->hasRole('doctors'));
    }

    public function test_expired_accreditation_cannot_activate_or_unlock_cabinet(): void
    {
        [$clinic,$admin] = $this->clinic('Клиника для срока');
        [$expired,$badApplication] = $this->application($clinic,['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $platform = $this->platform();
        $this->decision($platform,$badApplication)->assertRedirect();
        $this->decision($admin,$badApplication)->assertSessionHasErrors('accreditation_valid_until');
        $this->assertFalse($expired->fresh()->hasRole('doctors'));
        [$user,$application] = $this->application($clinic);
        $this->decision($platform,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        DB::table('doctors')->where('user_id',$user->id)->update(['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $this->actingAs($user->fresh())->getJson(route('registration.doctor.index'))->assertForbidden();
    }

    public function test_workspace_does_not_list_another_doctors_patients_or_appointments(): void
    {
        [$clinic,$admin] = $this->clinic('Клиника с пациентами');
        [$foreignClinic,$foreignAdmin] = $this->clinic('Другая клиника');
        [$user,$application] = $this->application($clinic);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $doctor = $user->fresh()->doctor;
        $other = Doctor::factory()->create(['clinic_id'=>$clinic->id]);
        foreach ([['СвойПациент',$clinic->id,$doctor->id],['ЧужойПациент',$clinic->id,$other->id],['ДругаяКлиника',$foreignClinic->id,$doctor->id]] as [$surname,$clinicId,$doctorId]) {
            $patientId = DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Тест','birth_at'=>'1990-01-01','clinic_id'=>$clinicId,'doctor_id'=>$doctorId,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('patient_clinics')->insert(['patient_id'=>$patientId,'clinic_id'=>$clinicId,'doctor_id'=>$doctorId,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('registry_records')->insert(['patient_id'=>$patientId,'clinic_id'=>$clinicId,'doctor_id'=>$doctorId,'for_datetime'=>now()->addDay(),'appointment_starts_at_utc'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $this->actingAs($user->fresh())->get(route('registration.doctor.index'))->assertOk()
            ->assertSee('СвойПациент')->assertDontSee('ЧужойПациент')->assertDontSee('ДругаяКлиника');
        $this->getJson(route('doctors.patients.medical_card', ['patient'=>$patientId]))->assertForbidden();
    }

    public function test_changed_qualification_requires_fresh_platform_confirmation_even_without_registry_gate(): void
    {
        config(['registration_registry.approval_required'=>false]);
        [$clinic,$admin]=$this->clinic('Клиника'); [$user,$application]=$this->application($clinic);
        $platform=$this->platform();
        $this->decision($platform,$application)->assertRedirect()->assertSessionHasNoErrors();
        $application->refresh(); $payload=$application->payload;
        $fields=\App\Services\PublicRegistrationService::privateFields($application);
        $fields['accreditation_number']='TEST-CHANGED';
        $payload['private']=Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR));
        $application->update(['payload'=>$payload]);
        $this->decision($admin,$application)->assertSessionHasErrors('checked');
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
        $this->actingAs($platform)->get(route('registration.review.index'))->assertOk()->assertSee('Повторно подтвердить квалификацию');
        $this->post(route('registration.review.decide',$application->id),['decision'=>'reconfirm_platform','checked'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctors',['user_id'=>$user->id,'accreditation_number'=>'TEST-CHANGED']);
        $this->assertNotEmpty($application->fresh()->payload['review_history']);
    }

    public function test_same_reviewer_cannot_confirm_both_stages(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника'); [$user,$application]=$this->application($clinic);
        $admin->assignRole(Role::findOrCreate('admins','web'));
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertForbidden();
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
    }

    public function test_clinic_membership_revoked_after_platform_decision_cannot_activate(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника'); [$user,$application]=$this->application($clinic);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        DB::table('clinic_user_memberships')->where('clinic_id',$clinic->id)->where('user_id',$admin->id)->update(['status'=>'ended']);
        $this->decision($admin,$application)->assertForbidden();
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
    }

    public function test_registered_organization_site_without_license_is_not_eligible_for_doctor_activation(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника'); [$user,$application]=$this->application($clinic);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Тестовая организация','status'=>'active']);
        $clinic->update(['medical_organization_id'=>$org->id]);
        $this->decision($admin,$application)->assertSessionHasErrors('clinic_id');
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
    }

    public function test_reassigned_patient_not_visible_in_previous_doctor_appointments(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника'); [$user,$application]=$this->application($clinic);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $doctor=$user->fresh()->doctor;
        $other=Doctor::factory()->create(['clinic_id'=>$clinic->id]);
        $patientId=DB::table('patients')->insertGetId(['surname'=>'ПереназначенныйТест','name'=>'Пациент','birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$other->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patientId,'clinic_id'=>$clinic->id,'doctor_id'=>$other->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('registry_records')->insert(['patient_id'=>$patientId,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'for_datetime'=>now()->addDay(),'appointment_starts_at_utc'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($user->fresh())->get(route('registration.doctor.index'))->assertOk()->assertDontSee('ПереназначенныйТест');
    }


    public function test_registered_doctor_cabinet_rechecks_license_for_exact_site(): void
    {
        [$clinic,$admin]=$this->clinic('Клиника с лицензией'); [$user,$application]=$this->application($clinic);
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Тестовая организация','status'=>'active']);
        $clinic->update(['medical_organization_id'=>$org->id]);
        $licenseId=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$org->id,'license_number'=>'TEST-LICENSE-A','status'=>'active','verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id'=>$org->id,'medical_organization_license_id'=>$licenseId,'clinic_id'=>$clinic->id,'activity_address'=>'Тестовый адрес','activity_types'=>'["Психиатрия"]','created_at'=>now(),'updated_at'=>now()]);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user->fresh())->get(route('registration.doctor.index'))->assertOk();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'suspended']);
        $this->getJson(route('registration.doctor.index'))->assertForbidden();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'active']);
        DB::table('medical_organization_license_clinics')->where('clinic_id',$clinic->id)->delete();
        $this->getJson(route('registration.doctor.index'))->assertForbidden();
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$user->fresh()->doctor->id,'clinic_id'=>$clinic->id,'status'=>'active']);
    }


    private function additionalLicensedClinic(string $name): array
    {
        [$clinic,$admin]=$this->clinic($name);
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>$name,'status'=>'active']);
        $clinic->update(['medical_organization_id'=>$org->id,'timezone'=>'UTC']);
        $license=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$org->id,'license_number'=>'TEST-ADDITIONAL-'.$clinic->id,'status'=>'active','verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id'=>$org->id,'medical_organization_license_id'=>$license,'clinic_id'=>$clinic->id,'activity_address'=>'Тестовый адрес','activity_types'=>'["Психиатрия"]','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$admin,$license];
    }

    private function additionalDoctor(): array
    {
        [$clinic,$admin]=$this->clinic('Основное место работы');
        [$user,$application]=$this->application($clinic);
        $this->decision($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $this->decision($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        return [$user->fresh(),$clinic,$admin];
    }

    private function membershipDecisionData(int $requestId,string $decision='approve'): array
    {
        $row=DB::table('doctor_clinic_membership_requests')->where('id',$requestId)->first();
        return ['decision'=>$decision,'checked'=>'1','version'=>app(\App\Services\DoctorClinicMembershipService::class)->version($row)];
    }

    public function test_additional_clinics_are_disabled_by_default(): void
    {
        config(['registration.additional_clinics_enabled'=>false]);
        [$doctor]=$this->additionalDoctor();
        $this->actingAs($doctor)->get(route('registration.memberships.index'))->assertNotFound();
        $this->assertDatabaseCount('doctor_clinic_membership_requests',0);
    }

    public function test_additional_clinic_approval_preserves_original_profile_and_uses_exact_administrator(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user,$original,$originalAdmin]=$this->additionalDoctor();
        [$target,$admin]=$this->additionalLicensedClinic('Дополнительная лицензированная площадка');
        $doctorId=$user->doctor->id;
        $this->actingAs($user)->get(route('registration.memberships.index'))->assertOk()->assertSee('Дополнительная лицензированная площадка')->assertHeader('Referrer-Policy','no-referrer');
        $this->post(route('registration.memberships.submit'),['clinic_id'=>$target->id,'checked'=>'1'])->assertRedirect(route('registration.memberships.index'));
        $id=(int)DB::table('doctor_clinic_membership_requests')->where('user_id',$user->id)->value('id');
        $this->assertDatabaseMissing('clinic_doctors',['doctor_id'=>$doctorId,'clinic_id'=>$target->id]);
        $this->get(route('registration.doctor.index',['clinic_id'=>$target->id]))->assertForbidden();
        $data=$this->membershipDecisionData($id);
        $this->actingAs($originalAdmin)->post(route('registration.memberships.decide',$id),$data)->assertNotFound();
        $this->actingAs($this->platform())->get(route('registration.memberships.review'))->assertForbidden();
        $this->actingAs($admin)->get(route('registration.memberships.review'))->assertOk()->assertSee('Тестов')->assertDontSee('11223344595');
        $this->post(route('registration.memberships.decide',$id),$data)->assertRedirect();
        $this->post(route('registration.memberships.decide',$id),$data)->assertStatus(409);
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$id,'status'=>'approved','reviewed_by_user_id'=>$admin->id]);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$doctorId,'clinic_id'=>$original->id,'status'=>'active','is_primary'=>true]);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$doctorId,'clinic_id'=>$target->id,'status'=>'active','is_primary'=>false,'ready_for_telemedicine'=>false]);
        $this->assertSame(1,Doctor::query()->where('user_id',$user->id)->count());
        $this->assertNull($user->fresh()->doctor->clinic_id);
        $this->assertDatabaseMissing('patient_clinics',['clinic_id'=>$target->id,'doctor_id'=>$doctorId]);
        $this->assertDatabaseMissing('employee_work_schedules',['clinic_id'=>$target->id,'employee_type'=>'doctor','employee_id'=>$doctorId]);
        $this->actingAs($user->fresh())->get(route('registration.doctor.index',['clinic_id'=>$target->id]))->assertOk();
        config(['registration.additional_clinics_enabled'=>false]);
        $this->get(route('registration.doctor.index',['clinic_id'=>$target->id]))->assertForbidden();
        $this->get(route('registration.doctor.index',['clinic_id'=>$original->id]))->assertOk();
    }

    public function test_additional_clinic_request_rejects_stale_site_evidence(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Площадка для повторной проверки');
        $service=app(\App\Services\DoctorClinicMembershipService::class);
        $id=$service->submit($user,$target->id);
        DB::table('medical_organization_license_clinics')->where('clinic_id',$target->id)->update(['activity_address'=>'Другой адрес']);
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),$this->membershipDecisionData($id))->assertStatus(409);
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$id,'status'=>'pending']);
        $this->assertDatabaseMissing('clinic_doctors',['doctor_id'=>$user->doctor->id,'clinic_id'=>$target->id]);
    }

    public function test_additional_clinic_request_rejects_expired_qualification(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Площадка для проверки квалификации');
        $id=app(\App\Services\DoctorClinicMembershipService::class)->submit($user,$target->id);
        DB::table('doctors')->where('id',$user->doctor->id)->update(['accreditation_valid_until'=>today()->subDays(2)->toDateString()]);
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),$this->membershipDecisionData($id))->assertStatus(409);
        $this->assertDatabaseMissing('clinic_doctors',['doctor_id'=>$user->doctor->id,'clinic_id'=>$target->id]);
    }

    public function test_pending_membership_cannot_be_duplicated_withdrawn_by_stranger_or_approved_after_withdrawal(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Площадка для отзыва');
        $id=app(\App\Services\DoctorClinicMembershipService::class)->submit($user,$target->id);
        $data=$this->membershipDecisionData($id);
        $this->actingAs($user)->post(route('registration.memberships.submit'),['clinic_id'=>$target->id,'checked'=>'1'])->assertStatus(409);
        $this->actingAs(User::factory()->create())->post(route('registration.memberships.withdraw',$id))->assertNotFound();
        $this->actingAs($user)->post(route('registration.memberships.withdraw',$id))->assertRedirect();
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),$data)->assertStatus(409);
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$id,'status'=>'withdrawn']);
    }

    public function test_membership_review_rechecks_lost_admin_membership_and_allows_explicit_rejection(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Площадка для отказа');
        $id=app(\App\Services\DoctorClinicMembershipService::class)->submit($user,$target->id);
        $data=$this->membershipDecisionData($id,'reject');
        DB::table('clinic_user_memberships')->where('clinic_id',$target->id)->where('user_id',$admin->id)->update(['status'=>'ended']);
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),$data)->assertForbidden();
        $reviewer=User::factory()->create();$reviewer->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$target->id,'user_id'=>$reviewer->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($reviewer)->post(route('registration.memberships.decide',$id),$data)->assertRedirect();
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$id,'status'=>'rejected','reviewed_by_user_id'=>$reviewer->id]);
        $this->assertDatabaseMissing('clinic_doctors',['doctor_id'=>$user->doctor->id,'clinic_id'=>$target->id]);
    }

    public function test_additional_membership_rejects_historical_relationship_and_unlicensed_site(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target]=$this->additionalLicensedClinic('Ранее завершённое сотрудничество');
        DB::table('clinic_doctors')->insert(['clinic_id'=>$target->id,'doctor_id'=>$user->doctor->id,'status'=>'ended','is_primary'=>false,'ended_at'=>today()->subDay()->toDateString(),'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        [$unlicensed]=$this->clinic('Без лицензированной площадки');
        $this->actingAs($user)->post(route('registration.memberships.submit'),['clinic_id'=>$target->id,'checked'=>'1'])->assertStatus(409);
        $this->post(route('registration.memberships.submit'),['clinic_id'=>$unlicensed->id,'checked'=>'1'])->assertStatus(409);
        $this->assertDatabaseCount('doctor_clinic_membership_requests',0);
    }


    public function test_membership_history_cannot_be_deleted_or_reopened_by_normal_sql(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        [$user]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Площадка для аудита');
        $service=app(\App\Services\DoctorClinicMembershipService::class);
        $id=$service->submit($user,$target->id);
        $service->withdraw($user,$id);
        foreach (['delete','reopen'] as $attempt) {
            try {
                DB::transaction(function () use ($id,$attempt): void {
                    $q=DB::table('doctor_clinic_membership_requests')->where('id',$id);
                    if ($attempt === 'delete') $q->delete();
                    else $q->update(['status'=>'pending','decided_at'=>null]);
                });
                $this->fail('Membership history mutation must be denied');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertSame('23514',(string)$e->getCode());
            }
        }
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$id,'status'=>'withdrawn']);
    }


    private function endFixture(): array
    {
        config(['registration.additional_clinics_enabled'=>true,'registration.membership_end_enabled'=>true]);
        [$user,$original,$originalAdmin]=$this->additionalDoctor();[$target,$admin]=$this->additionalLicensedClinic('Дополнительное место для завершения');
        $service=app(\App\Services\DoctorClinicMembershipService::class);$id=$service->submit($user,$target->id);
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),$this->membershipDecisionData($id))->assertRedirect();
        $r=DB::table($service::TABLE)->where('id',$id)->first();
        $data=['checked'=>'1','version'=>app(\App\Services\DoctorClinicMembershipEnd::class)->version($r)];
        return [$user,$original,$originalAdmin,$target,$admin,$r,$data];
    }

    public function test_unused_additional_membership_can_be_ended_by_owner_without_affecting_primary(): void
    {
        [$user,$original,$originalAdmin,$target,$admin,$r,$data]=$this->endFixture();
        $this->actingAs($user)->get(route('registration.memberships.index'))->assertOk()->assertSee('Завершить сотрудничество');
        $this->get(route('registration.doctor.index',['clinic_id'=>$target->id]))->assertOk();
        $this->post(route('registration.memberships.end',$r->id),$data)->assertRedirect();
        $this->assertDatabaseHas('clinic_doctors',['id'=>$r->membership_id,'status'=>'ended','ready_for_telemedicine'=>false]);
        $this->assertDatabaseHas('doctor_clinic_membership_end_events',['membership_id'=>$r->membership_id,'actor_user_id'=>$user->id,'reason_code'=>'doctor_termination']);
        $this->assertDatabaseHas('doctor_clinic_membership_requests',['id'=>$r->id,'status'=>'approved']);
        $this->get(route('registration.doctor.index',['clinic_id'=>$target->id]))->assertForbidden();
        $this->get(route('registration.doctor.index',['clinic_id'=>$original->id]))->assertOk();
        $this->post(route('registration.memberships.end',$r->id),$data)->assertStatus(409);
        $this->post(route('registration.memberships.submit'),['clinic_id'=>$target->id,'checked'=>'1'])->assertStatus(409);
        $this->assertDatabaseCount('doctor_clinic_membership_end_events',1);
    }

    public function test_additional_membership_end_requires_exact_staff_and_live_membership(): void
    {
        [$user,$original,$originalAdmin,$target,$admin,$r,$data]=$this->endFixture();
        $this->actingAs($originalAdmin)->post(route('registration.memberships.staff-end',$r->id),$data)->assertNotFound();
        $this->actingAs($this->platform())->post(route('registration.memberships.staff-end',$r->id),$data)->assertForbidden();
        $this->actingAs($admin)->get(route('registration.memberships.review'))->assertOk()->assertSee('Действующие дополнительные членства');
        DB::table('clinic_user_memberships')->where('clinic_id',$target->id)->where('user_id',$admin->id)->update(['status'=>'ended']);
        $this->post(route('registration.memberships.staff-end',$r->id),$data)->assertForbidden();
        DB::table('clinic_user_memberships')->where('clinic_id',$target->id)->where('user_id',$admin->id)->update(['status'=>'active']);
        $this->post(route('registration.memberships.staff-end',$r->id),$data)->assertRedirect();
        $this->assertDatabaseHas('doctor_clinic_membership_end_events',['membership_id'=>$r->membership_id,'actor_user_id'=>$admin->id,'reason_code'=>'clinic_termination']);
        $this->assertDatabaseHas('clinic_doctors',['id'=>$r->membership_id,'status'=>'ended']);
    }

    public function test_membership_end_does_not_disrupt_existing_patient_assignments(): void
    {
        [$user,$original,$originalAdmin,$target,$admin,$r,$data]=$this->endFixture();
        $patientId=DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент','birth_at'=>'1990-01-01','clinic_id'=>$target->id,'doctor_id'=>$r->doctor_id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patientId,'clinic_id'=>$target->id,'doctor_id'=>$r->doctor_id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($user)->post(route('registration.memberships.end',$r->id),$data)->assertStatus(409);
        $this->actingAs($admin)->post(route('registration.memberships.staff-end',$r->id),$data)->assertStatus(409);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patientId,'is_active'=>true,'doctor_id'=>$r->doctor_id]);
        $this->assertDatabaseHas('clinic_doctors',['id'=>$r->membership_id,'status'=>'active']);
        $this->assertDatabaseCount('doctor_clinic_membership_end_events',0);
    }

    public function test_membership_end_flag_version_and_terminal_history_are_enforced(): void
    {
        [$user,$original,$originalAdmin,$target,$admin,$r,$data]=$this->endFixture();
        config(['registration.membership_end_enabled'=>false]);
        $this->actingAs($user)->post(route('registration.memberships.end',$r->id),$data)->assertNotFound();
        config(['registration.membership_end_enabled'=>true]);
        $this->post(route('registration.memberships.end',$r->id),array_replace($data,['version'=>str_repeat('0',64)]))->assertStatus(409);
        $this->post(route('registration.memberships.end',$r->id),$data)->assertRedirect();
        foreach (['delete_history','reopen_link','new_link'] as $attempt) {
            try {
                DB::transaction(function () use ($r,$attempt): void {
                    if ($attempt==='delete_history') DB::table('doctor_clinic_membership_end_events')->where('membership_id',$r->membership_id)->delete();
                    elseif ($attempt==='reopen_link') DB::table('clinic_doctors')->where('id',$r->membership_id)->update(['status'=>'active','ended_at'=>null]);
                    else DB::table('clinic_doctors')->insert(['doctor_id'=>$r->doctor_id,'clinic_id'=>$r->clinic_id,'status'=>'active','is_primary'=>false,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
                });$this->fail('Terminal membership changed');
            } catch (\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        }
        $this->assertDatabaseHas('clinic_doctors',['id'=>$r->membership_id,'status'=>'ended']);
    }

}
