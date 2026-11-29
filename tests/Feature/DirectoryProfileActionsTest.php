<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Doctors\DoctorProfileController;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DirectoryProfileActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_rating_validates_the_mark_counts_once_and_is_independent_of_clinic_reviews(): void
    {
        $this->withoutVite();
        $clinic = Clinic::query()->create(['name' => 'Клиника', 'address' => 'ул. Мира, 1', 'clinic_type' => 'outpatient', 'registration_status' => 'active']);
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id]);
        $url = route('directory.doctors.reviews.store', $doctor->id);
        $user = User::factory()->create();
        $this->postJson($url, ['mark' => 5])->assertUnauthorized();
        $this->actingAs($user)->post($url, ['mark' => 6])->assertSessionHasErrors(['mark'], null, 'doctorReview');
        $this->assertSame(0, $doctor->feedbacks()->count());
        $this->post($url, ['mark' => 4, 'description' => 'Очень понятно объясняет'])
            ->assertRedirect(route('main.doctors.form', $doctor->id) . '#reviews')->assertSessionHas('doctorReviewSuccess');
        $this->post($url, ['mark' => 1])->assertSessionHasErrors(['review'], null, 'doctorReview');
        $this->assertSame(1, $doctor->feedbacks()->count());
        $this->get(route('main.doctors.form', $doctor->id))->assertOk()->assertSeeText('Очень понятно объясняет')
            ->assertSeeText('Вы уже оставили отзыв')->assertViewHas('ratingSummary', fn ($s) => $s['average'] === 4.0 && $s['count'] === 1);
        $this->assertSame(0, $clinic->feedbacks()->count());
    }

    public function test_directory_reads_the_same_workplace_contact_experience_and_rating_as_the_doctor_workspace(): void
    {
        $this->withoutVite();
        $clinic = Clinic::query()->create([
            'name' => 'Место приёма', 'city' => 'Томск', 'address' => 'проспект Мира, 20',
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
        ]);
        $user = User::factory()->create();
        $doctor = Doctor::factory()->create([
            'user_id' => $user->id, 'clinic_id' => $clinic->id, 'address_job' => 'Прежний адрес врача',
            'phone' => '+79990009999', 'experience_years' => 3, 'experience_months' => 2,
        ]);
        $buildingId = DB::table('clinic_buildings')->insertGetId([
            'clinic_id' => $clinic->id, 'number' => '1', 'name' => 'Основной корпус',
            'address' => $clinic->address, 'enabled' => true,
        ]);
        $cabinetId = DB::table('clinic_cabinets')->insertGetId([
            'building_id' => $buildingId,
            'clinic_id' => $clinic->id, 'doctor_id' => $doctor->id, 'cabinet_type' => 'doctor',
            'cabinet' => '203', 'phone' => '+7 3822 123456', 'enabled' => true, 'count_107' => 0, 'count_148' => 0,
        ]);
        $doctor->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 4]);
        $request = Request::create('/doctors/profile', 'GET');
        $request->setUserResolver(fn () => $user);
        $workspace = app(DoctorProfileController::class)->index($request)->getData();
        $this->assertTrue($workspace['profileContext']['phone_locked']);
        $url = route('main.doctors.form', $doctor->id);
        $this->assertSame('+7 3822 123456', $workspace['profileContext']['phone']);
        $this->get($url)->assertOk()->assertSeeText('+7 (3822) 12-34-56')
            ->assertSeeText($workspace['profileContext']['work_address'])->assertSeeText($doctor->experience)
            ->assertDontSeeText('Прежний адрес врача')->assertDontSeeText($doctor->phone)
            ->assertViewHas('ratingSummary', fn ($s) => $s['average'] === $workspace['rating'] && $s['count'] === $workspace['feedbackCount']);

        DB::table('clinic_cabinets')->where('id', $cabinetId)->update(['phone' => '+7 3822 999999']);
        $current = app(DoctorProfileController::class)->index($request)->getData()['profileContext'];
        $this->assertSame('+7 3822 999999', $current['phone']);
        $this->get($url)->assertOk()->assertSeeText('+7 (3822) 99-99-99')->assertDontSeeText('+7 (3822) 12-34-56');
    }
}
