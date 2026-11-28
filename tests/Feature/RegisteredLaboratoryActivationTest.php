<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\RegisteredLaboratoryAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredLaboratoryActivationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $suffix): array
    {
        $clinic = Clinic::query()->create(['name'=>'Клиника '.$suffix,'address'=>'Тестовый адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $lab = DB::table('laboratories')->insertGetId(['clinic_id'=>$clinic->id,'name'=>'Лаборатория '.$suffix,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        return [$clinic,$admin,$lab];
    }

    public function test_activation_is_scoped_and_revocation_closes_workspace(): void
    {
        [$clinic,$admin,$lab] = $this->fixture('А');
        [$other,$foreign,$foreignLab] = $this->fixture('Б');
        $user = User::factory()->create();
        $app = RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,'request_type'=>'laborant','status'=>'awaiting_clinic',
            'payload'=>['private'=>Crypt::encryptString(json_encode(['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000','profession'=>'Лаборант'],JSON_THROW_ON_ERROR)), 'laboratory_id'=>null], 'submitted_at'=>now()]);
        $form = ['decision'=>'confirm','checked'=>'1','laboratory_id'=>$lab];
        $this->actingAs($foreign)->post(route('registration.review.decide',$app->id),$form)->assertForbidden();
        $this->actingAs($admin)->post(route('registration.review.decide',$app->id),array_replace($form,['laboratory_id'=>$foreignLab]))->assertSessionHasErrors('laboratory_id');
        $this->assertSame('awaiting_clinic',$app->fresh()->status);
        $this->assertFalse($user->fresh()->hasRole('laborant'));
        $this->actingAs($admin)->post(route('registration.review.decide',$app->id),$form)->assertRedirect(route('registration.review.index'))->assertSessionHasNoErrors();
        $this->assertSame('approved',$app->fresh()->status);
        $this->assertTrue($user->fresh()->hasRole('laborant'));
        $this->assertNull($user->fresh()->laboratory_clinic_id);
        $staffId = DB::table('laboratory_staff')->where('user_id',$user->id)->value('id');
        $this->assertDatabaseHas('laboratory_staff_memberships',['laboratory_staff_id'=>$staffId,'laboratory_id'=>$lab,'status'=>'active']);
        $this->assertSame([(int)$lab],app(RegisteredLaboratoryAccess::class)->ids($user->fresh()));
        $this->actingAs($admin)->post(route('registration.review.decide',$app->id),$form)->assertStatus(409);
        $this->actingAs($user->fresh())->get(route('registration.laboratory.index'))->assertOk();
        $this->getJson('/laboratory')->assertForbidden();
        $this->getJson('/api/doctors/search-patients')->assertForbidden();
        DB::table('laboratory_staff_memberships')->where('laboratory_staff_id',$staffId)->update(['status'=>'suspended','is_primary'=>false]);
        $this->getJson(route('registration.laboratory.index'))->assertForbidden();
    }

    public function test_admin_can_create_laboratory_only_in_own_clinic(): void
    {
        [$clinic,$admin,$lab] = $this->fixture('А');
        [$other,$foreign,$foreignLab] = $this->fixture('Б');
        $this->actingAs($admin)->post(route('registration.review.laboratories.store'),['clinic_id'=>$other->id,'name'=>'Новая'])->assertForbidden();
        $this->post(route('registration.review.laboratories.store'),['clinic_id'=>$clinic->id,'name'=>'Новая'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('laboratories',['clinic_id'=>$clinic->id,'name'=>'Новая']);
    }

    private function activatedStaff(Clinic $clinic, User $admin, int $lab): User
    {
        $user=User::factory()->create();
        $application=RegistrationRequest::query()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,'request_type'=>'laborant','status'=>'awaiting_clinic',
            'payload'=>['private'=>Crypt::encryptString(json_encode(['surname'=>'Тестов','name'=>'Тест','phone'=>'+70000000000','profession'=>'Лаборант'],JSON_THROW_ON_ERROR)), 'laboratory_id'=>null], 'submitted_at'=>now()]);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1','laboratory_id'=>$lab])->assertRedirect()->assertSessionHasNoErrors();
        return $user->fresh();
    }

    public function test_extra_laboratory_membership_does_not_extend_original_approval(): void
    {
        [$clinic,$admin,$lab]=$this->fixture('A');
        [$other,$foreign,$foreignLab]=$this->fixture('B');
        $user=$this->activatedStaff($clinic,$admin,$lab);
        $staff=DB::table('laboratory_staff')->where('user_id',$user->id)->value('id');
        DB::table('laboratory_staff_memberships')->insert(['laboratory_staff_id'=>$staff,'laboratory_id'=>$foreignLab,'status'=>'active',
            'source'=>'self_request','granted_by_user_id'=>$foreign->id,'accepted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->assertSame([(int)$lab],app(RegisteredLaboratoryAccess::class)->ids($user));
        $this->actingAs($user)->get(route('registration.laboratory.index'))->assertOk()->assertSee('Лаборатория A')->assertDontSee('Лаборатория B');
        DB::table('laboratory_staff_memberships')->where('laboratory_id',$lab)->where('laboratory_staff_id',$staff)->update(['status'=>'suspended','is_primary'=>false]);
        $this->assertSame([],app(RegisteredLaboratoryAccess::class)->ids($user));
        $this->getJson(route('registration.laboratory.index'))->assertForbidden();
    }

    public function test_live_account_and_exact_membership_required_even_for_stale_user_object(): void
    {
        [$clinic,$admin,$lab]=$this->fixture('C');
        $user=$this->activatedStaff($clinic,$admin,$lab);
        $application=RegistrationRequest::query()->where('user_id',$user->id)->firstOrFail();
        $activation=$application->payload['activation'];
        $this->assertGreaterThan(0,(int)$activation['membership_id']);
        $this->assertGreaterThan(0,(int)$activation['staff_id']);
        $access=app(RegisteredLaboratoryAccess::class);
        DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>null]);
        $this->assertSame([],$access->ids($user));
        DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>now()]);
        $this->assertSame([(int)$lab],$access->ids($user));
        $old=DB::table('laboratory_staff_memberships')->where('id',$activation['membership_id'])->first();
        DB::table('laboratory_staff_memberships')->where('id',$old->id)->update(['status'=>'ended','is_primary'=>false]);
        DB::table('laboratory_staff_memberships')->insert(['laboratory_staff_id'=>$activation['staff_id'],'laboratory_id'=>$lab,
            'status'=>'active','source'=>'self_request','granted_by_user_id'=>$admin->id,'accepted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->assertSame([],$access->ids($user));
    }

    public function test_laboratory_workspace_rechecks_legal_site_and_rejects_mixed_roles(): void
    {
        [$clinic,$admin,$lab]=$this->fixture('D');
        $user=$this->activatedStaff($clinic,$admin,$lab);
        $this->actingAs($user)->get(route('registration.laboratory.index'))->assertOk()->assertHeader('Referrer-Policy','no-referrer');
        $user->assignRole(Role::findOrCreate('admins','web'));
        $this->getJson(route('registration.laboratory.index'))->assertForbidden();
        $user->removeRole('admins');
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Без лицензии','status'=>'active']);
        $clinic->update(['medical_organization_id'=>$org->id]);
        $this->getJson(route('registration.laboratory.index'))->assertForbidden();
        $this->assertSame([],app(RegisteredLaboratoryAccess::class)->ids($user));
    }

    public function test_debug_exception_does_not_disclose_laboratory_result_or_stack(): void
    {
        [$clinic,$admin,$lab]=$this->fixture('E');
        $user=$this->activatedStaff($clinic,$admin,$lab);
        config(['app.debug'=>true]);
        \Illuminate\Support\Facades\Route::middleware('web')->get('/registration/laboratory/__test_failure',function () {
            throw new \RuntimeException('SECRET_LAB_RESULT_78231');
        })->name('registration.laboratory.test-failure');
        $this->actingAs($user)->get('/registration/laboratory/__test_failure')->assertStatus(500)
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee('SECRET_LAB_RESULT_78231')->assertDontSee('Ignition');
        // Validation keys and errors may be kept, but actual result values must not be flashed.
        $response=app(\App\Http\Middleware\ProtectRegisteredStaffWorkspace::class);
        $request=\Illuminate\Http\Request::create('/registration/laboratory/123','PUT',['results'=>['123'=>'SECRET_LAB_RESULT_78231']]);
        $request->headers->set('Accept','application/json');
        $result=$response::renderException(\Illuminate\Validation\ValidationException::withMessages(['results.123'=>'SECRET_LAB_RESULT_78231']),$request);
        $this->assertSame(422,$result->getStatusCode());
        $this->assertStringNotContainsString('SECRET_LAB_RESULT_78231',$result->getContent());
        $this->assertArrayHasKey('results',json_decode($result->getContent(),true)['errors']);
    }
}
