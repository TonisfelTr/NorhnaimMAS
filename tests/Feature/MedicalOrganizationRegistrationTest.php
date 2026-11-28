<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\OrganizationMembership;
use App\Models\ClinicUserMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MedicalOrganizationRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Role::findOrCreate('clinic_admin', 'web');
        Role::findOrCreate('admins', 'web');
        Role::findOrCreate('laborant', 'web');
    }

    public function test_authenticated_user_can_register_organization_license_and_first_clinic(): void
    {
        $user = User::factory()->create();
        $user->assignRole('laborant');

        $response = $this->actingAs($user)->post(route('organizations.store'), $this->validPayload());

        $organization = MedicalOrganization::query()->firstOrFail();
        $license = MedicalOrganizationLicense::query()->firstOrFail();

        $response->assertRedirect(route('organizations.show', $organization));
        $this->get(route('organizations.show',$organization))->assertOk()->assertSee('Статус заявки');

        $this->assertDatabaseHas('medical_organizations', [
            'id' => $organization->id,
            'organization_type' => 'legal_entity',
            'inn' => '7701234560',
            'status' => 'pending_review',
            'created_by_user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('clinics', [
            'medical_organization_id' => $organization->id,
            'name' => 'Первая клиника',
            'clinic_type' => 'outpatient',
            'registration_status' => 'pending_review',
            'registered_by_user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('medical_organization_licenses', [
            'id' => $license->id,
            'medical_organization_id' => $organization->id,
            'license_number' => 'ЛО-77-01-000001',
            'status' => 'pending_review',
        ]);

        $this->assertDatabaseHas('medical_organization_license_clinics', [
            'medical_organization_id' => $organization->id,
            'medical_organization_license_id' => $license->id,
        ]);

        $media = $license->licenseDocument();

        $this->assertNotNull($media);
        $this->assertSame('license_document', $media->collection_name);
        $this->assertSame('local', $media->disk);
        $this->assertSame('medical-license.pdf', $media->getCustomProperty('original_name'));
        $this->assertFileExists($media->getPath());

        $this->assertDatabaseHas('organization_memberships', [
            'medical_organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('clinic_user_memberships', [
            'clinic_id' => $organization->clinics()->firstOrFail()->id,
            'user_id' => $user->id,
            'role' => ClinicUserMembership::ROLE_CLINIC_ADMIN,
            'status' => 'suspended',
        ]);

        $this->assertFalse($user->fresh()->hasRole('clinic_admin'));
        $this->assertTrue($user->fresh()->hasRole('laborant'));
        $this->assertFalse($user->fresh()->hasRole('admins'));

        $this->assertDatabaseMissing('organization_memberships', [
            'medical_organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
    }

    public function test_duplicate_active_inn_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('organizations.store'), $this->validPayload())
            ->assertRedirect();

        $secondUser = User::factory()->create();

        $payload = $this->validPayload();
        $payload['ogrn'] = '1027700132206';

        $this->actingAs($secondUser)
            ->from(route('organizations.create'))
            ->post(route('organizations.store'), $payload)
            ->assertSessionHasErrors('inn');

        $this->assertDatabaseCount('medical_organizations', 1);
    }

    public function test_guest_cannot_open_organization_registration(): void
    {
        $this->get(route('organizations.create'))
            ->assertRedirect();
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
            'license_document' => UploadedFile::fake()->createWithContent(
                'medical-license.pdf',
                "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
            ),

            'clinic_name' => 'Первая клиника',
            'clinic_city' => 'Томск',
            'clinic_address' => 'г. Томск, ул. Примерная, д. 1',
            'clinic_phone' => '+7 3822 00-00-01',
            'clinic_description' => 'Первая площадка организации',
        ];
    }

    public function test_license_registry_alias_cannot_be_claimed_by_another_organization(): void
    {
        $first=$this->validPayload(); $first['license_registry_number']='TEST-REGISTRY-ALIAS';
        $this->actingAs(User::factory()->create())->post(route('organizations.store'),$first)->assertRedirect()->assertSessionHasNoErrors();
        $data=$this->validPayload();
        $data['inn']='7701234578'; $data['ogrn']='1027700132206';
        $data['license_number']=' test-registry-alias ';
        // Use the registry number of the first license, not its display number.
        $data['license_registry_number']='OTHER-TEST-REGISTRY';
        $this->actingAs(User::factory()->create())->from(route('organizations.create'))->post(route('organizations.store'),$data)
            ->assertSessionHasErrors('license_number');
        $this->assertDatabaseCount('medical_organizations',1);
        $this->assertDatabaseCount('medical_organization_licenses',1);
    }


    public function test_organization_cannot_claim_license_of_independent_doctor(): void
    {
        $org=MedicalOrganization::query()->create(['organization_type'=>'individual_entrepreneur','name'=>'Тестовый ИП','inn'=>'123456789047','ogrn'=>'326770000000016','status'=>'active']);
        MedicalOrganizationLicense::query()->create(['medical_organization_id'=>$org->id,'license_number'=>'TEST-PRIVATE-LICENSE','status'=>'active']);
        $data=$this->validPayload(); $data['license_registry_number']='test-private-license';
        $this->actingAs(User::factory()->create())->from(route('organizations.create'))->post(route('organizations.store'),$data)
            ->assertSessionHasErrors('license_number');
        $this->assertDatabaseCount('medical_organizations',1);
        $this->assertDatabaseCount('medical_organization_licenses',1);
    }

}
