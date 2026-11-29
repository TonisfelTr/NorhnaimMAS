<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DirectoryReviewComposerTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_ratings_and_restored_drafts_render_independently_on_both_pages(): void
    {
        $this->withoutVite();
        $clinic = Clinic::query()->create([
            'name' => 'Тестовая клиника', 'address' => 'ул. Мира, 2',
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
        ]);
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id]);
        $this->actingAs(User::factory()->create());
        $comment = "Строка один\nВторая строка с <символами> & кавычками";
        $cases = [
            [$doctor, 'main.doctors.form', 'directory.doctors.reviews.store', 'doctorReview', 1],
            [$clinic, 'main.clinics.form', 'main.clinics.form.feedback-create', 'clinicReview', 3],
        ];
        foreach ($cases as [$owner, $pageName, $postName, $bag, $editorCount]) {
            $page = route($pageName, $owner->id);
            $empty = $this->xpath($this->get($page)->assertOk());
            $this->assertGreaterThan(0, $empty->query('//*[@data-directory-rating and @data-rating-count="0"]')->length);
            $this->assertSame(0, $empty->query('//input[@name="mark" and @checked]')->length);
            $owner->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 5]);
            $owner->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 4]);
            $post = route($postName, $owner->id);
            $errorField = $editorCount === 3 ? 'positive_feedback' : 'negative_feedback';
            $this->post($post, ['mark' => 2, 'description' => $comment, $errorField => str_repeat('я', 256)])
                ->assertRedirect($page . '#reviews')->assertSessionHasErrors([$errorField], null, $bag);
            $view = $this->get($page)->assertOk()->assertViewHas('ratingSummary', fn ($s) => $s['average'] === 4.5 && $s['count'] === 2);
            $dom = $this->xpath($view);
            $this->assertGreaterThan(0, $dom->query('//*[@data-directory-rating and @data-rating-count="2"]')->length);
            $this->assertGreaterThan(0, $dom->query('//*[@data-rating-link]')->length);
            $this->assertStringContainsString('4,5', $dom->evaluate('string(//*[@data-directory-rating])'));
            $this->assertSame(1, $dom->query('//form[@data-review-form]')->length);
            $this->assertSame(5, $dom->query('//fieldset[@data-review-picker]//input[@type="radio" and @name="mark"]')->length);
            $this->assertSame('2', $dom->evaluate('string(//input[@name="mark" and @checked]/@value)'));
            $this->assertStringContainsString('2 из 5', $dom->evaluate('string(//*[@data-review-value])'));
            $this->assertSame($editorCount, $dom->query('//form[@data-review-form]//textarea[@data-review-editor]')->length);
            $this->assertSame($comment, $dom->evaluate('string(//textarea[@name="description"])'));
            $this->post($post, ['mark' => 2, 'description' => $comment])->assertRedirect($page . '#reviews');
            $this->assertSame(0, $this->xpath($this->get($page)->assertOk())->query('//form[@data-review-form]')->length);
        }
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }
}
