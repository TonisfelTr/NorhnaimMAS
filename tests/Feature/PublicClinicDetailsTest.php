<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicDoctor;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PublicClinicDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function test_guest_can_read_a_clinic_without_photos_contacts_or_reviews(): void
    {
        $clinic = $this->clinic(['address' => '', 'description' => null]);
        $page = $this->get(route('main.clinics.form', $clinic->id))
            ->assertOk()->assertViewIs('main.forms.clinic')->assertSeeText($clinic->name);

        $this->assertSame('', $page->viewData('address'));
        $this->assertTrue($page->viewData('photos')->isEmpty());
        $this->assertTrue($page->viewData('phones')->isEmpty());
        $this->assertTrue($page->viewData('services')->isEmpty());
        $this->assertSame(0, $page->viewData('reviews')->total());
        $this->assertSame(0, $page->viewData('staffDoctors')->total());
        $this->assertNull($page->viewData('rating'));
        $this->assertClinicMap($page, null);
        $this->assertFalse($page->viewData('canReview'));
        Http::assertNothingSent();
    }

    public function test_page_uses_only_gallery_photos_and_reads_both_service_sources(): void
    {
        $clinic = $this->clinic([
            'phones' => [['phone' => '+7 (3822) 12-34-56', 'label' => 'Регистратура']],
            'services' => ['in_person', 'telemedicine'],
            'description' => '<p>Первый абзац.</p><p>Второй абзац.</p>',
        ]);
        $clinic->services()->create(['name' => 'Консультация врача']);
        $original = $this->media($clinic, 'photos', 'gallery-original.jpg');
        $converted = $this->media($clinic, 'photos', 'gallery-converted.jpg', true);
        $this->media($clinic, 'certificate_header', 'private-certificate.png');

        $page = $this->get(route('main.clinics.form', $clinic->id))->assertOk()
            ->assertSeeText('Консультация врача')->assertDontSee('private-certificate.png');

        $this->assertEqualsCanonicalizing([$original->getUrl(), $converted->getUrl('webp')], $page->viewData('photos')->all());
        $this->assertEqualsCanonicalizing(['Очный приём', 'Телемедицина', 'Консультация врача'], $page->viewData('services')->all());
        $this->assertSame("Первый абзац.\nВторой абзац.", $page->viewData('description'));
        $phone = $page->viewData('phones')->first();
        $this->assertSame('tel:+73822123456', $phone['href']);
        $this->assertSame('Регистратура', $phone['caption']);
        $this->assertClinicMap($page, 'https://yandex.ru/map-widget/v1/?mode=search&text=' . rawurlencode('Томск, ул. Тестовая, 1') . '&z=17');
        $this->assertSame('Томск, ул. Тестовая, 1', $page->viewData('address'));
        $clinic->update(['address' => 'Томск, ул. Другая, 2']);
        $this->get(route('main.clinics.form', $clinic->id))->assertOk()->assertViewHas('address', 'Томск, ул. Другая, 2');
        Http::assertNothingSent();
    }

    public function test_coordinates_open_a_marker_in_the_page_even_without_a_street_address(): void
    {
        $clinic = $this->clinic(['address' => '']);
        // Coordinate columns are optional on upgraded installations. Hydrate a stored pair for this GET.
        Clinic::retrieved(static function (Clinic $model) use ($clinic): void {
            if ($model->is($clinic)) {
                $model->setRawAttributes(array_replace($model->getAttributes(), [
                    'latitude' => '56.484', 'longitude' => '84.952',
                ]), true);
            }
        });

        $page = $this->get(route('main.clinics.form', $clinic->id))->assertOk();
        $this->assertClinicMap($page, 'https://yandex.ru/map-widget/v1/?ll=84.952%2C56.484&z=17&whatshere%5Bpoint%5D=84.952%2C56.484&whatshere%5Bzoom%5D=17');
        Http::assertNothingSent();
    }

    public function test_reviews_paginate_and_do_not_display_private_account_identifiers(): void
    {
        $clinic = $this->clinic();
        foreach (range(1, 7) as $i) {
            $user = User::factory()->create();
            $clinic->feedbacks()->create([
                'user_id' => $user->id, 'mark' => $i === 1 ? 2 : 4, 'description' => 'Отзыв номер ' . $i,
            ]);
        }

        $url = route('main.clinics.form', $clinic->id);
        $page = $this->get($url)->assertOk()->assertSeeText('Отзыв номер 7')
            ->assertDontSeeText('Отзыв номер 1')->assertDontSee($user->email);
        $this->assertSame(7, $page->viewData('reviews')->total());
        $this->assertSame(6, $page->viewData('reviews')->count());
        $this->assertSame(3.71, $page->viewData('rating'));
        $this->assertStringEndsWith('reviews_page=2#reviews', $page->viewData('reviews')->url(2));
        $this->get($url . '?reviews_page=2')->assertOk()->assertSeeText('Отзыв номер 1')->assertDontSeeText('Отзыв номер 7');
    }

    public function test_staff_links_open_public_profiles_and_respect_workplace_history(): void
    {
        $clinic = $this->clinic();
        $other = $this->clinic(['name' => 'Другая площадка']);
        $shared = $this->doctor('Алексеева', $other);
        $legacy = $this->doctor('Борисова', $clinic);
        $ended = $this->doctor('Закончившая', $clinic);
        $suspended = $this->doctor('Приостановленная', $clinic);
        $moved = $this->doctor('Переведённая', $clinic);
        $foreign = $this->doctor('Посторонняя', $other);
        $clinic->doctors()->attach($shared, ['status' => ClinicDoctor::STATUS_ACTIVE]);
        $other->doctors()->attach($shared, ['status' => ClinicDoctor::STATUS_ACTIVE]);
        $clinic->doctors()->attach($ended, ['status' => ClinicDoctor::STATUS_ENDED]);
        $clinic->doctors()->attach($suspended, ['status' => ClinicDoctor::STATUS_SUSPENDED]);
        $other->doctors()->attach($moved, ['status' => ClinicDoctor::STATUS_ACTIVE]);

        $page = $this->get(route('main.clinics.form', $clinic->id))->assertOk()
            ->assertSeeText($shared->surname)->assertSeeText($legacy->surname);
        foreach ([$ended, $suspended, $moved, $foreign] as $excluded) {
            $page->assertDontSeeText($excluded->surname);
        }
        $staff = $page->viewData('staffDoctors');
        $this->assertSame(2, $staff->total());
        $this->assertSame([$shared->id, $legacy->id], $staff->getCollection()->pluck('id')->all());
        $this->assertSame(['id', 'name', 'profession', 'photo', 'initials', 'url'], array_keys($staff->items()[0]));
        $this->assertNull($staff->items()[0]['photo']);

        $profileUrl = route('main.doctors.form', ['doctor_id' => $shared->id]);
        $this->assertSame('/dictionary/doctors/' . $shared->id, parse_url($profileUrl, PHP_URL_PATH));
        $links = $this->pageXPath($page)->query('//*[@id="staff"]//a[@href]');
        $actualUrls = [];
        foreach ($links as $link) {
            $actualUrls[] = $link->getAttribute('href');
        }
        $this->assertContains($profileUrl, $actualUrls);
        $this->get($actualUrls[array_search($profileUrl, $actualUrls, true)])->assertOk()->assertSeeText($shared->surname);
        $this->get(route('main.doctors.form', ['doctor_id' => Doctor::query()->max('id') + 1]))->assertNotFound();
        $this->get(route('main.clinics.form', $other->id))->assertOk()->assertSeeText($shared->surname)
            ->assertSeeText($moved->surname)->assertSeeText($foreign->surname)->assertDontSeeText($legacy->surname);
        Http::assertNothingSent();
    }

    public function test_registration_workflow_doctors_do_not_gain_a_public_profile_through_a_clinic(): void
    {
        $clinic = $this->clinic();
        foreach ([
            [RegistrationRequest::TYPE_DOCTOR, RegistrationRequest::STATUS_APPROVED, 'Скрытая'],
            [RegistrationRequest::TYPE_PRIVATE_DOCTOR, RegistrationRequest::STATUS_PENDING, 'Частная'],
        ] as [$type, $state, $surname]) {
            $user = User::factory()->create();
            $doctor = $this->doctor($surname, $clinic, ['user_id' => $user->id]);
            $clinic->doctors()->attach($doctor, ['status' => ClinicDoctor::STATUS_ACTIVE]);
            RegistrationRequest::query()->create(['user_id' => $user->id, 'clinic_id' => $clinic->id, 'request_type' => $type, 'status' => $state]);
            $this->get(route('main.doctors.form', ['doctor_id' => $doctor->id]))->assertNotFound();
        }
        $page = $this->get(route('main.clinics.form', $clinic->id))->assertOk()
            ->assertDontSeeText('Скрытая')->assertDontSeeText('Частная');
        $this->assertSame(0, $page->viewData('staffDoctors')->total());
    }

    public function test_staff_and_review_pages_keep_each_others_page_and_link_to_the_correct_section(): void
    {
        $clinic = $this->clinic();
        foreach (range(1, 8) as $i) {
            $this->doctor(sprintf('Сотрудница %02d', $i), $clinic);
            $clinic->feedbacks()->create(['user_id' => User::factory()->create()->id, 'mark' => 4, 'description' => "Проверка отзыва $i"]);
        }
        $url = route('main.clinics.form', $clinic->id);
        $page = $this->get($url . '?staff_page=2&reviews_page=2')->assertOk()->assertSeeText('Сотрудница 07')
            ->assertDontSeeText('Сотрудница 06')->assertSeeText('Проверка отзыва 1')->assertDontSeeText('Проверка отзыва 8');
        $staff = $page->viewData('staffDoctors');
        $reviews = $page->viewData('reviews');
        $this->assertSame(8, $staff->total());
        $this->assertSame(2, $staff->count());
        foreach ([[$staff, 'staff_page', 'reviews_page', 'staff'], [$reviews, 'reviews_page', 'staff_page', 'reviews']] as [$pager, $own, $other, $section]) {
            $link = $pager->url(1);
            parse_str(parse_url($link, PHP_URL_QUERY), $parameters);
            $this->assertSame('1', $parameters[$own]);
            $this->assertSame('2', $parameters[$other]);
            $this->assertSame($section, parse_url($link, PHP_URL_FRAGMENT));
            $page->assertSee($link);
        }
    }

    public function test_feedback_requires_authentication_validates_rating_and_keeps_one_review_per_account(): void
    {
        $clinic = $this->clinic();
        $url = route('main.clinics.form.feedback-create', $clinic->id);
        $detail = route('main.clinics.form', $clinic->id);
        $this->post($url, ['mark' => 5])->assertForbidden();

        $this->actingAs(User::factory()->create());
        $this->get($detail)->assertOk()->assertViewHas('canReview', true);
        $this->post($url, ['mark' => 6, 'description' => ['invalid']])
            ->assertRedirect($detail . '#reviews')->assertSessionHasErrors(['mark', 'description'], null, 'clinicReview');
        $this->assertSame(0, $clinic->feedbacks()->count());

        $this->post($url, ['mark' => 4])->assertRedirect($detail . '#reviews')->assertSessionHas('clinicReviewSuccess');
        $this->post($url, ['mark' => 2])->assertRedirect($detail . '#reviews')
            ->assertSessionHasErrors(['review'], null, 'clinicReview');
        $this->assertSame(1, $clinic->feedbacks()->count());
        $this->assertEquals(4, $clinic->feedbacks()->value('mark'));
        $this->get($detail)->assertOk()->assertViewHas('hasReviewed', true)->assertViewHas('canReview', false);
    }

    public function test_system_and_removed_clinics_have_no_public_card(): void
    {
        $removed = $this->clinic(['deleted_at' => now()]);
        $this->get(route('main.clinics.form', 0))->assertNotFound();
        $this->get(route('main.clinics.form', $removed->id))->assertNotFound();
    }

    private function assertClinicMap(TestResponse $page, ?string $expectedUrl): void
    {
        $this->assertSame($expectedUrl, $page->viewData('mapEmbedUrl'));
        $xpath = $this->pageXPath($page);
        $card = '//*[contains(concat(" ", normalize-space(@class), " "), " cd-shell ")]';
        $frames = $xpath->query($card . '//iframe[starts-with(@src, "https://yandex.ru/map-widget/")]');
        $this->assertCount($expectedUrl === null ? 0 : 1, $frames);
        if ($expectedUrl !== null) {
            $this->assertSame($expectedUrl, $frames->item(0)->getAttribute('src'));
        }
        $links = $xpath->query($card . '//a[starts-with(@href, "https://yandex.ru/maps") or starts-with(@href, "https://yandex.ru/map-widget/")]');
        $this->assertCount(0, $links);
    }

    private function pageXPath(TestResponse $page): \DOMXPath
    {
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function doctor(string $surname, Clinic $clinic, array $attributes = []): Doctor
    {
        return Doctor::factory()->create(array_merge([
            'surname' => $surname, 'name' => 'Анна', 'patronym' => null,
            'profession' => 'Психиатр', 'clinic_id' => $clinic->id,
        ], $attributes));
    }

    private function clinic(array $attributes = []): Clinic
    {
        return Clinic::query()->create(array_merge([
            'name' => 'Клиника для проверки карточки',
            'city' => 'Томск',
            'address' => 'ул. Тестовая, 1',
            'registration_status' => 'active',
            'clinic_type' => Clinic::TYPE_OUTPATIENT,
        ], $attributes));
    }

    private function media(Clinic $clinic, string $collection, string $file, bool $webp = false)
    {
        return $clinic->media()->create([
            'collection_name' => $collection, 'name' => pathinfo($file, PATHINFO_FILENAME), 'file_name' => $file,
            'disk' => 'public', 'mime_type' => str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg',
            'size' => 20, 'manipulations' => [], 'custom_properties' => [],
            'generated_conversions' => $webp ? ['webp' => true] : [], 'responsive_images' => [],
        ]);
    }
}
