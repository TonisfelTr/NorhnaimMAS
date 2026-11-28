<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\PatientIdentityReviewAccess;
use App\Services\PatientIdentityReviewGrantManagement as Grants;
use App\Services\PatientLinkingService;
use App\Services\PatientProfileChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientIdentityReviewGrantManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['patient_identity_review.enabled'=>true,'patient_identity_review.management_enabled'=>true,'app.debug'=>false]);
        Mail::fake();
    }

    private function grantAccount(string ...$roles): User
    {
        $user = User::factory()->create(['email_verified_at'=>now()]);
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role,'web'));
        return $user;
    }

    private function grantClinic(): Clinic
    {
        return Clinic::query()->create(['name'=>'Synthetic scope','address'=>'Synthetic address',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC']);
    }

    private function grantMembership(User $user, Clinic $clinic): void
    {
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$user->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
    }

    private function grantFixture(): array
    {
        $admin = $this->grantAccount('admins');
        $staff = $this->grantAccount('clinic_admin');
        $clinic = $this->grantClinic();
        $this->grantMembership($staff,$clinic);
        return [$admin,$staff,$clinic];
    }

    private function grantsService(): Grants { return app(Grants::class); }

    private function assertGrantDenied(int $status, callable $call): void
    {
        try { $call(); $this->fail('Expected HTTP '.$status); }
        catch (HttpExceptionInterface $error) { $this->assertSame($status,$error->getStatusCode()); }
    }

    private function issueGrant(User $admin, User $staff, Clinic $clinic, int $version = 0): int
    {
        $this->grantsService()->decide($admin,$staff->id,$clinic->id,'administration',$version,'grant','appointment',true);
        return (int) Grants::latest($staff->id,$clinic->id,'administration')->id;
    }

    private function revokeGrant(User $admin, User $staff, Clinic $clinic, int $version): int
    {
        $this->grantsService()->decide($admin,$staff->id,$clinic->id,'administration',$version,'revoke','withdrawal',true);
        return (int) Grants::latest($staff->id,$clinic->id,'administration')->id;
    }

    private function grantScope(User $user, Clinic $clinic): array
    {
        return DB::transaction(fn()=>app(PatientIdentityReviewAccess::class)->context($user,$clinic->id,'administration'));
    }

    private function grantPatientFixture(Clinic $clinic, bool $linked): array
    {
        $owner = $this->grantAccount('patients');
        $doctorUser = $this->grantAccount('doctors');
        $doctor = Doctor::factory()->create(['user_id'=>$doctorUser->id,'clinic_id'=>$clinic->id,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        $id = DB::table('patients')->insertGetId(['surname'=>'Scopedtest','name'=>'Patient',
            'birth_at'=>'1990-01-01','gender'=>'M','snils'=>'11223344595','email'=>$linked?'old@example.test':null,
            'phone'=>'+70000000001','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'user_id'=>$linked?$owner->id:null,
            'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->updateOrInsert(['patient_id'=>$id,'clinic_id'=>$clinic->id], [
            'doctor_id'=>$doctor->id,'is_active'=>true,'is_primary'=>true,'attached_at'=>now(),
            'detached_at'=>null,'created_at'=>now(),'updated_at'=>now(),
        ]);
        return [$owner,Patient::query()->without('doctor')->findOrFail($id)];
    }

    public function test_management_is_independent_and_disabled_by_default(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        $this->assertFalse((require config_path('patient_identity_review.php'))['management_enabled']);
        config(['patient_identity_review.management_enabled'=>false]);
        $this->actingAs($admin)->get(route('registration.identity-review-permissions.index'))->assertNotFound();
        $this->assertGrantDenied(404,fn()=>$this->issueGrant($admin,$staff,$clinic));
        config(['patient_identity_review.management_enabled'=>true,'patient_identity_review.enabled'=>false]);
        $version=$this->issueGrant($admin,$staff,$clinic);
        $this->assertGreaterThan(0,$version);
        $this->assertGrantDenied(404,fn()=>$this->grantScope($staff,$clinic));
        $this->assertDatabaseCount(Grants::TABLE,1);
    }

    public function test_exact_clinic_grant_is_required_in_addition_to_direct_permission(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        $other=$this->grantClinic();
        $this->grantMembership($staff,$other);
        $staff->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION,'web'));
        $this->assertGrantDenied(403,fn()=>$this->grantScope($staff,$clinic));
        $id=$this->issueGrant($admin,$staff,$clinic);
        $this->assertSame($id,$this->grantScope($staff,$clinic)['grantId']);
        $this->assertGrantDenied(403,fn()=>$this->grantScope($staff,$other));
        $scopes=app(PatientIdentityReviewAccess::class)->portalScopes($staff);
        $this->assertSame([(int)$clinic->id],array_column($scopes,'clinic_id'));
        $staff->revokePermissionTo(PatientIdentityReviewAccess::PERMISSION);
        $this->assertGrantDenied(403,fn()=>$this->grantScope($staff,$clinic));
        $this->assertDatabaseHas(Grants::TABLE,['id'=>$id,'subject_user_id'=>$staff->id,'actor_user_id'=>$admin->id,
            'clinic_id'=>$clinic->id,'target'=>'administration','action'=>'grant','reason_code'=>'appointment']);
    }

    public function test_only_verified_platform_admin_may_manage_and_never_grants_self(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        $delegated=$this->grantAccount('clinic_admin');
        $delegated->givePermissionTo(Permission::findOrCreate('adminpanel_see','web'));
        $unverified=$this->grantAccount('admins');
        $unverified->forceFill(['email_verified_at'=>null])->save();
        $public=$this->grantAccount('admins');
        RegistrationRequest::query()->create(['user_id'=>$public->id,'request_type'=>'patient','status'=>'approved','payload'=>[],'submitted_at'=>now()]);
        foreach ([$staff,$delegated,$unverified,$public] as $actor) {
            $this->assertGrantDenied(403,fn()=>$this->issueGrant($actor,$staff,$clinic));
        }
        $this->assertGrantDenied(403,fn()=>$this->issueGrant($admin,$admin,$clinic));
        $dual=$this->grantAccount('clinic_admin','admins');
        $this->grantMembership($dual,$clinic);
        $this->assertGrantDenied(403,fn()=>$this->issueGrant($admin,$dual,$clinic));
        $this->assertDatabaseCount(Grants::TABLE,0);
    }

    public function test_grant_rechecks_membership_target_and_attestation_and_rejects_stale_form(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        $foreign=$this->grantClinic();
        $this->assertGrantDenied(403,fn()=>$this->issueGrant($admin,$staff,$foreign));
        $this->assertGrantDenied(403,fn()=>$this->grantsService()->decide($admin,$staff->id,$clinic->id,'doctor',0,'grant','appointment',true));
        $this->assertGrantDenied(422,fn()=>$this->grantsService()->decide($admin,$staff->id,$clinic->id,'administration',0,'grant','appointment',false));
        $id=$this->issueGrant($admin,$staff,$clinic);
        $this->assertGrantDenied(409,fn()=>$this->issueGrant($admin,$staff,$clinic));
        $this->assertGrantDenied(409,fn()=>$this->issueGrant($admin,$staff,$clinic,$id));
        $this->assertGrantDenied(409,fn()=>$this->revokeGrant($admin,$staff,$clinic,0));
        $this->assertDatabaseCount(Grants::TABLE,1);
    }

    public function test_revoke_preserves_other_scope_and_can_revoke_suspended_staff(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        $other=$this->grantClinic();
        $this->grantMembership($staff,$other);
        $id=$this->issueGrant($admin,$staff,$clinic);
        $otherId=$this->issueGrant($admin,$staff,$other);
        DB::table('clinic_user_memberships')->where('user_id',$staff->id)->where('clinic_id',$clinic->id)->update(['status'=>'suspended']);
        $state=$this->grantsService()->inspect($admin,$staff->id,$clinic->id,'administration');
        $this->assertTrue($state['active']);
        $this->assertFalse($state['eligible']);
        $revoked=$this->revokeGrant($admin,$staff,$clinic,$id);
        DB::table('clinic_user_memberships')->where('user_id',$staff->id)->where('clinic_id',$clinic->id)->update(['status'=>'active']);
        $this->assertGrantDenied(403,fn()=>$this->grantScope($staff,$clinic));
        $this->assertSame($otherId,$this->grantScope($staff,$other)['grantId']);
        $this->revokeGrant($admin,$staff,$other,$otherId);
        $this->assertFalse($staff->fresh()->hasDirectPermission(PatientIdentityReviewAccess::PERMISSION));
        $this->assertDatabaseCount(Grants::TABLE,4);
        $this->assertDatabaseHas(Grants::TABLE,['id'=>$revoked,'action'=>'revoke','reason_code'=>'withdrawal']);
    }

    public function test_regrant_requires_fresh_profile_preview_and_keeps_medical_data_unchanged_until_decision(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        [$owner,$patient]=$this->grantPatientFixture($clinic,true);
        $id=$this->issueGrant($admin,$staff,$clinic);
        $service=app(PatientProfileChangeService::class);
        $request=$service->submit($owner,$patient,['review_target'=>'administration','review_clinic_id'=>$clinic->id,'phone'=>'+70000000002','reason'=>'Synthetic correction']);
        $old=$service->previewScoped($staff,$clinic->id,'administration',$request->id);
        $revoked=$this->revokeGrant($admin,$staff,$clinic,$id);
        $this->assertGrantDenied(403,fn()=>$service->decideScoped($staff,$clinic->id,'administration',$request->id,$old['version'],'approve',true,''));
        $this->issueGrant($admin,$staff,$clinic,$revoked);
        $this->assertGrantDenied(409,fn()=>$service->decideScoped($staff,$clinic->id,'administration',$request->id,$old['version'],'approve',true,''));
        $this->assertDatabaseHas('patients',['id'=>$patient->id,'phone'=>'+70000000001']);
        $new=$service->previewScoped($staff,$clinic->id,'administration',$request->id);
        $this->assertNotSame($old['version'],$new['version']);
        $service->decideScoped($staff,$clinic->id,'administration',$request->id,$new['version'],'approve',true,'');
        $this->assertDatabaseHas('patients',['id'=>$patient->id,'phone'=>'+70000000002']);
    }

    public function test_regrant_requires_fresh_link_preview_even_if_patient_code_still_valid(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        [$owner,$patient]=$this->grantPatientFixture($clinic,false);
        $id=$this->issueGrant($admin,$staff,$clinic);
        $service=app(PatientLinkingService::class);
        $request=$service->submit($owner,['surname'=>'Scopedtest','name'=>'Patient','birth_at'=>'1990-01-01',
            'gender'=>'M','snils'=>'11223344595','email'=>'submitted@example.test']);
        $code=$service->startScopedReview($owner,$request->id,$clinic->id,'administration');
        $old=$service->previewScopedReview($staff,$clinic->id,'administration',$request->id,$code);
        $revoked=$this->revokeGrant($admin,$staff,$clinic,$id);
        $this->assertGrantDenied(403,fn()=>$service->previewScopedReview($staff,$clinic->id,'administration',$request->id,$code));
        $this->issueGrant($admin,$staff,$clinic,$revoked);
        $identifier=['kind'=>'snils','number'=>'11223344595'];
        $this->assertGrantDenied(409,fn()=>$service->decideScopedReview($staff,$clinic->id,'administration',$request->id,$code,$old['version'],'approve',true,$identifier));
        $this->assertNull($patient->fresh()->user_id);
        $new=$service->previewScopedReview($staff,$clinic->id,'administration',$request->id,$code);
        $this->assertNotSame($old['version'],$new['version']);
        $service->decideScopedReview($staff,$clinic->id,'administration',$request->id,$code,$new['version'],'approve',true,$identifier);
        $this->assertSame((int)$owner->id,(int)$patient->fresh()->user_id);
    }

    public function test_doctor_grant_requires_approved_professional_profile_and_exact_site(): void
    {
        $admin = $this->grantAccount('admins');
        $staff = $this->grantAccount('doctors');
        $clinic = $this->grantClinic();
        $doctor = Doctor::factory()->create(['user_id'=>$staff->id,'clinic_id'=>$clinic->id,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id], [
            'status'=>'active','is_primary'=>true,'source'=>'manual','created_at'=>now(),'updated_at'=>now(),
        ]);
        $grant = fn () => $this->grantsService()->decide($admin,$staff->id,$clinic->id,'doctor',0,'grant','appointment',true);
        $this->assertGrantDenied(403,$grant);
        $organization = DB::table('medical_organizations')->insertGetId(['organization_type' => 'legal_entity',
            'name' => 'Synthetic licensed organization', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $clinic->forceFill(['medical_organization_id' => $organization])->save();
        $license = DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id' => $organization,
            'license_number' => 'SYNTHETIC-IDENTITY-TEST', 'status' => 'active', 'verified_at' => now(),
            'issued_at' => today()->subYear()->toDateString(), 'valid_until' => today()->addYear()->toDateString(),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id' => $organization,
            'medical_organization_license_id' => $license, 'clinic_id' => $clinic->id, 'activity_address' => $clinic->address,
            'created_at' => now(), 'updated_at' => now()]);
        $doctor->forceFill(['registration_status' => 'approved', 'accreditation_status' => 'verified',
            'accreditation_valid_until' => today()->addYear()->toDateString()])->save();
        RegistrationRequest::query()->create(['user_id' => $staff->id, 'request_type' => 'doctor',
            'clinic_id' => $clinic->id, 'status' => 'approved', 'payload' => ['activation' => ['doctor_id' => $doctor->id]],
            'submitted_at' => now()]);
        $grant();
        $context=DB::transaction(fn()=>app(PatientIdentityReviewAccess::class)->context($staff,$clinic->id,'doctor'));
        $this->assertSame((int)$doctor->id,$context['doctorId']);
        $this->assertGrantDenied(403,fn()=>$this->grantScope($staff,$clinic));
        $this->assertDatabaseCount(Grants::TABLE,1);
    }

    public function test_http_management_shows_only_scope_metadata_and_never_opens_clinical_portal(): void
    {
        [$admin,$staff,$clinic]=$this->grantFixture();
        [, $patient]=$this->grantPatientFixture($clinic,true);
        $scope=['subject_id'=>$staff->id,'clinic_id'=>$clinic->id,'target'=>'administration'];
        $form=$scope+['version'=>0,'action'=>'grant','reason'=>'appointment','checked'=>'1'];
        $this->actingAs($staff)->get(route('registration.identity-review-permissions.index',$scope))->assertForbidden();
        $this->post(route('registration.identity-review-permissions.decide'),$form)->assertForbidden();
        $page=$this->actingAs($admin)->get(route('registration.identity-review-permissions.index',$scope))->assertOk();
        $page->assertSee('Полномочия проверки личности')->assertDontSee('Scopedtest Patient')->assertDontSee('11223344595');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->post(route('registration.identity-review-permissions.decide'),$form)->assertRedirect();
        $this->get(route('registration.identity-review.index'))->assertForbidden();
        $this->actingAs($staff->fresh())->get(route('registration.identity-review.index'))->assertOk();
        $this->assertDatabaseCount(Grants::TABLE,1);
    }
}
