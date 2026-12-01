<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\TopicsCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_read_empty_blog_but_cannot_publish(): void
    {
        $this->withoutVite();
        $this->get(route('main.blog'))->assertOk()->assertSee('Создать тему');
        $this->post(route('main.blog.store'), $this->topicData(1))->assertRedirect('/');
        $this->assertDatabaseCount('topics', 0);
    }

    public function test_verified_author_can_create_edit_and_delete_own_topic(): void
    {
        $this->withoutVite();
        $category = TopicsCategory::query()->create(['name' => 'Общие вопросы']);
        $author = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($author);
        $this->get(route('main.blog.create'))->assertOk();
        $this->post(route('main.blog.store'), $this->topicData($category->id))->assertRedirect();
        $topic = Topic::query()->firstOrFail();
        $this->assertSame($author->id, $topic->user_id);
        $this->assertSame('Рабочее обсуждение', $topic->name);
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertSee('Рабочее обсуждение');
        $this->put(route('main.blog.update', $topic->id), $this->topicData($category->id, 'Обновлённое обсуждение'))
            ->assertRedirect(route('main.blog.topic', $topic->id));
        $this->assertSame('Обновлённое обсуждение', $topic->fresh()->name);
        $this->delete(route('main.blog.destroy', $topic->id))->assertRedirect(route('main.blog'));
        $this->assertDatabaseMissing('topics', ['id' => $topic->id]);
    }

    public function test_other_user_cannot_edit_or_delete_topic_or_comment(): void
    {
        $this->withoutVite();
        $category = TopicsCategory::query()->create(['name' => 'Общие вопросы']);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $topic = Topic::query()->create($this->topicData($category->id) + ['user_id' => $owner->id]);
        $comment = TopicComment::query()->create(['topic_id' => $topic->id, 'user_id' => $owner->id, 'body' => 'Комментировал владелец']);

        $this->actingAs($other);
        $this->get(route('main.blog.edit', $topic->id))->assertForbidden();
        $this->put(route('main.blog.update', $topic->id), $this->topicData($category->id, 'Попытка смены имени'))->assertForbidden();
        $this->delete(route('main.blog.destroy', $topic->id))->assertForbidden();
        $this->delete(route('main.blog.comments.destroy', [$topic->id, $comment->id]))->assertForbidden();
        $this->assertDatabaseHas('topics', ['id' => $topic->id, 'name' => 'Рабочее обсуждение']);
        $this->assertDatabaseHas('topic_comments', ['id' => $comment->id]);
    }

    public function test_discussion_filters_and_xss_escaping(): void
    {
        $this->withoutVite();
        $category = TopicsCategory::query()->create(['name' => 'Новости']);
        $otherCategory = TopicsCategory::query()->create(['name' => 'Другие']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user);
        $topic = Topic::query()->create([
            'name' => 'Важная тема', 'description' => 'Описание достаточно длинное',
            'content' => 'Привет. <script>alert(1)</script> И вот ещё несколько строк с вопросом и предложением.',
            'topics_category_id' => $category->id, 'user_id' => $user->id,
        ]);
        Topic::query()->create($this->topicData($otherCategory->id) + ['user_id' => $user->id]);
        $this->get(route('main.blog').'?search=Важная&category='.$category->id)
            ->assertOk()->assertSee('Важная тема')->assertDontSee('Рабочее обсуждение');
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
        $this->post(route('main.blog.comments.store', $topic->id), ['body' => '<img src=x onerror=alert(1)> Мой ответ'])
            ->assertRedirect(route('main.blog.topic', $topic->id).'#discussion');
        $this->assertDatabaseHas('topic_comments', ['topic_id' => $topic->id, 'user_id' => $user->id]);
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
    }

    public function test_unverified_account_and_bad_category_cannot_publish(): void
    {
        $this->withoutVite();
        $category = TopicsCategory::query()->create(['name' => 'Общие вопросы']);
        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified);
        $this->post(route('main.blog.store'), $this->topicData($category->id))->assertForbidden();
        $verified = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($verified);
        $this->post(route('main.blog.store'), $this->topicData(999999))->assertSessionHasErrors('topics_category_id');
        $this->assertDatabaseCount('topics', 0);
    }

    private function topicData(int $categoryId, string $name = 'Рабочее обсуждение'): array
    {
        return [
            'name' => $name,
            'topics_category_id' => $categoryId,
            'description' => 'Это описание нашего профессионального обсуждения.',
            'content' => 'Делюсь своим опытом и хочу узнать мнение коллег о рабочем процессе.',
        ];
    }
}
