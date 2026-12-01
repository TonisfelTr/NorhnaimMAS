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

class BlogSpatieGalleryTest extends TestCase
{
    use RefreshDatabase;

    private function payload(TopicsCategory $category, array $extras = []): array
    {
        return array_merge([
            'name' => 'Публикация с галереей фотографий',
            'topics_category_id' => $category->id,
            'description' => 'Тема с фотографиями, сохранёнными через Spatie Media Library.',
            'content' => 'Подробный материал по теме, сопровождаемый несколькими изображениями.',
        ], $extras);
    }

    public function test_cover_and_gallery_can_coexist_without_replacing_each_other(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
        $category = TopicsCategory::query()->create(['name' => 'Новости']);
        $this->post(route('main.blog.store'), $this->payload($category, [
            'cover' => UploadedFile::fake()->image('cover.jpg', 900, 600),
            'gallery' => [
                UploadedFile::fake()->image('a.jpg', 900, 600),
                UploadedFile::fake()->image('b.png', 900, 600),
            ],
            'gallery_sort' => 'n1,n0',
        ]))->assertRedirect();
        $topic = Topic::query()->firstOrFail();
        $cover = $topic->getFirstMedia('blog_cover');
        $gallery = $topic->getMedia('blog_gallery');
        $this->assertNotNull($cover);
        $this->assertCount(2, $gallery);
        $this->assertSame('public', $cover->disk);
        $this->assertSame('public', $gallery->first()->disk);
        $this->assertSame(['b.png', 'a.jpg'], $gallery->pluck('file_name')->map(fn ($name) => str_ends_with($name, '.png') ? 'b.png' : 'a.jpg')->all());
        $this->get(route('main.blog.topic', $topic->id))->assertOk()
            ->assertSee('data-nh-blog-gallery', false)
            ->assertSee($cover->getUrl(), false)
            ->assertSee($gallery[0]->getUrl(), false);
        $this->get(route('main.blog'))->assertOk()->assertSee($cover->getUrl(), false);
    }

    public function test_edit_gallery_reorders_removes_and_keeps_cover(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user);
        $category = TopicsCategory::query()->create(['name' => 'Обсуждения']);
        $topic = Topic::query()->create($this->payload($category) + ['user_id' => $user->id]);
        $cover = $topic->addMedia(UploadedFile::fake()->image('cover.jpg'))->toMediaCollection('blog_cover', 'public');
        $first = $topic->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('blog_gallery', 'public');
        $second = $topic->addMedia(UploadedFile::fake()->image('b.jpg'))->toMediaCollection('blog_gallery', 'public');
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'gallery' => [UploadedFile::fake()->image('c.png')],
            'remove_gallery' => [$first->id],
            'gallery_sort' => 'n0,e'.$second->id,
        ]))->assertRedirect();
        $fresh = $topic->fresh();
        $this->assertSame($cover->id, $fresh->getFirstMedia('blog_cover')->id);
        $gallery = $fresh->getMedia('blog_gallery');
        $this->assertCount(2, $gallery);
        $this->assertSame($second->id, $gallery[1]->id);
        $this->assertNull(\Spatie\MediaLibrary\MediaCollections\Models\Media::query()->find($first->id));
    }

    public function test_gallery_rejects_foreign_ids_and_overflow_without_writes(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $outsider = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Статьи']);
        $topic = Topic::query()->create($this->payload($category) + ['user_id' => $owner->id]);
        $other = Topic::query()->create($this->payload($category) + ['user_id' => $owner->id]);
        $foreign = $other->addMedia(UploadedFile::fake()->image('foreign.jpg'))->toMediaCollection('blog_gallery', 'public');
        $this->actingAs($outsider);
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'gallery' => [UploadedFile::fake()->image('denied.jpg')],
        ]))->assertForbidden();
        $this->actingAs($owner);
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'remove_gallery' => [$foreign->id],
        ]))->assertSessionHasErrors('remove_gallery');
        $this->assertCount(0, $topic->fresh()->getMedia('blog_gallery'));
        $this->assertCount(1, $other->fresh()->getMedia('blog_gallery'));
        $this->post(route('main.blog.store'), $this->payload($category, [
            'gallery' => array_map(fn ($i) => UploadedFile::fake()->image('test'.$i.'.jpg'), range(1, 11)),
        ]))->assertSessionHasErrors('gallery');
        $this->post(route('main.blog.store'), $this->payload($category, [
            'gallery' => [UploadedFile::fake()->createWithContent('payload.svg', '<svg><script>alert(1)</script></svg>')],
        ]))->assertSessionHasErrors('gallery.0');
    }
}
