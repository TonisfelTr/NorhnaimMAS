<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\MedicalOrganization;
use App\Models\User;
use App\Services\ClinicAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClinicAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admins', 'web');
        Role::findOrCreate('clinic_admin', 'web');
    }

    public function test_parent_clinic_admin_can_manage_descendant_clinic(): void
    {
        $user = User::factory()->create();
        $user->assignRole('clinic_admin');

        $organization = $this->organization('ООО Тестовая организация');
        $parent = $this->clinic('Головная клиника', $organization->id);
        $child = $this->clinic('Стационар', $organization->id, $parent->id);

        $this->membership($user, $parent);

        $access = app(ClinicAccessService::class);

        $this->assertTrue($access->canManageClinic($user, $parent));
        $this->assertTrue($access->canManageClinic($user, $child));
        $this->assertTrue($access->canManageClinicFrom($user, $child, $parent->id));
        $this->assertSame(
            [$parent->id, $child->id],
            $access->accessibleClinicIds($user)
        );
    }

    public function test_child_clinic_admin_cannot_manage_parent_or_sibling(): void
    {
        $user = User::factory()->create();
        $user->assignRole('clinic_admin');

        $organization = $this->organization('ООО Другая организация');
        $parent = $this->clinic('Головная клиника', $organization->id);
        $childA = $this->clinic('Стационар А', $organization->id, $parent->id);
        $childB = $this->clinic('Стационар Б', $organization->id, $parent->id);

        $this->membership($user, $childA);

        $access = app(ClinicAccessService::class);

        $this->assertTrue($access->canManageClinic($user, $childA));
        $this->assertFalse($access->canManageClinic($user, $parent));
        $this->assertFalse($access->canManageClinic($user, $childB));
        $this->assertSame([$childA->id], $access->accessibleClinicIds($user));
    }

    public function test_access_does_not_cross_medical_organization_boundary(): void
    {
        $user = User::factory()->create();
        $user->assignRole('clinic_admin');

        $organizationA = $this->organization('ООО Организация А');
        $organizationB = $this->organization('ООО Организация Б');

        $parent = $this->clinic('Клиника А', $organizationA->id);
        $foreignChild = $this->clinic('Чужая клиника', $organizationB->id, $parent->id);

        $this->membership($user, $parent);

        $this->assertFalse(
            app(ClinicAccessService::class)->canManageClinic($user, $foreignChild)
        );
    }

    public function test_admins_role_has_platform_wide_clinic_access_without_membership(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        $clinicA = $this->clinic('Клиника А');
        $clinicB = $this->clinic('Клиника Б');

        $access = app(ClinicAccessService::class);

        $this->assertTrue($access->canManageClinic($admin, $clinicA));
        $this->assertTrue($access->canManageClinic($admin, $clinicB));
        $this->assertContains($clinicA->id, $access->accessibleClinicIds($admin));
        $this->assertContains($clinicB->id, $access->accessibleClinicIds($admin));
    }

    public function test_clinic_admin_role_without_active_membership_grants_no_clinic_access(): void
    {
        $user = User::factory()->create();
        $user->assignRole('clinic_admin');

        $clinic = $this->clinic('Чужая клиника');

        $this->assertFalse(
            app(ClinicAccessService::class)->canManageClinic($user, $clinic)
        );
        $this->assertSame([], app(ClinicAccessService::class)->accessibleClinicIds($user));
    }

    private function organization(string $name): MedicalOrganization
    {
        return MedicalOrganization::query()->create([
            'organization_type' => 'legal_entity',
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function clinic(string $name, ?int $organizationId = null, ?int $parentId = null): Clinic
    {
        return Clinic::query()->create([
            'medical_organization_id' => $organizationId,
            'name' => $name,
            'address' => 'г. Томск, тестовый адрес',
            'clinic_type' => $parentId === null ? Clinic::TYPE_OUTPATIENT : Clinic::TYPE_INPATIENT,
            'parent_clinic_id' => $parentId,
            'registration_status' => 'active',
        ]);
    }

    private function membership(User $user, Clinic $clinic): void
    {
        DB::table('clinic_user_memberships')->insert([
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
            'role' => 'clinic_admin',
            'status' => 'active',
            'granted_by_user_id' => null,
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
