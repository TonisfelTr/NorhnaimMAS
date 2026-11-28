<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MedicalOrganization;
use App\Models\User;
use App\Services\MedicalOrganizationRegistrationService;
use App\Services\MedicalOrganizationReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MedicalOrganizationReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        Role::findOrCreate('clinic_admin', 'web');
        Role::findOrCreate('admins', 'web');
    }

    public function test_administrator_can_approve_complete_registration(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create();
        $reviewer->assignRole('admins');

        $organization = app(MedicalOrganizationRegistrationService::class)->register(
            $owner,
            $this->validPayload(),
            UploadedFile::fake()->createWithContent(
                'license.pdf',
                "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
            )
        );

        $approved = app(MedicalOrganizationReviewService::class)
            ->approve($organization, $reviewer);

        $this->assertSame(MedicalOrganization::STATUS_ACTIVE, $approved->status);
        $this->assertSame($reviewer->id, $approved->reviewed_by_user_id);
        $this->assertTrue($owner->fresh()->hasRole('clinic_admin'));
        $this->assertDatabaseHas('clinic_user_memberships', [
            'user_id'=>$owner->id, 'role'=>'clinic_admin', 'status'=>'active',
        ]);

        $this->assertDatabaseHas('medical_organization_licenses', [
            'medical_organization_id' => $organization->id,
            'status' => 'active',
            'verified_by_user_id' => $reviewer->id,
            'verification_source' => 'manual_review',
        ]);

        $this->assertDatabaseHas('clinics', [
            'medical_organization_id' => $organization->id,
            'registration_status' => 'active',
            'registration_reviewed_by_user_id' => $reviewer->id,
        ]);
    }

    public function test_administrator_can_reject_registration_with_reason(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create();
        $reviewer->assignRole('admins');

        $organization = app(MedicalOrganizationRegistrationService::class)->register(
            $owner,
            $this->validPayload(),
            UploadedFile::fake()->createWithContent(
                'license.pdf',
                "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
            )
        );

        $rejected = app(MedicalOrganizationReviewService::class)
            ->reject($organization, $reviewer, 'Необходимо уточнить адрес лицензируемой деятельности.');

        $this->assertSame(MedicalOrganization::STATUS_REJECTED, $rejected->status);
        $this->assertSame($reviewer->id, $rejected->reviewed_by_user_id);

        $this->assertDatabaseHas('clinics', [
            'medical_organization_id' => $organization->id,
            'registration_status' => 'rejected',
            'registration_rejection_reason' => 'Необходимо уточнить адрес лицензируемой деятельности.',
        ]);
    }

    private function validPayload(): array
    {
        return [
            'organization_type' => 'legal_entity',
            'name' => 'ООО Медицинский центр',
            'short_name' => 'Медцентр',
            'inn' => '7701234560',
            'ogrn' => '1027700132195',
            'kpp' => '770101001',
            'legal_address' => 'г. Томск, ул. Примерная, д. 1',
            'contact_phone' => '+7 3822 00-00-00',
            'contact_email' => 'office@example.test',
            'license_number' => 'ЛО-77-01-000001',
            'license_registry_number' => 'Л041-01137-77/00345678',
            'license_issuer' => 'Уполномоченный лицензирующий орган',
            'license_issued_at' => '2024-01-15',
            'license_valid_until' => null,
            'activity_address' => 'г. Томск, ул. Примерная, д. 1',
            'activity_types' => "Психиатрия\nПсихотерапия",
            'clinic_name' => 'Первая клиника',
            'clinic_city' => 'Томск',
            'clinic_address' => 'г. Томск, ул. Примерная, д. 1',
            'clinic_phone' => '+7 3822 00-00-01',
            'clinic_description' => 'Первая площадка организации',
        ];
    }

    private function pendingOrganization(): MedicalOrganization
    {
        return app(MedicalOrganizationRegistrationService::class)->register(
            User::factory()->create(),$this->validPayload(),UploadedFile::fake()->createWithContent(
                'license.pdf',"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
            )
        );
    }

    public function test_review_rejects_suspended_license_without_partial_activation(): void
    {
        $org=$this->pendingOrganization();
        $reviewer=User::factory()->create(); $reviewer->assignRole('admins');
        $org->licenses()->update(['status'=>'suspended']);
        try {
            app(MedicalOrganizationReviewService::class)->approve($org,$reviewer);
            $this->fail('Suspended license approved');
        } catch (\DomainException $e) {
            $this->assertSame('pending_review',$org->fresh()->status);
            $this->assertDatabaseHas('medical_organization_licenses',['medical_organization_id'=>$org->id,'status'=>'suspended']);
            $this->assertFalse($org->creator->fresh()->hasRole('clinic_admin'));
        }
    }

    public function test_site_requires_nonempty_address_and_activity_before_activation(): void
    {
        $org=$this->pendingOrganization(); $reviewer=User::factory()->create(); $reviewer->assignRole('admins');
        \Illuminate\Support\Facades\DB::table('medical_organization_license_clinics')->where('medical_organization_id',$org->id)
            ->update(['activity_address'=>'','activity_types'=>'[]']);
        try {
            app(MedicalOrganizationReviewService::class)->approve($org,$reviewer);
            $this->fail('Uncovered site approved');
        } catch (\DomainException $e) {
            $this->assertSame('pending_review',$org->fresh()->status);
            $this->assertDatabaseHas('clinic_user_memberships',['user_id'=>$org->created_by_user_id,'status'=>'suspended']);
        }
    }

    public function test_reviewer_cannot_reject_own_application(): void
    {
        $org=$this->pendingOrganization(); $owner=$org->creator; $owner->assignRole('admins');
        $this->expectException(\DomainException::class);
        app(MedicalOrganizationReviewService::class)->reject($org,$owner,'Тестовое отклонение');
    }

    public function test_ended_owner_membership_blocks_approval(): void
    {
        $org=$this->pendingOrganization(); $reviewer=User::factory()->create(); $reviewer->assignRole('admins');
        $org->memberships()->update(['status'=>'ended']);
        try {
            app(MedicalOrganizationReviewService::class)->approve($org,$reviewer);
            $this->fail('Ended membership activated');
        } catch (\DomainException $e) {
            $this->assertSame('pending_review',$org->fresh()->status);
            $this->assertFalse($org->creator->fresh()->hasRole('clinic_admin'));
        }
    }


    private function siteFixture(): array
    {
        config(['registration.additional_sites_enabled'=>true,'registration_registry.approval_required'=>false]);
        $org=$this->pendingOrganization();$reviewer=User::factory()->create();$reviewer->assignRole('admins');
        app(MedicalOrganizationReviewService::class)->approve($org,$reviewer);
        $org->refresh();$owner=$org->creator->fresh();$license=$org->licenses()->firstOrFail();
        $data=['license'=>$org->id.':'.$license->id,'name'=>'Новая амбулаторная площадка','city'=>'Томск','address'=>'Томск, ул. Новая, д. 2',
            'kpp'=>'770101002','timezone'=>'Asia/Tomsk','activity_types'=>"Психиатрия\nПсихотерапия",'checked'=>'1'];
        return [$org,$owner,$reviewer,$license,$data];
    }

    private function siteDecision(int $id,string $decision='approve'): array
    {
        $r=\Illuminate\Support\Facades\DB::table(\App\Services\OrganizationSiteRegistration::TABLE)->where('id',$id)->first();
        return ['decision'=>$decision,'checked'=>'1','review_reference'=>'Тестовая выписка, проверка площадки','version'=>app(\App\Services\OrganizationSiteRegistration::class)->version($r)];
    }

    public function test_new_site_requires_platform_review_and_only_creates_exact_licensed_site(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        $table=\App\Services\OrganizationSiteRegistration::TABLE;$db=\Illuminate\Support\Facades\DB::class;
        $this->actingAs($owner)->get(route('registration.sites.index'))->assertOk()->assertHeader('Referrer-Policy','no-referrer')->assertSee($license->license_number);
        $this->post(route('registration.sites.submit'),$data)->assertRedirect(route('registration.sites.index'));
        $id=(int)$db::table($table)->value('id');$this->assertSame(1,$org->clinics()->count());
        $this->assertDatabaseHas($table,['id'=>$id,'status'=>'pending','clinic_id'=>null]);
        $decision=$this->siteDecision($id);
        $this->actingAs($owner)->post(route('registration.sites.decide',$id),$decision)->assertForbidden();
        $this->actingAs($reviewer)->get(route('registration.sites.review'))->assertOk()->assertSee('Новая амбулаторная площадка');
        $this->post(route('registration.sites.decide',$id),array_replace($decision,['review_reference'=>'']))->assertStatus(422);
        $this->post(route('registration.sites.decide',$id),$decision)->assertRedirect();
        $clinicId=(int)$db::table($table)->where('id',$id)->value('clinic_id');
        $this->assertGreaterThan(0,$clinicId);$this->assertSame(2,$org->clinics()->count());
        $this->assertDatabaseHas('clinics',['id'=>$clinicId,'medical_organization_id'=>$org->id,'registration_status'=>'active','parent_clinic_id'=>null,'timezone'=>'Asia/Tomsk','address'=>$data['address']]);
        $this->assertDatabaseHas('medical_organization_license_clinics',['clinic_id'=>$clinicId,'medical_organization_license_id'=>$license->id,'activity_address'=>$data['address']]);
        $this->assertDatabaseHas('clinic_user_memberships',['clinic_id'=>$clinicId,'user_id'=>$owner->id,'role'=>'clinic_admin','status'=>'active']);
        $this->assertDatabaseMissing('clinic_user_memberships',['clinic_id'=>$clinicId,'user_id'=>$reviewer->id]);
        $this->assertDatabaseMissing('clinic_doctors',['clinic_id'=>$clinicId]);
        $this->assertDatabaseMissing('patient_clinics',['clinic_id'=>$clinicId]);
        $this->assertDatabaseHas($table,['id'=>$id,'status'=>'approved','reviewed_by_user_id'=>$reviewer->id]);
        $this->post(route('registration.sites.decide',$id),$decision)->assertStatus(409);
        $this->assertTrue(app(\App\Services\ClinicRegistrationEligibility::class)->allows($clinicId));
    }

    public function test_new_site_flag_and_exact_organization_manager_are_required(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        config(['registration.additional_sites_enabled'=>false]);
        $this->actingAs($owner)->get(route('registration.sites.index'))->assertNotFound();
        config(['registration.additional_sites_enabled'=>true]);
        $stranger=User::factory()->create();$stranger->assignRole('clinic_admin');
        $this->actingAs($stranger)->post(route('registration.sites.submit'),$data)->assertForbidden();
        $org->memberships()->update(['status'=>'ended']);
        $this->actingAs($owner)->post(route('registration.sites.submit'),$data)->assertForbidden();
        $this->assertDatabaseCount(\App\Services\OrganizationSiteRegistration::TABLE,0);
    }

    public function test_new_site_rejects_foreign_license_and_duplicate_normalized_address(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        $foreign=MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Чужая организация','status'=>'active']);
        $other=$foreign->licenses()->create(['license_number'=>'TEST-FOREIGN','status'=>'active','verified_at'=>now()]);
        $this->actingAs($owner)->post(route('registration.sites.submit'),array_replace($data,['license'=>$org->id.':'.$other->id]))->assertStatus(409);
        $this->post(route('registration.sites.submit'),array_replace($data,['address'=>$org->clinics()->first()->address]))->assertStatus(409);
        $this->post(route('registration.sites.submit'),$data)->assertRedirect();
        $this->post(route('registration.sites.submit'),array_replace($data,['address'=>'  ТОМСК,  ул. Новая, д. 2  ']))->assertStatus(409);
        $this->assertDatabaseCount(\App\Services\OrganizationSiteRegistration::TABLE,1);
    }

    public function test_new_site_approval_rechecks_license_and_cannot_bypass_required_registry_review(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        $this->actingAs($owner)->post(route('registration.sites.submit'),$data)->assertRedirect();
        $table=\App\Services\OrganizationSiteRegistration::TABLE;$id=(int)\Illuminate\Support\Facades\DB::table($table)->value('id');$decision=$this->siteDecision($id);
        config(['registration_registry.approval_required'=>true]);
        $this->actingAs($reviewer)->post(route('registration.sites.decide',$id),$decision)->assertStatus(409);
        config(['registration_registry.approval_required'=>false]);
        $license->update(['status'=>'suspended']);
        $this->post(route('registration.sites.decide',$id),$decision)->assertStatus(409);
        $this->assertDatabaseHas($table,['id'=>$id,'status'=>'pending','clinic_id'=>null]);$this->assertSame(1,$org->clinics()->count());
    }

    public function test_new_site_review_rechecks_lost_applicant_membership_and_independent_reviewer(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        $this->actingAs($owner)->post(route('registration.sites.submit'),$data)->assertRedirect();
        $table=\App\Services\OrganizationSiteRegistration::TABLE;$id=(int)\Illuminate\Support\Facades\DB::table($table)->value('id');$decision=$this->siteDecision($id);
        $membership=$org->memberships()->create(['user_id'=>$reviewer->id,'role'=>'manager','status'=>'active']);
        $this->actingAs($reviewer)->post(route('registration.sites.decide',$id),$decision)->assertForbidden();
        $membership->update(['status'=>'ended']);$org->memberships()->where('user_id',$owner->id)->update(['status'=>'ended']);
        $this->post(route('registration.sites.decide',$id),$decision)->assertForbidden();
        $this->assertSame(1,$org->clinics()->count());$this->assertDatabaseHas($table,['id'=>$id,'status'=>'pending']);
    }

    public function test_site_withdrawal_is_terminal_and_rejection_does_not_create_clinic(): void
    {
        [$org,$owner,$reviewer,$license,$data]=$this->siteFixture();
        $table=\App\Services\OrganizationSiteRegistration::TABLE;$db=\Illuminate\Support\Facades\DB::class;
        $this->actingAs($owner)->post(route('registration.sites.submit'),$data)->assertRedirect();
        $id=(int)$db::table($table)->value('id');$decision=$this->siteDecision($id);
        $this->actingAs($reviewer)->post(route('registration.sites.withdraw',$id))->assertNotFound();
        $this->actingAs($owner)->post(route('registration.sites.withdraw',$id))->assertRedirect();
        $this->actingAs($reviewer)->post(route('registration.sites.decide',$id),$decision)->assertStatus(409);
        $this->actingAs($owner)->post(route('registration.sites.submit'),$data)->assertRedirect();
        $next=(int)$db::table($table)->max('id');$this->actingAs($reviewer)->post(route('registration.sites.decide',$next),$this->siteDecision($next,'reject'))->assertRedirect();
        $this->assertSame(1,$org->clinics()->count());$this->assertDatabaseHas($table,['id'=>$id,'status'=>'withdrawn']);$this->assertDatabaseHas($table,['id'=>$next,'status'=>'rejected']);
        try {
            $db::transaction(fn ()=>$db::table($table)->where('id',$id)->delete());$this->fail('Site history deleted');
        } catch (\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
    }

}
