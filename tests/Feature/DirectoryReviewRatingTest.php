<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use App\Services\DirectoryReviewRating;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class DirectoryReviewRatingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_count_only_their_own_ratings_across_all_review_pages(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $clinic = $this->clinic('Основная клиника');
        $otherClinic = $this->clinic('Вторая клиника');
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->getKey()]);
        $otherDoctor = Doctor::factory()->create(['clinic_id' => $clinic->getKey()]);

        foreach ([5, 2, 1, 5, 5, 1, 2] as $mark) {
            $clinic->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => $mark, 'description' => 'Отзыв о клинике']);
        }
        foreach ([5, 5] as $mark) {
            $doctor->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => $mark, 'description' => 'Отзыв о враче']);
        }
        $otherClinic->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 1, 'description' => 'Другая клиника']);
        $otherDoctor->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 1, 'description' => 'Другой врач']);

        $page = $this->get(route('main.clinics.form', $clinic->getKey()) . '?reviews_page=2')
            ->assertOk()->assertSee('data-directory-rating', false)->assertSeeText('Всего оценок');
        $this->assertSame(7, $page->viewData('reviews')->total());
        $this->assertSame(1, $page->viewData('reviews')->count());
        $this->assertSame(['average' => 3.0, 'count' => 7, 'counts' => [5 => 3, 4 => 0, 3 => 0, 2 => 2, 1 => 2]], $page->viewData('ratingSummary'));

        $profile = $this->get(route('main.doctors.form', ['doctor_id' => $doctor->getKey()]))
            ->assertOk()->assertSee('data-directory-rating', false)->assertSeeText('Всего оценок');
        $this->assertSame(['average' => 5.0, 'count' => 2, 'counts' => [5 => 2, 4 => 0, 3 => 0, 2 => 0, 1 => 0]], $profile->viewData('ratingSummary'));
    }

    public function test_empty_summary_has_no_average_and_five_zero_counts(): void
    {
        $clinic = $this->clinic('Клиника без оценок');
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->getKey()]);
        $expected = ['average' => null, 'count' => 0, 'counts' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]];
        $this->assertSame($expected, DirectoryReviewRating::fromFeedbacks($clinic->feedbacks()));
        $this->assertSame($expected, DirectoryReviewRating::fromFeedbacks($doctor->feedbacks()));
    }

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create([
            'name' => $name, 'city' => 'Томск', 'address' => 'ул. Тестовая, 1',
            'registration_status' => 'active', 'clinic_type' => Clinic::TYPE_OUTPATIENT,
        ]);
    }
}
