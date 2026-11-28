<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Notifications\StaffRegistrationSubmitted;
use App\Services\PublicRegistrationService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration.recaptcha_secret'=>'fake','registration.recaptcha_hostname'=>'','registration.recaptcha_action'=>'']);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' =>
                static fn (\Illuminate\Http\Client\Request $request) =>
                    Http::response([
                        'success' => $request['response'] === 'test-token',
                    ]),
        ]);
        Notification::fake();
        foreach (['patients','doctors','clinic_admin','laborant','registrar','admins'] as $role) Role::findOrCreate($role,'web');
    }

    private function payload(string $type): array
    {
        return ['request_type'=>$type,'login'=>'test-' . $type,'email'=>$type . '@example.test',
            'password'=>'TestPassword-123','password_confirmation'=>'TestPassword-123','accept_privacy'=>'1','g-recaptcha-response'=>'test-token'];
    }

    private function signed(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify',now()->addMinutes(30),[
            'id'=>$user->id,'hash'=>sha1($user->email),
        ]);
    }

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
    }

    private function administrator(Clinic $clinic): User
    {
        $admin=User::factory()->create();$admin->assignRole('clinic_admin');
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        return $admin;
    }

    public function test_registration_modal_restores_role_and_exposes_only_applicable_fields(): void
    {
        $personal = ['surname', 'name', 'patronym', 'phone'];
        $qualification = ['profession', 'birth_at', 'snils', 'accreditation_number', 'accreditation_valid_until'];
        $cases = [
            'patient' => [],
            'doctor' => [...$personal, ...$qualification, 'clinic_id'],
            'private_doctor' => [...$personal, ...$qualification, 'inn', 'ogrn', 'license_number'],
            'clinic' => $personal,
            'laborant' => [...$personal, 'profession', 'clinic_id', 'laboratory_id'],
            'registrar' => [...$personal, 'clinic_id'],
        ];
        $steps = [
            'patient' => ['role', 'account'],
            'doctor' => ['role', 'personal', 'professional', 'work', 'account'],
            'private_doctor' => ['role', 'personal', 'professional', 'practice', 'account'],
            'clinic' => ['role', 'personal', 'account'],
            'laborant' => ['role', 'personal', 'professional', 'work', 'account'],
            'registrar' => ['role', 'personal', 'work', 'account'],
        ];
        $allFields = array_unique(array_merge(...array_values($cases)));
        request()->setLaravelSession(app('session.store'));
        session()->put('auth_mode', 'register');

        foreach ($cases as $role => $expected) {
            session()->flashInput(['request_type' => $role, 'login' => 'test-login']);
            $html = view('components.authorization-component', [
                'errors' => new \Illuminate\Support\ViewErrorBag(),
            ])->render();
            $document = new \DOMDocument();
            $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $form = $xpath->query('//form[.//*[@data-registration-fields]]')->item(0);
            $this->assertNotNull($form);
            $this->assertSame(route('actions.register'), $form->getAttribute('action'));
            $radios = $xpath->query('.//input[@type="radio" and @name="request_type"]', $form);
            $this->assertCount(count($cases), $radios);
            $this->assertSame($role, $xpath->evaluate('string(.//input[@name="request_type" and @checked]/@value)', $form));
            $this->assertSame('test-login', $xpath->evaluate('string(.//input[@name="login"]/@value)', $form));

            $availableSteps = [];
            foreach ($xpath->query('.//fieldset[@data-reg-step and not(@disabled)]', $form) as $step) {
                $availableSteps[] = $step->getAttribute('data-reg-step');
            }
            $this->assertSame($steps[$role], $availableSteps);
            $this->assertCount(1, $xpath->query('.//button[@data-reg-next and @type="button"]', $form));
            $this->assertCount(1, $xpath->query('.//button[@data-reg-submit and @type="submit"]', $form));

            foreach ($allFields as $field) {
                $controls = $xpath->query(".//*[@name='$field']", $form);
                $this->assertCount(1, $controls, "$role / $field");
                $available = $xpath->evaluate('not(@disabled or ancestor::fieldset[@disabled] or ancestor::*[@hidden])', $controls->item(0));
                $this->assertSame(in_array($field, $expected, true), $available, "$role / $field");
            }
        }
    }

    public function test_patient_is_not_activated_until_email_is_verified(): void
    {
        $this->post(route('actions.register'),$this->payload('patient'))->assertRedirect(route('main.index'))->assertSessionHasNoErrors();
        $user=User::where('email','patient@example.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->hasRole('patients'));
        Notification::assertSentTo($user,VerifyEmail::class);
        $this->assertDatabaseHas('registration_requests',['user_id'=>$user->id,'status'=>'pending','request_type'=>'patient']);
        $this->actingAs($user)->getJson('/api/doctors/search-patients')->assertForbidden();
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertTrue($user->fresh()->hasRole('patients'));
        $this->assertDatabaseHas('registration_requests',['user_id'=>$user->id,'status'=>'approved']);
        $this->assertDatabaseMissing('patients',['user_id'=>$user->id]);
        $this->actingAs($user->fresh())->getJson('/api/doctors/search-patients')->assertForbidden();
    }

    public function test_laborant_confirmation_is_scoped_and_does_not_grant_legacy_access(): void
    {
        $clinic=$this->clinic('Тестовая клиника А');$other=$this->clinic('Тестовая клиника Б');
        $owner=$this->administrator($clinic);$foreign=$this->administrator($other);
        $data=$this->payload('laborant')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000','profession'=>'Лаборант','clinic_id'=>$clinic->id];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $staff=User::where('email','laborant@example.test')->firstOrFail();
        $application=RegistrationRequest::where('user_id',$staff->id)->firstOrFail();
        $this->assertStringNotContainsString('Тестов',json_encode($application->payload,JSON_UNESCAPED_UNICODE));
        $this->actingAs($staff)->get($this->signed($staff))->assertRedirect(route('registration.status'));
        Notification::assertSentTo($owner,StaffRegistrationSubmitted::class);
        Notification::assertNotSentTo($foreign,StaffRegistrationSubmitted::class);
        $decision=['decision'=>'confirm','checked'=>'1'];
        $this->actingAs($foreign)->post(route('registration.review.decide',$application->id),$decision)->assertForbidden();
        $this->actingAs($owner)->post(route('registration.review.decide',$application->id),$decision)->assertRedirect(route('registration.review.index'));
        $this->assertSame('clinic_confirmed',$application->fresh()->status);
        $this->assertFalse($staff->fresh()->hasRole('laborant'));
        $this->assertNull($staff->fresh()->laboratory_clinic_id);
        $this->actingAs($staff->fresh())->getJson('/laboratory')->assertForbidden();
    }

    public function test_fake_captcha_cannot_create_account(): void
    {
        $payload = $this->payload('patient');
        $payload['g-recaptcha-response'] = 'invalid-test-token';

        $this->post(route('actions.register'), $payload)
            ->assertRedirect(route('main.index'))
            ->assertSessionHasErrors('g-recaptcha-response');

        Http::assertSent(
            static fn (\Illuminate\Http\Client\Request $request): bool =>
                $request->url() === 'https://www.google.com/recaptcha/api/siteverify'
                && $request['response'] === 'invalid-test-token'
        );
        $this->assertDatabaseMissing('users',['email'=>'patient@example.test']);
    }

    public function test_private_doctor_checksum_and_no_clinic_assignment(): void
    {
        $data=$this->payload('private_doctor')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000',
            'profession'=>'Психиатрия','birth_at'=>'1990-01-01','snils'=>'112-233-445 95',
            'accreditation_number'=>'TEST-1','accreditation_valid_until'=>today()->addYear()->toDateString()];
        $this->post(route('actions.register'),$data+['clinic_id'=>999999])->assertSessionHasNoErrors();
        $user=User::where('email','private_doctor@example.test')->firstOrFail();
        $application=RegistrationRequest::where('user_id',$user->id)->firstOrFail();
        $this->assertNull($application->clinic_id);
        $this->assertSame('11223344595',PublicRegistrationService::privateFields($application)['snils']);
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $this->assertSame('manual_review',$application->fresh()->status);
        $this->assertFalse($user->fresh()->hasRole('doctors'));
    }

    public function test_clinic_account_can_continue_to_organization_form_only_after_verification(): void
    {
        $data=$this->payload('clinic')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000'];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $user=User::where('email','clinic@example.test')->firstOrFail();
        $this->actingAs($user)->get(route('organizations.create'))->assertRedirect(route('registration.status'));
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $this->assertDatabaseHas('registration_requests',['user_id'=>$user->id,'status'=>'draft','request_type'=>'clinic']);
        $this->assertFalse($user->fresh()->hasRole('clinic_admin'));
    }

    public function test_doctor_requires_platform_and_clinic_confirmation(): void
    {
        $clinic=$this->clinic('Клиника для врача');
        $admin=$this->administrator($clinic);
        $platform=User::factory()->create();$platform->assignRole('admins');
        $data=$this->payload('doctor')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000',
            'clinic_id'=>$clinic->id,'profession'=>'Психиатрия','birth_at'=>'1990-01-01',
            'snils'=>'11223344595','accreditation_number'=>'TEST-2','accreditation_valid_until'=>today()->addYear()->toDateString()];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $user=User::where('email','doctor@example.test')->firstOrFail();
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $application=RegistrationRequest::where('user_id',$user->id)->firstOrFail();
        $decision=['decision'=>'confirm','checked'=>'1'];
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),$decision)->assertForbidden();
        $this->actingAs($platform)->post(route('registration.review.decide',$application->id),$decision)->assertRedirect();
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),$decision)->assertRedirect();
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($user->fresh()->hasRole('doctors'));
        $this->assertDatabaseHas('doctors',['user_id'=>$user->id,'registration_status'=>'approved','clinic_id'=>null]);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$user->fresh()->doctor->id,'clinic_id'=>$clinic->id,'status'=>'active']);
    }

    public function test_registrar_waits_for_own_clinic(): void
    {
        $clinic=$this->clinic('Клиника для регистратора');
        $admin=$this->administrator($clinic);
        $data=$this->payload('registrar')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000','clinic_id'=>$clinic->id];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $user=User::where('email','registrar@example.test')->firstOrFail();
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $application=RegistrationRequest::where('user_id',$user->id)->firstOrFail();
        $this->assertSame('awaiting_clinic',$application->status);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1'])->assertRedirect();
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($user->fresh()->hasRole('registrar'));
        $this->assertDatabaseHas('clinic_user_memberships',['clinic_id'=>$clinic->id,'user_id'=>$user->id,'role'=>'registrar','status'=>'active']);
        $this->actingAs($user->fresh())->get(route('registration.registrar.index'))->assertOk();
    }

    public function test_other_account_cannot_use_signed_email_verification_link(): void
    {
        $this->post(route('actions.register'),$this->payload('patient'))->assertSessionHasNoErrors();
        $applicant=User::where('email','patient@example.test')->firstOrFail();
        $this->actingAs(User::factory()->create())->get($this->signed($applicant))->assertForbidden();
        $this->assertNull($applicant->fresh()->email_verified_at);
    }

    private function staffApplication(Clinic $clinic,string $type): array
    {
        $user=User::factory()->create();
        $a=RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,'request_type'=>$type,'status'=>'awaiting_clinic',
            'payload'=>['private'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['surname'=>'Тестов','name'=>'Сотрудник','phone'=>'+70000000000','profession'=>'Лаборант'],JSON_THROW_ON_ERROR))],'submitted_at'=>now()]);
        return [$user,$a];
    }

    public function test_laboratory_activation_refuses_preexisting_direct_permission(): void
    {
        $clinic=$this->clinic('Лабораторная площадка');$admin=$this->administrator($clinic);
        [$user,$application]=$this->staffApplication($clinic,'laborant');
        $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('test.existing.permission','web'));
        $lab=DB::table('laboratories')->insertGetId(['clinic_id'=>$clinic->id,'name'=>'Лаборатория','status'=>'active','created_by_user_id'=>$admin->id,'created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1','laboratory_id'=>$lab])->assertSessionHasErrors('laboratory_id');
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertDatabaseMissing('laboratory_staff',['user_id'=>$user->id]);
        $this->assertTrue($user->fresh()->hasDirectPermission('test.existing.permission'));
    }

    public function test_registrar_activation_refuses_existing_organization_membership(): void
    {
        $clinic=$this->clinic('Клиника регистратора');$admin=$this->administrator($clinic);
        [$user,$application]=$this->staffApplication($clinic,'registrar');
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Чужая организация','status'=>'active']);
        DB::table('organization_memberships')->insert(['medical_organization_id'=>$org->id,'user_id'=>$user->id,'role'=>'manager','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1'])->assertSessionHasErrors('checked');
        $this->assertSame('awaiting_clinic',$application->fresh()->status);
        $this->assertFalse($user->fresh()->hasRole('registrar'));
        $this->assertDatabaseMissing('clinic_user_memberships',['clinic_id'=>$clinic->id,'user_id'=>$user->id]);
    }

    public function test_staff_registration_and_laboratory_creation_require_license_for_legal_organization_site(): void
    {
        $clinic=$this->clinic('Площадка без лицензии');$admin=$this->administrator($clinic);
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Организация','status'=>'active']);
        $clinic->update(['medical_organization_id'=>$org->id]);
        foreach (['laborant','registrar'] as $type) {
            [$user,$application]=$this->staffApplication($clinic,$type);
            $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1'])->assertSessionHasErrors('clinic_id');
            $this->assertSame('awaiting_clinic',$application->fresh()->status);
            $this->assertFalse($user->fresh()->hasRole($type));
        }
        $this->actingAs($admin)->post(route('registration.review.laboratories.store'),['clinic_id'=>$clinic->id,'name'=>'Новая лаборатория'])->assertSessionHasErrors('clinic_id');
        $this->assertDatabaseMissing('laboratories',['clinic_id'=>$clinic->id]);
    }


    public function test_public_laborant_registration_reaches_only_assigned_workplace_after_email_and_activation(): void
    {
        $clinic=$this->clinic('Полный цикл лаборатории');$admin=$this->administrator($clinic);
        $lab=DB::table('laboratories')->insertGetId(['clinic_id'=>$clinic->id,'name'=>'НазначеннаяЛаборатория','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $data=$this->payload('laborant')+['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000','profession'=>'Лаборант','clinic_id'=>$clinic->id];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $user=User::where('email','laborant@example.test')->firstOrFail();
        $this->actingAs($user)->getJson(route('registration.laboratory.index'))->assertForbidden();
        $this->get($this->signed($user))->assertRedirect(route('registration.status'));
        $application=RegistrationRequest::where('user_id',$user->id)->firstOrFail();
        $this->assertSame('awaiting_clinic',$application->status);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1','laboratory_id'=>$lab])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$application->fresh()->status);
        $this->actingAs($user->fresh())->get(route('registration.laboratory.index'))->assertOk()->assertSee('НазначеннаяЛаборатория');
        $this->getJson(route('registration.registrar.index'))->assertForbidden();
        $this->getJson('/laboratory')->assertForbidden();
    }

    public function test_public_clinic_registration_reaches_existing_settings_entry_after_organization_review(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $data=$this->payload('clinic')+['surname'=>'Тестов','name'=>'Руководитель','phone'=>'+70000000000'];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $owner=User::where('email','clinic@example.test')->firstOrFail();
        $this->actingAs($owner)->get($this->signed($owner))->assertRedirect(route('registration.status'));
        $this->actingAs($owner->fresh())->get(route('organizations.create'))->assertOk()->assertSee('Регистрация клиники')->assertSee('license_document');
        $this->getJson(route('doctors.settings.index'))->assertForbidden();
        $payload=[
            'organization_type'=>'legal_entity','name'=>'ООО Сквозная проверка','short_name'=>'Проверка',
            'inn'=>'7701234560','ogrn'=>'1027700132195','kpp'=>'770101001',
            'legal_address'=>'г. Томск, ул. Примерная, д. 1','contact_phone'=>'+73822000000','contact_email'=>'office@example.test',
            'license_number'=>'TEST-E2E-CLINIC','license_registry_number'=>'Л041-01137-77/00345678',
            'license_issuer'=>'Тестовый орган','license_issued_at'=>'2024-01-15','license_valid_until'=>null,
            'activity_address'=>'г. Томск, ул. Примерная, д. 1','activity_types'=>"Психиатрия\nПсихотерапия",
            'license_document'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('medical-license.pdf',"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"),
            'clinic_name'=>'Сквозная клиника','clinic_city'=>'Томск','clinic_address'=>'г. Томск, ул. Примерная, д. 1',
            'clinic_phone'=>'+73822000001','clinic_description'=>'Тестовая площадка',
        ];
        $this->post(route('organizations.store'),$payload)->assertRedirect(route('registration.status'))->assertSessionHasNoErrors();
        $org=\App\Models\MedicalOrganization::query()->where('created_by_user_id',$owner->id)->firstOrFail();
        $application=RegistrationRequest::query()->where('user_id',$owner->id)->firstOrFail();
        $this->assertSame('manual_review',$application->status);
        $this->assertFalse($owner->fresh()->hasRole('clinic_admin'));
        $platform=User::factory()->create();$platform->assignRole('admins');
        // Use the same service as the existing platform approval interface.
        app(\App\Services\MedicalOrganizationReviewService::class)->approve($org,$platform);
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($owner->fresh()->hasRole('clinic_admin'));
        $clinicId=(int)$application->fresh()->clinic_id;
        $this->assertDatabaseHas('clinic_user_memberships',['clinic_id'=>$clinicId,'user_id'=>$owner->id,'role'=>'clinic_admin','status'=>'active']);
        $this->assertFalse($owner->fresh()->hasRole('doctors'));
        $this->assertDatabaseMissing('doctors',['user_id'=>$owner->id]);
        $settings=route('doctors.settings.index',['clinic_id'=>$clinicId]);
        $this->actingAs($owner->fresh())->get(route('registration.status'))->assertOk()->assertSee('Настройки клиники')->assertDontSee('Мои организации');
        $this->get(route('organizations.show',$org))->assertRedirect($settings);
        $this->get(route('organizations.index'))->assertRedirect($settings);
        $this->assertSame($clinicId,app(\App\Services\ClinicSettingsEntry::class)->clinicId($owner->fresh()));
        $this->withoutVite();
        $this->get($settings)
            ->assertOk()
            ->assertViewHas('clinic', fn (Clinic $clinic) => (int) $clinic->id === $clinicId)
            ->assertSee('id="clinicSettingsForm"', false);
        $foreign=$this->clinic('Чужая клиника');
        $this->getJson(route('doctors.settings.index',['clinic_id'=>$foreign->id]))->assertForbidden();
        DB::table('clinic_user_memberships')->where('user_id',$owner->id)->where('clinic_id',$clinicId)->update(['status'=>'suspended']);
        $this->actingAs($owner->fresh())->getJson(route('doctors.settings.index'))->assertForbidden();
        $this->getJson(route('organizations.show',$org))->assertForbidden();
    }

    public function test_public_private_doctor_registration_reaches_independent_workspace_without_real_clinic(): void
    {
        DB::table('clinics')->updateOrInsert(['id'=>0],['name'=>'Частная практика','address'=>'Системный контекст','clinic_type'=>'outpatient',
            'registration_status'=>'active','system_code'=>'private_practice','medical_organization_id'=>null,'created_at'=>now(),'updated_at'=>now()]);
        $data=$this->payload('private_doctor')+['surname'=>'Тестов','name'=>'Доктор','phone'=>'+70000000000',
            'profession'=>'Психиатрия','birth_at'=>'1990-01-01','snils'=>'11223344595','accreditation_number'=>'E2E-PRIVATE',
            'accreditation_valid_until'=>today()->addYear()->toDateString()];
        $this->post(route('actions.register'),$data)->assertSessionHasNoErrors();
        $user=User::where('email','private_doctor@example.test')->firstOrFail();
        $this->actingAs($user)->get($this->signed($user))->assertRedirect(route('registration.status'));
        $application=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail();
        $this->assertSame('manual_review',$application->status);
        $this->actingAs($user->fresh())->post(route('registration.private.details'),['inn'=>'123456789047','ogrn'=>'326770000000016','license_number'=>'TEST-E2E-PRIVATE',
            'license_valid_until'=>today()->addYear()->toDateString(),'practice_address'=>'Тестовый адрес приёма','practice_timezone'=>'Asia/Tomsk'])->assertRedirect()->assertSessionHasNoErrors();
        $application->refresh();
        $platform=User::factory()->create();$platform->assignRole('admins');
        $this->actingAs($platform)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1',
            'review_version'=>\App\Services\PrivatePracticeRegistration::reviewVersion($application)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$application->fresh()->status);
        $doctor=$user->fresh()->doctor;
        $this->assertNotNull($doctor);
        $this->assertNull($doctor->clinic_id);
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>0,'doctor_id'=>$doctor->id,'status'=>'active']);
        $this->actingAs($user->fresh())->get(route('registration.private.index'))->assertOk()->assertSee('Моё расписание');
        $this->getJson(route('registration.registrar.index'))->assertForbidden();
        $this->getJson(route('registration.laboratory.index'))->assertForbidden();
    }
    public function test_clinic_settings_entry_requires_role_and_direct_active_membership(): void
    {
        $clinic=$this->clinic('Настройки клиники А');
        $user=$this->administrator($clinic);
        $entry=app(\App\Services\ClinicSettingsEntry::class);
        $this->assertSame((int)$clinic->id,$entry->clinicId($user->fresh()));
        $user->removeRole('clinic_admin');
        $this->assertNull($entry->clinicId($user->fresh()));
        $this->actingAs($user->fresh())->getJson(route('doctors.settings.index'))->assertForbidden();
        $user->assignRole('admins');
        $this->assertNull($entry->clinicId($user->fresh()));
        $this->actingAs($user->fresh())->getJson(route('doctors.settings.index'))->assertForbidden();
        $unbound=User::factory()->create();$unbound->assignRole('clinic_admin');
        $this->assertNull($entry->clinicId($unbound));
        $this->actingAs($unbound)->getJson(route('doctors.settings.index'))->assertForbidden();
    }

    private function clinicSettingsForm(Clinic $clinic): array
    {
        $hours = array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            ['enabled' => '0', 'from' => null, 'to' => null]
        );
        $hours['mon'] = ['enabled' => '1', 'from' => '09:00', 'to' => '18:00'];

        return [
            'clinic_id' => (string) $clinic->id,
            'name' => $clinic->name,
            'address' => 'г. Томск, ул. Тестовая, 1',
            'address_confirmed' => '1',
            'city' => 'Томск',
            'latitude' => '56.484',
            'longitude' => '84.948',
            'phones' => [['phone' => '+73822000001', 'label' => 'Регистратура']],
            'services' => ['in_person'],
            'working_hours' => $hours,
        ];
    }

    public function test_clinic_administrator_without_doctor_profile_saves_general_settings(): void
    {
        $clinic = $this->clinic('Клиника для проверки настроек');
        $other = $this->clinic('Другая площадка');
        $admin = $this->administrator($clinic);
        $url = route('doctors.settings.index', ['clinic_id' => $clinic->id]);
        $save = route('doctors.settings.index.update', ['clinic_id' => $clinic->id]);
        $form = $this->clinicSettingsForm($clinic);
        $form['name'] = 'Обновлённое название клиники';
        $other->workSchedules()->updateOrCreate(['day_number' => 2], [
            'enabled' => true, 'start_time' => '11:00', 'end_time' => '14:00',
        ]);

        $this->withoutVite();
        $this->actingAs($admin)->post($save, $form)
            ->assertSessionHasNoErrors()
            ->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee($form['name']);
        $this->assertDatabaseHas('clinics', ['id' => $clinic->id, 'name' => $form['name']]);
        $this->assertDatabaseHas('clinics', ['id' => $other->id, 'name' => $other->name]);
        $this->assertDatabaseMissing('doctors', ['user_id' => $admin->id]);
        $this->assertFalse($admin->fresh()->hasRole('doctors'));

        $this->assertCount(7, $clinic->workSchedules()->get());
        $this->assertDatabaseHas('clinic_work_shedules', [
            'clinic_id' => $clinic->id, 'day_number' => 1, 'enabled' => true,
            'start_time' => '09:00', 'end_time' => '18:00',
        ]);
        $this->assertDatabaseHas('clinic_work_shedules', [
            'clinic_id' => $clinic->id, 'day_number' => 2, 'enabled' => false,
            'start_time' => '08:00', 'end_time' => '20:00',
        ]);
        $this->assertDatabaseHas('clinic_work_shedules', [
            'clinic_id' => $other->id, 'day_number' => 2, 'enabled' => true,
            'start_time' => '11:00', 'end_time' => '14:00',
        ]);

        $form['working_hours']['tue'] = ['enabled' => '1', 'from' => '10:15', 'to' => '16:45'];
        $this->post($save, $form)->assertSessionHasNoErrors()->assertRedirect($url);
        $form['working_hours']['tue'] = ['enabled' => '0', 'from' => null, 'to' => null];
        $this->post($save, $form)->assertSessionHasNoErrors()->assertRedirect($url);
        $this->assertDatabaseHas('clinic_work_shedules', [
            'clinic_id' => $clinic->id, 'day_number' => 2, 'enabled' => false,
            'start_time' => '10:15', 'end_time' => '16:45',
        ]);
        $this->assertCount(7, $clinic->workSchedules()->get());

        $form['clinic_type'] = Clinic::TYPE_INPATIENT;
        $this->postJson($save, $form)->assertUnprocessable()->assertJsonValidationErrors('clinic_type');
        $this->assertSame(Clinic::TYPE_OUTPATIENT, $clinic->fresh()->clinic_type);
    }

    public function test_inpatient_admin_saves_round_the_clock_visiting_hours_without_outpatient_inputs(): void
    {
        $clinic = Clinic::query()->create([
            'name' => 'Стационар для проверки посещений',
            'address' => 'Тестовый адрес',
            'clinic_type' => Clinic::TYPE_INPATIENT,
            'inpatient_mode' => Clinic::INPATIENT_MODE_DAY,
            'registration_status' => 'active',
            'services' => ['telemedicine'],
        ]);
        $admin = $this->administrator($clinic);
        $url = route('doctors.settings.index', ['clinic_id' => $clinic->id]);

        $this->withoutVite();
        $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertViewHas('settingsIsInpatient', true)
            ->assertSee('name="inpatient_mode"', false);

        $form = $this->clinicSettingsForm($clinic);
        $visiting = array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            ['enabled' => '0', 'from' => null, 'to' => null]
        );
        $visiting['mon'] = ['enabled' => '1', 'from' => '17:00', 'to' => '18:30'];
        unset($form['services'], $form['working_hours']);
        $form['inpatient_mode'] = Clinic::INPATIENT_MODE_ROUND_THE_CLOCK;
        $form['inpatient_visiting_hours'] = $visiting;
        $this->post(route('doctors.settings.index.update', ['clinic_id' => $clinic->id]), $form)
            ->assertSessionHasNoErrors()
            ->assertRedirect($url);

        $saved = $clinic->fresh();
        $this->assertSame(Clinic::INPATIENT_MODE_ROUND_THE_CLOCK, $saved->inpatient_mode);
        $this->assertSame('17:00', $saved->inpatient_visiting_hours['mon']['from']);
        $this->assertSame('18:30', $saved->inpatient_visiting_hours['mon']['to']);
        $this->assertSame(['telemedicine'], $saved->services);
    }

    public function test_approved_public_doctor_can_open_settings_while_separately_authorized_as_clinic_admin(): void
    {
        $clinic = $this->clinic('Клиника публично зарегистрированного врача');
        $user = $this->administrator($clinic);
        $user->assignRole('doctors');
        Doctor::factory()->create([
            'user_id' => $user->id,
            'registration_status' => 'approved',
            'clinic_id' => null,
        ]);
        RegistrationRequest::query()->create([
            'user_id' => $user->id,
            'clinic_id' => $clinic->id,
            'request_type' => 'doctor',
            'status' => 'approved',
            'payload' => [],
            'submitted_at' => now(),
        ]);
        $url = route('doctors.settings.index', ['clinic_id' => $clinic->id]);

        $this->withoutVite();
        $this->actingAs($user->fresh())->get($url)
            ->assertOk()
            ->assertViewHas('clinic', fn (Clinic $shown) => $shown->is($clinic))
            ->assertSee('id="clinicSettingsForm"', false);

        $user->removeRole('clinic_admin');
        $this->actingAs($user->fresh())->getJson($url)->assertForbidden();
        $this->postJson(route('doctors.settings.index.update'), $this->clinicSettingsForm($clinic))
            ->assertForbidden();
    }

    public function test_clinic_settings_write_checks_the_target_and_current_membership(): void
    {
        $clinic = $this->clinic('Основная клиника');
        $other = $this->clinic('Соседняя клиника');
        $admin = $this->administrator($clinic);
        $save = route('doctors.settings.index.update', ['clinic_id' => $clinic->id]);
        $form = $this->clinicSettingsForm($clinic);
        $form['name'] = 'Изменённое название';

        $this->actingAs($admin)->postJson($save, array_replace($form, ['clinic_id' => $other->id]))
            ->assertForbidden();
        $this->postJson(route('doctors.settings.index.update', ['clinic_id' => $other->id]), $form)
            ->assertForbidden();

        DB::table('clinic_user_memberships')
            ->where('user_id', $admin->id)
            ->where('clinic_id', $clinic->id)
            ->update(['status' => 'suspended']);
        $this->getJson(route('doctors.settings.index', ['clinic_id' => $clinic->id]))->assertForbidden();
        $this->postJson($save, $form)->assertForbidden();

        $this->assertSame($clinic->name, $clinic->fresh()->name);
        $this->assertSame($other->name, $other->fresh()->name);
    }

    public function test_employee_edits_require_the_clinic_headmaster_with_settings_access(): void
    {
        $clinic = $this->clinic('Клиника с сотрудниками');
        $admin = $this->administrator($clinic);
        $employee = Doctor::factory()->create([
            'clinic_id' => $clinic->id,
            'profession' => 'Врач',
            'user_id' => User::factory()->create()->id,
        ]);
        $modal = route('doctors.settings.employees.update', ['clinic_id' => $clinic->id]);
        $edit = [
            'doctor_id' => $employee->id,
            'position' => 'Медицинский психолог',
            'employment_status' => 'active',
        ];

        $this->withoutVite();
        $this->actingAs($admin)->get(route('doctors.settings.index', ['clinic_id' => $clinic->id]))
            ->assertOk()
            ->assertSee('id="clinicSettingsForm"', false)
            ->assertDontSee('name="employees[0][id]"', false);
        $this->postJson($modal, $edit)->assertForbidden();
        $form = $this->clinicSettingsForm($clinic);
        $form['name'] = 'Редактирование сотрудников';
        $form['employees'] = [[
            'id' => $employee->id,
            'name' => 'Иван',
            'surname' => 'Тестов',
            'position' => $edit['position'],
            'employment_status' => 'active',
        ]];
        $this->postJson(route('doctors.settings.index.update'), $form)->assertForbidden();
        $this->assertSame('Врач', $employee->fresh()->profession);
        $this->assertSame($clinic->name, $clinic->fresh()->name);

        $head = $this->administrator($clinic);
        $head->assignRole('doctors');
        $doctor = Doctor::factory()->create(['user_id' => $head->id, 'clinic_id' => $clinic->id]);
        $clinic->forceFill(['headmaster_id' => $doctor->id])->save();

        $this->actingAs($head->fresh())->post($modal, $edit)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('doctors.settings.index', ['clinic_id' => $clinic->id]));
        $this->assertSame($edit['position'], $employee->fresh()->profession);
    }

    public function test_organization_compatibility_link_cannot_select_another_organization(): void
    {
        $first=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Первая','status'=>'active']);
        $second=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Вторая','status'=>'active']);
        $clinic=$this->clinic('Площадка первой');$clinic->forceFill(['medical_organization_id'=>$first->id])->save();
        $other=$this->clinic('Площадка второй');$other->forceFill(['medical_organization_id'=>$second->id])->save();
        $user=$this->administrator($clinic);
        DB::table('organization_memberships')->insert(['medical_organization_id'=>$second->id,'user_id'=>$user->id,'role'=>'manager','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($user)->get(route('organizations.show',$first))->assertRedirect(route('doctors.settings.index',['clinic_id'=>$clinic->id]));
        $this->getJson(route('organizations.show',$second))->assertForbidden();
        $this->getJson(route('doctors.settings.index',['clinic_id'=>$other->id]))->assertForbidden();
    }

}
