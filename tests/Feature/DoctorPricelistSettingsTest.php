<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicPricelist;
use App\Models\Doctor;
use App\Models\DoctorPricelist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DoctorPricelistSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name = 'Тестовая клиника', string $mode = Clinic::PRICELIST_MODE_INDIVIDUAL): Clinic
    {
        return Clinic::factory()->create([
            'name' => $name,
            'clinic_type' => Clinic::TYPE_OUTPATIENT,
            'registration_status' => 'active',
            'pricelist_mode' => $mode,
        ]);
    }

    private function doctorInClinic(Clinic $clinic, string $email): array
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole(Role::findOrCreate('doctors', 'web'));

        // The legacy doctors.clinic_id pointer remains a supported access path
        // when no clinic_doctors history exists for this test doctor.
        $doctor = Doctor::factory()->create([
            'user_id' => $user->id,
            'clinic_id' => $clinic->id,
        ]);

        return [$user, $doctor];
    }

    private function clinicAdmin(Clinic $clinic, string $email = 'clinic-admin@example.test'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole(Role::findOrCreate('clinic_admin', 'web'));

        DB::table('clinic_user_memberships')->insert([
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
            'role' => 'clinic_admin',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_clinic_doctor_can_edit_only_own_individual_pricelist(): void
    {
        $clinic = $this->clinic();
        [$doctorUser, $doctor] = $this->doctorInClinic($clinic, 'doctor-one@example.test');
        [, $otherDoctor] = $this->doctorInClinic($clinic, 'doctor-two@example.test');

        $this->actingAs($doctorUser)
            ->get(route('doctors.settings.pricelist', ['clinic_id' => $clinic->id]))
            ->assertOk()
            ->assertSee('Индивидуальный прайс врача')
            ->assertSee(route('doctors.settings.pricelist', ['clinic_id' => $clinic->id]), false);

        $this->actingAs($doctorUser)
            ->post(route('doctors.settings.pricelist.save'), [
                'clinic_id' => $clinic->id,
                'doctor_id' => $otherDoctor->id,
                'items' => [[
                    'name' => 'Чужая консультация',
                    'price' => 2500,
                    'discount_price' => 0,
                ]],
            ])
            ->assertForbidden();

        $this->actingAs($doctorUser)
            ->post(route('doctors.settings.pricelist.save'), [
                'clinic_id' => $clinic->id,
                'doctor_id' => $doctor->id,
                'items' => [[
                    'group' => 'Консультации',
                    'name' => 'Первичная консультация',
                    'price' => 3000,
                    'discount_price' => 2500,
                ]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('doctor_pricelists', [
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'name' => 'Первичная консультация',
            'price' => 3000,
            'discount_price' => 2500,
        ]);
        $this->assertDatabaseMissing('doctor_pricelists', [
            'clinic_id' => $clinic->id,
            'doctor_id' => $otherDoctor->id,
            'name' => 'Чужая консультация',
        ]);
    }

    public function test_clinic_admin_can_change_mode_and_edit_shared_list_without_deleting_doctor_prices(): void
    {
        $clinic = $this->clinic();
        [$doctorUser, $doctor] = $this->doctorInClinic($clinic, 'doctor-common@example.test');
        $admin = $this->clinicAdmin($clinic);

        DoctorPricelist::query()->create([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'name' => 'Индивидуальная консультация',
            'group' => 'Консультации',
            'price' => 3500,
            'discount_price' => 0,
        ]);

        $this->actingAs($admin)
            ->post(route('doctors.settings.pricelist.mode'), [
                'clinic_id' => $clinic->id,
                'pricelist_mode' => Clinic::PRICELIST_MODE_COMMON,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clinics', [
            'id' => $clinic->id,
            'pricelist_mode' => Clinic::PRICELIST_MODE_COMMON,
        ]);
        $this->assertDatabaseHas('doctor_pricelists', [
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'name' => 'Индивидуальная консультация',
        ]);

        $this->actingAs($doctorUser)
            ->get(route('doctors.settings.pricelist', ['clinic_id' => $clinic->id]))
            ->assertOk()
            ->assertDontSee('href="' . route('doctors.settings.pricelist', ['clinic_id' => $clinic->id]) . '"', false);

        $this->actingAs($admin)
            ->post(route('doctors.settings.pricelist.save'), [
                'clinic_id' => $clinic->id,
                'items' => [[
                    'group' => 'Консультации',
                    'name' => 'Общая консультация',
                    'price' => 2800,
                    'discount_price' => 0,
                ]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clinic_pricelists', [
            'clinic_id' => $clinic->id,
            'name' => 'Общая консультация',
            'price' => 2800,
        ]);

        $this->actingAs($doctorUser)
            ->post(route('doctors.settings.pricelist.save'), [
                'clinic_id' => $clinic->id,
                'items' => [[
                    'name' => 'Попытка изменить общий прайс',
                    'price' => 1,
                ]],
            ])
            ->assertForbidden();
    }

    public function test_clinic_admin_can_edit_another_active_doctors_individual_pricelist(): void
    {
        $clinic = $this->clinic();
        [, $doctor] = $this->doctorInClinic($clinic, 'doctor-managed@example.test');
        $admin = $this->clinicAdmin($clinic, 'clinic-admin-managed@example.test');

        $this->actingAs($admin)
            ->get(route('doctors.settings.pricelist', [
                'clinic_id' => $clinic->id,
                'doctor_id' => $doctor->id,
            ]))
            ->assertOk()
            ->assertSee('Индивидуальный прайс врача');

        $this->actingAs($admin)
            ->post(route('doctors.settings.pricelist.save'), [
                'clinic_id' => $clinic->id,
                'doctor_id' => $doctor->id,
                'items' => [[
                    'name' => 'Контрольный осмотр',
                    'price' => 1800,
                    'discount_price' => 0,
                ]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('doctor_pricelists', [
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'name' => 'Контрольный осмотр',
            'price' => 1800,
        ]);
    }

    public function test_doctor_cannot_open_another_clinics_pricelist(): void
    {
        $clinicA = $this->clinic('Клиника А');
        $clinicB = $this->clinic('Клиника Б');
        [$doctorUser] = $this->doctorInClinic($clinicA, 'doctor-scope@example.test');

        $this->actingAs($doctorUser)
            ->get(route('doctors.settings.pricelist', ['clinic_id' => $clinicB->id]))
            ->assertForbidden();
    }

    public function test_public_doctor_profile_uses_common_clinic_pricelist_for_workplace(): void
    {
        $clinic = $this->clinic('Клиника с общим прайсом', Clinic::PRICELIST_MODE_COMMON);
        [, $doctor] = $this->doctorInClinic($clinic, 'doctor-public-common@example.test');
        ClinicPricelist::query()->create([
            'clinic_id' => $clinic->id,
            'group' => 'Консультации',
            'name' => 'Общая консультация',
            'price' => 2600,
            'discount_price' => 0,
        ]);

        $profiles = app(\App\Services\PublicDoctorDirectoryProfile::class);
        $profile = $profiles->find((int) $doctor->id);
        $data = $profiles->data($profile);

        $this->assertSame('Клиника с общим прайсом', $data['prices']->first()['workplace']);
        $this->assertSame('Общая консультация', $data['prices']->first()['name']);
        $this->assertSame(2600, $data['prices']->first()['price']);
    }

    public function test_public_clinic_profile_displays_common_pricelist_only_in_common_mode(): void
    {
        $clinic = $this->clinic('Клиника с общим прайсом', Clinic::PRICELIST_MODE_COMMON);
        ClinicPricelist::query()->create([
            'clinic_id' => $clinic->id,
            'group' => 'Консультации',
            'name' => 'Консультация специалиста',
            'price' => 2400,
            'discount_price' => 0,
        ]);

        $this->get(route('main.clinics.form', $clinic->id))
            ->assertOk()
            ->assertSee('Прайс-лист клиники')
            ->assertSee('Консультация специалиста')
            ->assertSee('2 400 ₽');
    }
    public function test_public_doctor_profile_uses_personal_pricelist_when_clinic_allows_it(): void
    {
        $clinic = $this->clinic('Клиника с индивидуальными прайсами', Clinic::PRICELIST_MODE_INDIVIDUAL);
        [, $doctor] = $this->doctorInClinic($clinic, 'doctor-public-individual@example.test');
        DoctorPricelist::query()->create([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'group' => 'Консультации',
            'name' => 'Личная консультация врача',
            'price' => 3200,
            'discount_price' => 0,
        ]);

        $profiles = app(\App\Services\PublicDoctorDirectoryProfile::class);
        $data = $profiles->data($profiles->find((int) $doctor->id));

        $this->assertSame('Личная консультация врача', $data['prices']->first()['name']);
        $this->assertSame(3200, $data['prices']->first()['price']);
    }


}
