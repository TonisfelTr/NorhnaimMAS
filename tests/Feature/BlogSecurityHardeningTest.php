<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Topic;
use App\Models\TopicsCategory;
use App\Models\User;
use App\Support\BlogContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

final class BlogSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_html_and_markdown_are_sanitized_even_if_legacy_html_or_obfuscated_links_are_used(): void
    {
        $input = '<p onclick="alert(1)">Безопасный текст</p>'.
            '<svg onload="alert(1)"><foreignObject>SVG</foreignObject></svg>'.
            '<img src=x onerror=alert(1)>'.
            '<script>alert(1)</script>'.
            '<a href="javascript:alert(1)" onmouseover="alert(1)">Нажать</a>'.
            '<a href="https://example.com" onclick="alert(1)">Обычная ссылка</a>';
        $html = BlogContent::render($input);
        $this->assertStringContainsString('Безопасный текст', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringNotContainsString('onmouseover=', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="https://example.com"', $html);

        $markdown = BlogContent::render('**Текст** [опасная](javascript:alert(1)) ![картинка](https://evil.example/x.svg)');
        $this->assertStringContainsString('<strong>Текст</strong>', $markdown);
        $this->assertStringNotContainsString('<img', $markdown);
        $this->assertStringNotContainsString('href="javascript:', $markdown);
        $this->assertStringContainsString('<u>Подчёркнуто</u>', BlogContent::render('Текст <u>Подчёркнуто</u>'));
        $obfuscated = BlogContent::render('<p><a href="jav&#x61;script:alert(1)">A</a><a href="//evil.example">B</a><a href="/&#92;evil.example">C</a><a href="/blog">D</a></p>');
        $this->assertSame(1, substr_count($obfuscated, 'href='));
        $this->assertStringContainsString('href="/blog"', $obfuscated);
    }

    public function test_blog_responses_expose_security_headers_without_modifying_other_sections(): void
    {
        $this->withoutVite();
        $response = $this->get(route('main.blog'));
        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString("object-src 'none'", $response->headers->get('Content-Security-Policy', ''));
    }

    public function test_php_disguised_as_a_jpeg_cannot_create_a_public_topic(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Безопасность']);
        $this->actingAs($user)->post(route('main.blog.store'), $this->validTopicData($category) + [
            'cover' => UploadedFile::fake()->createWithContent('attack.jpg', '<?php echo "EXECUTED"; ?>'),
        ])->assertSessionHasErrors(['cover']);
        $this->assertDatabaseCount('topics', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_search_treats_sql_metacharacters_as_plain_input(): void
    {
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Обсуждения']);
        Topic::query()->create($this->validTopicData($category) + ['user_id' => $author->id]);
        $response = $this->get(route('main.blog', ['search' => "x%' OR 1=1 --"]));
        $response->assertOk()->assertDontSee('Тема для проверки безопасности');
        $this->assertDatabaseCount('topics', 1);
    }

    public function test_executable_markup_in_comment_is_displayed_only_as_text(): void
    {
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $reader = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Комментарии']);
        $topic = Topic::query()->create($this->validTopicData($category) + ['user_id' => $author->id]);
        $payload = '<img src=x onerror=alert(1)>';
        $this->actingAs($reader)->post(route('main.blog.comments.store', $topic->id), [
            'body' => $payload,
        ])->assertRedirect();
        $page = $this->get(route('main.blog.topic', $topic->id))->assertOk()->getContent();
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $page);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $page);
    }

    public function test_another_author_cannot_update_or_replace_a_topics_media(): void
    {
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Доступ']);
        $topic = Topic::query()->create($this->validTopicData($category) + ['user_id' => $author->id]);
        $this->actingAs($other)->put(route('main.blog.update', $topic->id),
            array_merge($this->validTopicData($category), ['content' => 'Подмена публикации!'])
        )->assertForbidden();
        $this->assertSame('Достаточно длинный безопасный текст публикации для всех проверок.',
            $topic->fresh()->getRawOriginal('content'));
    }

    public function test_jpeg_is_reencoded_without_trailing_payload_or_exif_metadata(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('GD required by Laravel UploadedFile::fake()->image');
        Storage::fake('public');
        $this->withoutVite();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Изображения']);
        $file = UploadedFile::fake()->image('photo.jpg', 320, 240);
        $path = $file->getRealPath();
        $original = file_get_contents($path);
        // A JPEG APP1 Exif segment containing a private description.
        $metadata = "Exif\0\0"."II\x2a\0\x08\0\0\0"."\0\0\0\0\0\0".'PRIVATE_METADATA_SENTINEL';
        file_put_contents($path, substr($original, 0, 2)."\xff\xe1".pack('n', strlen($metadata)+2).$metadata.substr($original, 2)."\nTRAILING_PAYLOAD_SENTINEL");
        clearstatcache(true, $path);
        $this->actingAs($user)->post(route('main.blog.store'), $this->validTopicData($category) + [
            'cover' => $file,
        ])->assertRedirect();
        $topic = Topic::query()->firstOrFail();
        $media = $topic->getFirstMedia('blog_cover');
        $this->assertNotNull($media);
        $binary = file_get_contents($media->getPath());
        $this->assertIsString($binary);
        $this->assertStringNotContainsString('TRAILING_PAYLOAD_SENTINEL', $binary);
        $this->assertStringNotContainsString('PRIVATE_METADATA_SENTINEL', $binary);
        $this->assertStringNotContainsString("Exif\0\0", $binary);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->file($media->getPath()));
    }

    public function test_files_added_before_failed_db_transaction_are_removed_from_public_storage(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('GD required by Laravel UploadedFile::fake()->image');
        Storage::fake('public');
        $this->withoutVite();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Компенсация']);
        $uuid = 'bd3c14d3-e161-4e15-945c-0ac617bbb76b';
        $content = "Абзац для проверки возврата файлов.\n\n[[nh-image:new-".$uuid.']]';
        $this->withoutExceptionHandling();
        $simulate = true;
        Topic::updated(static function (Topic $topic) use (&$simulate): void {
            if ($simulate && str_contains((string) $topic->getRawOriginal('content'), '[[nh-image:new-')) {
                throw new \RuntimeException('Simulated DB failure after image upload');
            }
        });
        try {
            $this->actingAs($user)->post(route('main.blog.store'), array_merge($this->validTopicData($category), [
                'content' => $content,
                'inline_media' => [$uuid => UploadedFile::fake()->image('inline.jpg', 320, 240)],
            ]));
            $this->fail('A simulated transaction failure was expected');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated DB failure after image upload', $error->getMessage());
        } finally {
            $simulate = false;
        }
        $this->assertDatabaseCount('topics', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_failed_update_preserves_old_cover_gallery_and_inline_files(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Откат медиа']);
        $topic = Topic::query()->create($this->validTopicData($category) + ['user_id' => $user->id]);
        $cover = $topic->addMedia(UploadedFile::fake()->image('old-cover.jpg', 320, 240))->toMediaCollection('blog_cover', 'public');
        $gallery = $topic->addMedia(UploadedFile::fake()->image('old-gallery.jpg', 320, 240))->toMediaCollection('blog_gallery', 'public');
        $inline = $topic->addMedia(UploadedFile::fake()->image('old-inline.png', 320, 240))->toMediaCollection('blog_inline', 'public');
        $original = 'Старая статья и ее фотография.' . "\n\n" . '[[nh-image:'.$inline->id.']]';
        $topic->update(['content' => $original]);
        $oldFiles = Storage::disk('public')->allFiles();
        sort($oldFiles);
        $active = true;
        Media::creating(static function (Media $media) use (&$active): void {
            // Fail on the new cover AFTER inline and gallery writes/removals.
            if ($active && $media->collection_name === 'blog_cover') {
                throw new \RuntimeException('Simulated cover write failure');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user)->put(route('main.blog.update', $topic->id), array_merge($this->validTopicData($category), [
                'content' => 'Новая статья без прежней фотографии.',
                'remove_gallery' => [$gallery->id],
                'gallery_sort' => 'n0',
                'gallery' => [UploadedFile::fake()->image('new-gallery.jpg', 320, 240)],
                'cover' => UploadedFile::fake()->image('new-cover.png', 320, 240),
            ]));
            $this->fail('A simulated failure was expected');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated cover write failure', $error->getMessage());
        } finally {
            $active = false;
        }
        $fresh = $topic->fresh();
        $this->assertSame($original, $fresh->getRawOriginal('content'));
        $this->assertSame($cover->id, $fresh->getFirstMedia('blog_cover')->id);
        $this->assertSame($gallery->id, $fresh->getFirstMedia('blog_gallery')->id);
        $this->assertSame($inline->id, $fresh->getFirstMedia('blog_inline')->id);
        $files = Storage::disk('public')->allFiles();
        sort($files);
        $this->assertSame($oldFiles, $files);
    }

    public function test_destroy_removes_media_rows_and_files_from_all_collections(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Удаление']);
        $topic = Topic::query()->create($this->validTopicData($category) + ['user_id' => $user->id]);
        $ids = [];
        foreach (['blog_cover', 'blog_gallery', 'blog_inline'] as $collection) {
            $ids[] = $topic->addMedia(UploadedFile::fake()->image('photo.png', 320, 240))->toMediaCollection($collection, 'public')->id;
        }
        $this->actingAs($user)->delete(route('main.blog.destroy', $topic->id))->assertRedirect(route('main.blog'));
        $this->assertNull(Topic::query()->find($topic->id));
        $this->assertSame(0, Media::query()->whereIn('id', $ids)->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_stored_title_description_and_body_do_not_inject_active_markup(): void
    {
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Безопасные данные']);
        $topic = Topic::query()->create(array_merge($this->validTopicData($category), [
            'user_id' => $author->id,
            'name' => 'Тема <img src=x onerror=alert(11)>',
            'description' => 'Описание <svg onload=alert(22)>',
            'content' => '<p>Безопасный абзац</p><img src=x onerror=alert(33)><a href="javascript:alert(44)">ссылка</a>',
        ]));
        foreach ([route('main.blog'), route('main.blog.topic', $topic->id)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<img src=x onerror=alert(11)>', $html);
            $this->assertStringNotContainsString('<svg onload=alert(22)>', $html);
            $this->assertStringNotContainsString('<img src=x onerror=alert(33)>', $html);
            $this->assertStringNotContainsString('href="javascript:alert(44)"', $html);
        }
    }

    public function test_newlines_and_adjacent_media_markers_preserve_text_and_owned_media(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Размещение фото']);
        $a = '11111111-2222-4333-8444-555555555555';
        $b = '11111111-2222-4333-8444-666666666666';
        $text = "Начало текста.\r\n[[nh-image:new-{$a}]]Средний абзац.\r\n[[nh-image:new-{$b}]]\r\nКонец текста.";
        $this->actingAs($author)->post(route('main.blog.store'), array_merge($this->validTopicData($category), [
            'content' => $text,
            'inline_media' => [$a => UploadedFile::fake()->image('first.jpg', 320, 240), $b => UploadedFile::fake()->image('second.png', 320, 240)],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $topic = Topic::query()->firstOrFail();
        $media = $topic->getMedia('blog_inline');
        $this->assertCount(2, $media);
        $html = \App\Support\BlogInlineMedia::render($topic);
        $needles = ['Начало текста.', $media[0]->getUrl(), 'Средний абзац.', $media[1]->getUrl(), 'Конец текста.'];
        $position = -1;
        foreach ($needles as $needle) {
            $next = strpos($html, $needle);
            $this->assertNotFalse($next);
            $this->assertGreaterThan($position, $next);
            $position = $next;
        }
    }

    public function test_array_search_input_and_nul_character_do_not_break_query(): void
    {
        $this->withoutVite();
        $this->get(route('main.blog', ['search' => ['x'], 'author' => ['y'], 'category' => ['z']]))->assertOk();
        $this->get(route('main.blog', ['search' => "text\0after"]))->assertOk();
    }

    public function test_bad_inline_reference_in_json_submission_is_rejected_without_writes(): void
    {
        Storage::fake('public');
        $author = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Маркеры']);
        $this->actingAs($author)->postJson(route('main.blog.store'), array_merge($this->validTopicData($category), [
            'content' => 'Текст перед вставкой [[nh-image:999999999]] и текст после.',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['content']);
        $this->assertDatabaseCount('topics', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function validTopicData(TopicsCategory $category): array
    {
        return [
            'topics_category_id' => $category->id,
            'name' => 'Тема для проверки безопасности',
            'description' => 'Проверяем безопасную загрузку и сохранение изображений.',
            'content' => 'Достаточно длинный безопасный текст публикации для всех проверок.',
        ];
    }
}
