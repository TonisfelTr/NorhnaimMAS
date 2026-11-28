<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\PatientClinicAttachmentRequests as Requests;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PatientClinicAttachmentPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['patient_attachments.enabled'=>true,'patient_attachments.detachment_enabled'=>false]);
    }

    private function makeAccount(string ...$roles): User
    {
        $user=User::factory()->create();
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role,'web'));
        return $user;
    }

    private function makeClinic(string $name): array
    {
        $clinic=Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient',
            'registration_status'=>'active','timezone'=>'UTC']);
        $admin=$this->makeAccount('clinic_admin');
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $doctorUser=$this->makeAccount('doctors');
        $doctor=Doctor::factory()->create(['user_id'=>$doctorUser->id,'clinic_id'=>null,
            'registration_status'=>null,'appointment_timezone'=>'UTC','surname'=>$name.'Врач']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id],
            ['status'=>'active','is_primary'=>true,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$admin,$doctor];
    }

    private function makePatient(Clinic $clinic, Doctor $doctor, string $surname='Тестов'): array
    {
        $user=$this->makeAccount('patients');
        $id=DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Пациент','birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'user_id'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->updateOrInsert(['patient_id'=>$id,'clinic_id'=>$clinic->id],
            ['doctor_id'=>$doctor->id,'is_active'=>true,'is_primary'=>true,'attached_at'=>now()->subDay(),'created_at'=>now(),'updated_at'=>now()]);
        return [$user,Patient::query()->without('doctor')->findOrFail($id)];
    }

    private function makeFutureVisit(Clinic $clinic, Doctor $doctor, Patient $patient): RegistryRecord
    {
        $record=new RegistryRecord(['patient_id'=>$patient->id,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'appointment_format'=>'in_person','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal(now('UTC')->addDays(3)->toDateString().'T09:00',$clinic),(int)$clinic->id);
        $record->save();
        return $record;
    }

    public function test_clinic_attachment_navigation_matches_live_direct_membership_and_flag(): void
    {
        [$clinic,$admin]=$this->makeClinic('Клиника навигации');
        $application=\App\Models\RegistrationRequest::query()->create([
            'user_id'=>$admin->id,'clinic_id'=>$clinic->id,'request_type'=>'clinic','status'=>'approved',
            'payload'=>[],'submitted_at'=>now(),
        ]);
        $this->actingAs($admin);
        $url=route('registration.attachments.index');
        $service=app(Requests::class);
        $this->assertTrue($service->canReviewPortal($admin));
        $this->view('registration.status',['application'=>$application,'errors'=>new \Illuminate\Support\ViewErrorBag()])->assertSee($url)->assertSee('Заявки на прикрепление');
        $this->get(route('registration.review.index'))->assertOk()->assertSee($url)->assertSee('Открыть заявки на прикрепление');
        $this->get($url)->assertOk();

        config(['patient_attachments.enabled'=>false]);
        $this->assertFalse($service->canReviewPortal($admin));
        $this->view('registration.status',['application'=>$application,'errors'=>new \Illuminate\Support\ViewErrorBag()])->assertDontSee($url);
        $this->get(route('registration.review.index'))->assertOk()->assertDontSee($url);
        $this->getJson($url)->assertNotFound();

        config(['patient_attachments.enabled'=>true]);
        DB::table('clinic_user_memberships')->where('user_id',$admin->id)->where('clinic_id',$clinic->id)
            ->update(['status'=>'suspended']);
        $this->assertFalse($service->canReviewPortal($admin));
        $this->view('registration.status',['application'=>$application,'errors'=>new \Illuminate\Support\ViewErrorBag()])->assertDontSee($url);
        $this->get($url)->assertOk()->assertSee('У вас нет действующих полномочий');
    }

    public function test_clinic_attachment_navigation_denies_platform_dual_role(): void
    {
        [$clinic,$admin]=$this->makeClinic('Клиника платформы');
        $application=\App\Models\RegistrationRequest::query()->create([
            'user_id'=>$admin->id,'clinic_id'=>$clinic->id,'request_type'=>'clinic','status'=>'approved',
            'payload'=>[],'submitted_at'=>now(),
        ]);
        $admin->assignRole(Role::findOrCreate('admins','web'));
        $admin=$admin->fresh();
        $this->actingAs($admin);
        $url=route('registration.attachments.index');
        $this->assertFalse(app(Requests::class)->canReviewPortal($admin));
        $this->view('registration.status',['application'=>$application,'errors'=>new \Illuminate\Support\ViewErrorBag()])->assertDontSee($url);
        $this->get(route('registration.review.index'))->assertOk()->assertDontSee($url);
        $this->getJson($url)->assertForbidden();
    }

    public function test_portal_is_closed_when_disabled(): void
    {
        config(['patient_attachments.enabled'=>false]);
        $this->actingAs($this->makeAccount('patients'))->getJson(route('patients.attachments.index'))->assertNotFound();
        $this->actingAs($this->makeAccount('clinic_admin'))->getJson(route('registration.attachments.index'))->assertNotFound();
    }

    public function test_patient_page_scopes_history_and_catalogue_and_uses_own_card(): void
    {
        [$a,,$da]=$this->makeClinic('Своя клиника');[$b,,$db]=$this->makeClinic('Новая клиника');
        [$user,$patient]=$this->makePatient($a,$da);[$other,$foreign]=$this->makePatient($a,$da,'ЧужойПациент');
        $foreignId=app(Requests::class)->submit($other,$b->id,$db->id);
        $res=$this->actingAs($user)->get(route('patients.attachments.index',['clinic_id'=>$b->id,'patient_id'=>$foreign->id]));
        $res->assertOk()->assertSee('Мои клиники и врачи')->assertSee('Новая клиникаВрач')->assertDontSee('ЧужойПациент');
        $res->assertViewHas('requests',fn($rows)=>!$rows->contains('id',$foreignId));
        $res->assertViewHas('links',fn($rows)=>$rows->count()===1 && (int)$rows->first()->clinic_id===(int)$a->id);
        $res->assertViewHas('doctors',fn($rows)=>$rows->contains('id',(int)$db->id) && !$rows->contains('id',(int)$da->id));
        $this->assertStringContainsString('no-store',$res->headers->get('Cache-Control'));
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id]);
    }

    public function test_patient_consent_and_exact_doctor_are_required_before_request_approval(): void
    {
        [$a,,$da]=$this->makeClinic('Клиника А');[$b,$admin,$db]=$this->makeClinic('Клиника Б');
        [$user,$patient]=$this->makePatient($a,$da);
        $url=route('patients.attachments.submit');$payload=['clinic_id'=>$b->id,'doctor_id'=>$db->id];
        $this->actingAs($user)->postJson($url,$payload)->assertUnprocessable()->assertJsonValidationErrors('accept_attachment');
        $this->postJson($url,$payload+['accept_attachment'=>'1','patient_id'=>$patient->id])->assertUnprocessable();
        $this->postJson($url,['clinic_id'=>$b->id,'doctor_id'=>$da->id,'accept_attachment'=>'1'])->assertNotFound();
        $this->post($url,$payload+['accept_attachment'=>'1'])->assertRedirect(route('patients.attachments.index'))->assertSessionHasNoErrors();
        $id=DB::table(Requests::TABLE)->where('patient_id',$patient->id)->value('id');
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending','requested_by_user_id'=>$user->id]);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id]);
        $this->actingAs($admin)->get(route('registration.attachments.index',['clinic_id'=>$b->id]))->assertOk()->assertSee('Тестов Пациент')->assertSee('Клиника БВрач');
        $this->postJson(route('registration.attachments.approve',$id),['doctor_id'=>$da->id])->assertUnprocessable();
        $this->post(route('registration.attachments.approve',$id))->assertRedirect(route('registration.attachments.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'approved']);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id,'doctor_id'=>$db->id,'is_active'=>true]);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$a->id,'doctor_id'=>$da->id,'is_active'=>true]);
        $this->postJson(route('registration.attachments.approve',$id))->assertStatus(409);
        $this->get(route('registration.attachments.index',['clinic_id'=>$b->id]))->assertOk()->assertDontSee('Тестов Пациент')->assertSee('Подтверждена');
    }

    public function test_review_rejects_foreign_clinic_and_platform_dual_role(): void
    {
        [$a,$adminA,$da]=$this->makeClinic('Клиника А');[$b,$adminB,$db]=$this->makeClinic('Клиника Б');
        [$user,$patient]=$this->makePatient($a,$da,'ЧужойПациент');
        $id=app(Requests::class)->submit($user,$b->id,$db->id);
        $this->actingAs($adminA)->get(route('registration.attachments.index'))->assertOk()->assertDontSee('ЧужойПациент');
        $this->getJson(route('registration.attachments.index',['clinic_id'=>$b->id]))->assertNotFound();
        $this->postJson(route('registration.attachments.approve',$id))->assertNotFound();
        $adminB->assignRole(Role::findOrCreate('admins','web'));
        $this->actingAs($adminB->fresh())->getJson(route('registration.attachments.index'))->assertForbidden();
        $this->postJson(route('registration.attachments.reject',$id))->assertForbidden();
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending']);
    }

    public function test_withdrawal_is_scoped_to_owner_and_rejection_does_not_attach(): void
    {
        [$a,,$da]=$this->makeClinic('Клиника А');[$b,$adminB,$db]=$this->makeClinic('Клиника Б');
        [$user,$patient]=$this->makePatient($a,$da);[$other]=$this->makePatient($a,$da);
        $id=app(Requests::class)->submit($user,$b->id,$db->id);
        $this->actingAs($other)->postJson(route('patients.attachments.withdraw',$id))->assertNotFound();
        $this->actingAs($user)->postJson(route('patients.attachments.withdraw',$id))->assertOk();
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'withdrawn']);
        $id2=app(Requests::class)->submit($user,$b->id,$db->id);
        $this->actingAs($adminB)->postJson(route('registration.attachments.reject',$id2))->assertOk();
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id2,'status'=>'rejected']);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id]);
    }

    public function test_unverified_and_missing_patient_cannot_submit(): void
    {
        [$a,,$da]=$this->makeClinic('Клиника А');[$b,,$db]=$this->makeClinic('Клиника Б');
        [$user,$patient]=$this->makePatient($a,$da);
        $data=['clinic_id'=>$b->id,'doctor_id'=>$db->id,'accept_attachment'=>'1'];
        $user->forceFill(['email_verified_at'=>null])->save();
        $this->actingAs($user->fresh())->postJson(route('patients.attachments.submit'),$data)->assertForbidden();
        // Missing chart is handled without accepting an externally supplied identity.
        $empty=$this->makeAccount('patients');
        $this->actingAs($empty)->get(route('patients.attachments.index'))->assertOk()->assertSee('Необходимо подтвердить медицинскую карту');
        $this->postJson(route('patients.attachments.submit'),$data)->assertStatus(409);
        $this->assertDatabaseCount(Requests::TABLE,0);
    }

    public function test_detachment_has_separate_disabled_flag_and_requires_explicit_confirmation(): void
    {
        [$a,,$da]=$this->makeClinic('Клиника А');[$user,$patient]=$this->makePatient($a,$da);
        $preview=route('patients.attachments.preview',$a->id);$detach=route('patients.attachments.detach',$a->id);
        $this->actingAs($user)->getJson($preview)->assertNotFound();
        $this->postJson($detach)->assertNotFound();
        config(['patient_attachments.detachment_enabled'=>true]);
        $response=$this->get($preview)->assertOk()->assertSee('Открепление от клиники');
        $token=$response->viewData('plan')['confirmation_token'];
        $this->postJson($detach,['confirmation_token'=>$token])->assertUnprocessable()->assertJsonValidationErrors('confirm_detachment');
        $this->postJson($detach,['confirm_detachment'=>'1','confirmation_token'=>str_repeat('0',64)])->assertStatus(409);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$a->id,'is_active'=>true]);
        $this->post($detach,['confirm_detachment'=>'1','confirmation_token'=>$token])->assertRedirect(route('patients.attachments.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$a->id,'is_active'=>false]);
    }

    public function test_detachment_rate_limit_is_independent_from_preview_and_request_routes(): void
    {
        config(['patient_attachments.detachment_enabled'=>true]);
        [$a,,$da]=$this->makeClinic('Клиника А');[$user,$patient]=$this->makePatient($a,$da);
        $preview=route('patients.attachments.preview',$a->id);
        $detach=route('patients.attachments.detach',$a->id);
        $this->actingAs($user);
        for ($i=0;$i<6;$i++) {
            $this->get($preview)->assertOk();
        }
        // Validation failures must still count against the mutation budget.
        for ($i=0;$i<5;$i++) {
            $this->postJson($detach,[])->assertUnprocessable()
                ->assertJsonValidationErrors('confirm_detachment');
        }
        $this->postJson($detach,[])->assertStatus(429);
        // Exhausting the detachment budget must not lock the read page or the request form.
        $this->get($preview)->assertOk();
        $this->postJson(route('patients.attachments.submit'),[])->assertUnprocessable()
            ->assertJsonValidationErrors('accept_attachment');
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$a->id,'is_active'=>true]);
    }

    public function test_detachment_http_rechecks_changed_future_visits_and_preserves_other_clinic(): void
    {
        config(['patient_attachments.detachment_enabled'=>true]);
        [$a,,$da]=$this->makeClinic('Клиника А');[$b,,$db]=$this->makeClinic('Клиника Б');
        [$user,$patient]=$this->makePatient($a,$da);
        $preview=route('patients.attachments.preview',$a->id);$detach=route('patients.attachments.detach',$a->id);
        $old=$this->actingAs($user)->get($preview)->assertOk()->viewData('plan')['confirmation_token'];
        $visit=$this->makeFutureVisit($a,$da,$patient);$other=$this->makeFutureVisit($b,$db,$patient);
        $this->postJson($detach,['confirm_detachment'=>'1','confirmation_token'=>$old])->assertStatus(409);
        $response=$this->get($preview)->assertOk()->assertSee('Будущие записи, которые будут отменены');
        $plan=$response->viewData('plan');$this->assertSame([(int)$visit->id],array_column($plan['cancellable'],'record_id'));
        $this->postJson($detach,['confirm_detachment'=>'1','confirmation_token'=>$plan['confirmation_token']])->assertOk();
        $this->assertSoftDeleted('registry_records',['id'=>$visit->id]);
        $this->assertDatabaseHas('registry_records',['id'=>$other->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id,'is_active'=>true]);
    }

    /** Legacy chart fixture: no appointment, no modern affiliation, optional verified owner. */
    private function makeLegacyAttachmentChart(Doctor $doctor, ?User $owner = null): Patient
    {
        $id = DB::table('patients')->insertGetId([
            'surname'=>'СтарыйТестовыйПациент', 'name'=>'Пациент', 'birth_at'=>'1990-01-01',
            'clinic_id'=>null, 'doctor_id'=>$doctor->id, 'user_id'=>$owner?->id,
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
        return Patient::query()->without('doctor')->findOrFail($id);
    }

    private function assertLegacyChartNotGranted(int $clinicId, Doctor $doctor, Patient $patient): void
    {
        // Test the explicit attachment gate, not the preceding licensed-context authorization.
        try {
            app(\App\Services\RegisteredClinicalAccess::class)->patient([
                'clinicId'=>$clinicId, 'doctor'=>$doctor,
            ], (int)$patient->id);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            $this->assertSame(404, $error->getStatusCode());
            return;
        }
        $this->fail('A legacy doctor_id alone must not grant registered clinical access.');
    }

    public function test_unowned_legacy_chart_cannot_be_claimed_through_attachment_portal(): void
    {
        [$clinic,,$doctor] = $this->makeClinic('Клиника старой карточки');
        $doctor->forceFill(['clinic_id'=>$clinic->id])->save();
        $patient = $this->makeLegacyAttachmentChart($doctor);
        $before = (array)DB::table('patients')->where('id',$patient->id)->first();
        $stranger = $this->makeAccount('patients');
        $this->actingAs($stranger)->get(route('patients.attachments.index', ['patient_id'=>$patient->id]))
            ->assertOk()->assertViewHas('hasPatient',false)->assertDontSee('СтарыйТестовыйПациент');
        $data = ['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'accept_attachment'=>'1'];
        $this->postJson(route('patients.attachments.submit'), $data + ['patient_id'=>$patient->id])
            ->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $this->postJson(route('patients.attachments.submit'), $data)->assertStatus(409);
        $this->assertLegacyChartNotGranted((int)$clinic->id,$doctor,$patient);
        $this->assertSame($before,(array)DB::table('patients')->where('id',$patient->id)->first());
        $this->assertDatabaseMissing(Requests::TABLE,['patient_id'=>$patient->id]);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$patient->id]);
    }

    public function test_first_explicit_attachment_preserves_legacy_chart_without_granting_old_clinic(): void
    {
        [$oldClinic,,$oldDoctor] = $this->makeClinic('Прежняя клиника');
        [$newClinic,$reviewer,$newDoctor] = $this->makeClinic('Выбранная клиника');
        $oldDoctor->forceFill(['clinic_id'=>$oldClinic->id])->save();
        // Simulates a card whose identity linkage has already been established.
        // This fixture does not test or bypass the actual identity verification endpoint.
        $owner = $this->makeAccount('patients');
        $patient = $this->makeLegacyAttachmentChart($oldDoctor,$owner);
        $before = (array)DB::table('patients')->where('id',$patient->id)->first();
        $this->actingAs($owner)->get(route('patients.attachments.index',['clinic_id'=>$newClinic->id]))
            ->assertOk()->assertViewHas('hasPatient',true)
            ->assertViewHas('links',fn($rows)=>$rows->isEmpty())
            ->assertViewHas('privateLinks',fn($rows)=>$rows->isEmpty());
        $this->assertLegacyChartNotGranted((int)$oldClinic->id,$oldDoctor,$patient);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
        $this->postJson(route('patients.attachments.submit'),[
            'clinic_id'=>$newClinic->id,'doctor_id'=>$newDoctor->id,'accept_attachment'=>'1',
        ])->assertOk();
        $request = DB::table(Requests::TABLE)->where('patient_id',$patient->id)->first();
        $this->assertNotNull($request);
        $this->assertSame('pending',$request->status);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
        $this->assertLegacyChartNotGranted((int)$newClinic->id,$newDoctor,$patient);
        $this->actingAs($reviewer)->postJson(route('registration.attachments.approve',$request->id))->assertOk();
        $this->assertDatabaseHas('patient_clinics',[
            'patient_id'=>$patient->id,'clinic_id'=>$newClinic->id,'doctor_id'=>$newDoctor->id,'is_active'=>true,
        ]);
        $this->assertSame(1,DB::table('patient_clinics')->where('patient_id',$patient->id)->count());
        $this->assertLegacyChartNotGranted((int)$oldClinic->id,$oldDoctor,$patient);
        $this->assertSame((int)$patient->id,(int)app(\App\Services\RegisteredClinicalAccess::class)->patient([
            'clinicId'=>(int)$newClinic->id,'doctor'=>$newDoctor,
        ],(int)$patient->id)->id);
        $this->assertSame($before,(array)DB::table('patients')->where('id',$patient->id)->first());
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient->id]);
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$patient->id]);
    }

    public function test_legacy_null_and_zero_workplaces_do_not_create_private_practice_grants(): void
    {
        foreach ([null,0] as $legacyClinicId) {
            $doctorUser = $this->makeAccount('doctors');
            $doctor = Doctor::factory()->create([
                'user_id'=>$doctorUser->id,'clinic_id'=>$legacyClinicId,
                'registration_status'=>null,'appointment_timezone'=>'UTC',
            ]);
            $owner = $this->makeAccount('patients');
            $patient = $this->makeLegacyAttachmentChart($doctor,$owner);
            $before = (array)DB::table('patients')->where('id',$patient->id)->first();
            $this->actingAs($owner)->get(route('patients.attachments.index'))
                ->assertOk()->assertViewHas('hasPatient',true)
                ->assertViewHas('links',fn($rows)=>$rows->isEmpty())
                ->assertViewHas('privateLinks',fn($rows)=>$rows->isEmpty());
            $this->assertLegacyChartNotGranted(0,$doctor,$patient);
            $this->postJson(route('patients.attachments.submit'),[
                'clinic_id'=>0,'doctor_id'=>$doctor->id,'accept_attachment'=>'1',
            ])->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
            $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
            $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$patient->id]);
            $this->assertDatabaseMissing(Requests::TABLE,['patient_id'=>$patient->id]);
            $this->assertSame($before,(array)DB::table('patients')->where('id',$patient->id)->first());
        }
    }
}
