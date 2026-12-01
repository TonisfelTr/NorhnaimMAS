<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Topic;
use App\Models\TopicsCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BlogInlineMediaTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST = '41ec35ec-d292-4efb-9a7b-7953f6b4ce01';
    private const SECOND = '41ec35ec-d292-4efb-9a7b-7953f6b4ce02';
    private const THIRD = '41ec35ec-d292-4efb-9a7b-7953f6b4ce03';

    public function test_image_and_carousel_appear_between_their_actual_paragraphs_and_are_stored_through_spatie(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Технические вопросы']);
        $content = 'Первый абзац с иллюстрацией.' . "\n\n" .
            '[[nh-image:new-'.self::FIRST.']]' . "\n\n" .
            'Второй абзац с каруселью.' . "\n\n" .
            '[[nh-carousel:new-'.self::SECOND.',new-'.self::THIRD.']]' . "\n\n" .
            'Заключительный абзац.';

        $this->actingAs($author)->post(route('main.blog.store'), [
            'name' => 'Иллюстрация и галерея в материале',
            'topics_category_id' => $category->id,
            'description' => 'Проверяем расположение медиа непосредственно в тексте статьи.',
            'content' => $content,
            'inline_media' => [
                self::FIRST => UploadedFile::fake()->image('photo-a.jpg', 600, 400),
                self::SECOND => UploadedFile::fake()->image('photo-b.png', 600, 400),
                self::THIRD => UploadedFile::fake()->image('photo-c.jpg', 600, 400),
            ],
        ])->assertRedirect();
        $topic = Topic::query()->latest('id')->firstOrFail();
        $this->assertSame(3, $topic->getMedia('blog_inline')->count());
        $this->assertStringNotContainsString('new-'.self::FIRST, $topic->getRawOriginal('content'));
        $this->assertMatchesRegularExpression('/\[\[nh-image:\d+\]\]/', $topic->getRawOriginal('content'));
        $this->assertMatchesRegularExpression('/\[\[nh-carousel:\d+,\d+\]\]/', $topic->getRawOriginal('content'));
        $response = $this->get(route('main.blog.topic', $topic->id))->assertOk();
        $html = $response->getContent();
        $one = strpos($html, 'Первый абзац с иллюстрацией.');
        $image = strpos($html, 'class="nh-blog-inline-image"');
        $two = strpos($html, 'Второй абзац с каруселью.');
        $carousel = strpos($html, 'class="nh-blog-gallery nh-blog-inline-carousel"');
        $three = strpos($html, 'Заключительный абзац.');
        foreach ([$one, $image, $two, $carousel, $three] as $position) $this->assertNotFalse($position);
        $this->assertTrue($one < $image && $image < $two && $two < $carousel && $carousel < $three);
        $this->assertStringNotContainsString('new-'.self::SECOND, $html);
    }

    public function test_other_posts_media_cannot_be_embedded_and_failed_request_does_not_change_topic(): void
    {
        Storage::fake('public');
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Обсуждения']);
        $ownerTopic = Topic::query()->create(['user_id' => $author->id, 'topics_category_id' => $category->id,
            'name' => 'Первая тема', 'description' => 'Описание первой темы', 'content' => 'Контент первой темы']);
        $otherTopic = Topic::query()->create(['user_id' => $author->id, 'topics_category_id' => $category->id,
            'name' => 'Вторая тема', 'description' => 'Описание второй темы', 'content' => 'Контент второй темы']);
        $media = $ownerTopic->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('blog_inline', 'public');
        $this->actingAs($author)->put(route('main.blog.update', $otherTopic->id), [
            'name' => 'Тема без чужого изображения',
            'topics_category_id' => $category->id,
            'description' => 'Описание обновляемой темы',
            'content' => 'Новый текст.' . "\n\n" . '[[nh-image:'.$media->id.']]'
        ])->assertSessionHasErrors(['content']);
        $this->assertSame('Контент второй темы', $otherTopic->fresh()->getRawOriginal('content'));
    }

    public function test_missing_uploaded_file_from_restored_local_draft_is_rejected(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Вопросы']);
        $this->actingAs($user)->post(route('main.blog.store'), [
            'name' => 'Вопрос с фотографией', 'topics_category_id' => $category->id,
            'description' => 'Проверка отсутствующего файла из черновика',
            'content' => 'Вступление к материалу.' . "\n\n" . '[[nh-image:new-'.self::FIRST.']]'
        ])->assertSessionHasErrors(['content']);
        $this->assertDatabaseCount('topics', 0);
    }
}
