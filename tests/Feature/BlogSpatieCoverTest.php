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

class BlogSpatieCoverTest extends TestCase
{
    use RefreshDatabase;

    private function payload(TopicsCategory $category, array $extra = []): array
    {
        return array_merge([
            'name' => 'Изображение к теме блога',
            'topics_category_id' => $category->id,
            'description' => 'Демонстрационная публикация с фотографией и описанием.',
            'content' => 'Содержимое публикации с достаточным количеством символов.',
        ], $extra);
    }

    public function test_create_replace_remove_and_public_display(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Обсуждения']);
        $this->actingAs($user);
        $this->post(route('main.blog.store'), $this->payload($category, [
            'cover' => UploadedFile::fake()->image('photo.jpg', 900, 600),
        ]))->assertRedirect();
        $topic = Topic::query()->firstOrFail();
        $media = $topic->getFirstMedia('blog_cover');
        $this->assertNotNull($media);
        $this->assertSame('public', $media->disk);
        Storage::disk('public')->assertExists($media->getPathRelativeToRoot());
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertSee($media->getUrl(), false);
        $this->get(route('main.blog'))->assertOk()->assertSee($media->getUrl(), false);
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'cover' => UploadedFile::fake()->image('new.png', 1000, 700),
        ]))->assertRedirect();
        $this->assertSame(1, $topic->fresh()->getMedia('blog_cover')->count());
        $this->assertNotSame($media->id, $topic->fresh()->getFirstMedia('blog_cover')->id);
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'remove_cover' => '1',
        ]))->assertRedirect();
        $this->assertSame(0, $topic->fresh()->getMedia('blog_cover')->count());
    }

    public function test_rejects_untrusted_upload_and_foreign_update(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $outsider = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Новости']);
        $topic = Topic::query()->create($this->payload($category) + ['user_id' => $owner->id]);
        $this->actingAs($outsider);
        $this->put(route('main.blog.update', $topic->id), $this->payload($category, [
            'cover' => UploadedFile::fake()->image('foreign.jpg'),
        ]))->assertForbidden();
        $this->actingAs($owner);
        $this->post(route('main.blog.store'), $this->payload($category, [
            'cover' => UploadedFile::fake()->createWithContent('script.svg', '<svg><script>alert(1)</script></svg>'),
        ]))->assertSessionHasErrors('cover');
        $this->assertSame(0, $topic->getMedia('blog_cover')->count());
    }
}
