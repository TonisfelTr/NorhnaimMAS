<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\TopicCommentVote;
use App\Models\TopicRating;
use App\Models\TopicsCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogRatingsThreadsTest extends TestCase
{
    use RefreshDatabase;

    private function usersAndTopic(): array
    {
        $writer = User::factory()->create(['email_verified_at' => now()]);
        $reader = User::factory()->create(['email_verified_at' => now()]);
        $category = TopicsCategory::query()->create(['name' => 'Практика']);
        $topic = Topic::query()->create([
            'name' => 'Подробный разбор случая',
            'description' => 'Как принимать решения в медицинской практике',
            'content' => 'Это развёрнутая тема для совместного профессионального обсуждения.',
            'topics_category_id' => $category->id,
            'user_id' => $writer->id,
        ]);
        return [$writer, $reader, $topic];
    }

    public function test_topic_stars_are_unique_editable_and_author_cannot_rate_own_topic(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $url = route('main.blog.ratings.store', $topic->id);
        $this->actingAs($writer)->post($url, ['stars' => 5])->assertForbidden();
        $this->actingAs($reader)->post($url, ['stars' => 6])->assertSessionHasErrors('stars');
        $this->post($url, ['stars' => 4])->assertRedirect(route('main.blog.topic', $topic->id).'#topic-rating');
        $this->post($url, ['stars' => 5])->assertRedirect();
        $this->assertSame(1, TopicRating::query()->where('topic_id', $topic->id)->count());
        $this->assertSame(5, (int) TopicRating::query()->firstOrFail()->stars);
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertSee('Рейтинг публикации');
        $this->get(route('main.blog'))->assertOk()->assertSee('5,0');
    }

    public function test_nested_replies_stop_at_fifth_level_and_keep_reply_target(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $this->actingAs($reader);
        $url = route('main.blog.comments.store', $topic->id);
        $this->post($url, ['body' => 'Корневой комментарий'])->assertRedirect(route('main.blog.topic', $topic->id).'#discussion');
        $chain = [TopicComment::query()->firstOrFail()];

        for ($depth = 2; $depth <= 7; $depth++) {
            $this->post($url, ['body' => 'Ответ на уровне '.$depth, 'reply_to_id' => end($chain)->id])
                ->assertRedirect();
            $chain[] = TopicComment::query()->orderByDesc('id')->firstOrFail();
        }
        $this->assertSame([1, 2, 3, 4, 5, 5, 5], array_map(fn ($c) => (int) $c->depth, $chain));
        $this->assertSame($chain[3]->id, $chain[5]->parent_id);
        $this->assertSame($chain[4]->id, $chain[5]->reply_to_id);
        $this->assertSame($chain[3]->id, $chain[6]->parent_id);
        $this->assertSame($chain[5]->id, $chain[6]->reply_to_id);

        $html = $this->get(route('main.blog.topic', $topic->id))->assertOk()->getContent();
        $this->assertStringContainsString('Ответ на уровне 7', $html);
        $this->assertStringContainsString('data-comment-depth="5"', $html);
        $this->assertStringNotContainsString('data-comment-depth="6"', $html);
    }

    public function test_cross_topic_replies_are_denied_and_old_comments_remain_roots(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $category = $topic->topics_category_id;
        $other = Topic::query()->create([
            'name' => 'Вторая тема обсуждения', 'description' => 'Другая категория вопросов',
            'content' => 'Отдельное содержание для следующей публикации и дискуссии',
            'topics_category_id' => $category, 'user_id' => $writer->id,
        ]);
        $foreign = TopicComment::query()->create(['topic_id' => $other->id, 'user_id' => $writer->id, 'body' => 'Другой разговор']);
        $this->actingAs($reader)->post(route('main.blog.comments.store', $topic->id), [
            'body' => 'Попытка чужой вложенности', 'reply_to_id' => $foreign->id,
        ])->assertNotFound();
        $this->assertDatabaseCount('topic_comments', 1);
        $this->assertNull($foreign->fresh()->parent_id);
        $this->assertSame(1, (int) $foreign->fresh()->depth);
    }

    public function test_comment_votes_are_reversible_unique_and_cannot_rate_own(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $comment = $topic->comments()->create(['user_id' => $writer->id, 'body' => 'Комментарий автора']);
        $url = route('main.blog.comments.vote', ['topic_id' => $topic->id, 'comment' => $comment->id]);
        $this->actingAs($writer)->post($url, ['value' => 1])->assertForbidden();
        $this->actingAs($reader)->post($url, ['value' => 9])->assertSessionHasErrors('value');
        $this->post($url, ['value' => 1])->assertRedirect();
        $this->post($url, ['value' => -1])->assertRedirect();
        $this->assertSame(1, TopicCommentVote::query()->count());
        $this->assertSame(-1, (int) TopicCommentVote::query()->firstOrFail()->value);
        $this->get(route('main.blog.topic', $topic->id))->assertOk()->assertSee('nh-thread-comment__score');
        $this->post($url, ['value' => 0])->assertRedirect();
        $this->assertDatabaseCount('topic_comment_votes', 0);
    }

    public function test_soft_deleted_comment_keeps_replies_but_cannot_be_voted_or_replied_to(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $first = $topic->comments()->create(['user_id' => $writer->id, 'body' => 'Корень']);
        $second = $topic->comments()->create([
            'user_id' => $reader->id, 'body' => 'Ответ', 'parent_id' => $first->id,
            'reply_to_id' => $first->id, 'depth' => 2,
        ]);
        $this->actingAs($writer)->delete(route('main.blog.comments.destroy', [$topic->id, $first->id]))->assertRedirect();
        $this->assertSoftDeleted('topic_comments', ['id' => $first->id]);
        $this->get(route('main.blog.topic', $topic->id))->assertOk()
            ->assertSee('Комментарий удалён. Ответы сохранены.')
            ->assertSee('Ответ');
        $this->actingAs($reader)->post(route('main.blog.comments.vote', [$topic->id, $first->id]), ['value' => 1])->assertNotFound();
        $this->post(route('main.blog.comments.store', $topic->id), ['reply_to_id' => $first->id, 'body' => 'Поздний ответ'])->assertNotFound();
        $this->assertSame(2, TopicComment::query()->withTrashed()->count());
    }

    public function test_unverified_user_cannot_rate_or_vote_and_guest_can_read(): void
    {
        $this->withoutVite();
        [$writer, $reader, $topic] = $this->usersAndTopic();
        $comment = $topic->comments()->create(['user_id' => $writer->id, 'body' => 'Проверяем права']);
        $this->get(route('main.blog.topic', $topic->id))->assertOk();
        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->post(route('main.blog.ratings.store', $topic->id), ['stars' => 5])->assertForbidden();
        $this->post(route('main.blog.comments.vote', [$topic->id, $comment->id]), ['value' => 1])->assertForbidden();
        $this->assertDatabaseCount('topic_ratings', 0);
        $this->assertDatabaseCount('topic_comment_votes', 0);
    }
}
