<?php

declare(strict_types=1);

namespace App\Http\Controllers\Main;

use App\Http\Controllers\Controller;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\TopicCommentVote;
use App\Models\TopicRating;
use App\Models\TopicsCategory;
use App\Models\User;
use App\Support\BlogInlineMedia;
use App\Support\BlogMediaJournal;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BlogController extends Controller
{
    public function list(Request $request, ?int $category_id = null): View
    {
        $categories = TopicsCategory::query()->orderBy('name')->get();
        $categoryInput = $request->query('category');
        $selectedCategoryId = $category_id ?? (is_scalar($categoryInput) ? (filter_var($categoryInput, FILTER_VALIDATE_INT) ?: null) : null);
        $selectedCategory = $selectedCategoryId ? $categories->firstWhere('id', $selectedCategoryId) : null;

        if ($selectedCategoryId && ! $selectedCategory) {
            abort(404);
        }

        $searchInput = $request->query('search', '');
        $search = is_string($searchInput) ? mb_substr(trim(str_replace("\0", '', $searchInput)), 0, 100) : '';
        $authorInput = $request->query('author', '');
        $author = is_string($authorInput) ? mb_substr(trim(str_replace("\0", '', $authorInput)), 0, 100) : '';
        $dateFrom = $this->validDate($request->query('date_from'));
        $dateTo = $this->validDate($request->query('date_to'));
        $sort = $request->query('sort') === 'oldest' ? 'oldest' : 'latest';

        $query = Topic::query()
            ->with(['topics_category', 'user', 'media'])
            ->withCount(['ratings', 'comments as visible_comments_count'])
            ->withAvg('ratings as average_stars', 'stars');

        if ($selectedCategoryId) {
            $query->where('topics_category_id', $selectedCategoryId);
        }
        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($builder) use ($needle): void {
                $builder->whereRaw('LOWER(name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$needle]);
            });
        }
        if ($author !== '') {
            $needle = '%'.mb_strtolower($author).'%';
            $query->whereHas('user', fn ($user) => $user->whereRaw('LOWER(login) LIKE ?', [$needle]));
        }
        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $topics = $query->orderByDesc('id')
            ->when($sort === 'oldest', fn ($q) => $q->reorder('id', 'asc'))
            ->paginate(12)
            ->withQueryString();

        return view('main.blog', compact(
            'categories', 'topics', 'category_id', 'selectedCategoryId', 'selectedCategory',
            'search', 'author', 'dateFrom', 'dateTo', 'sort'
        ));
    }

    public function index(Request $request, int $topic_id): View
    {
        $topic = Topic::query()->with(['topics_category', 'user', 'media'])->findOrFail($topic_id);
        $ratingCount = $topic->ratings()->count();
        $ratingAverage = $ratingCount ? round((float) $topic->ratings()->avg('stars'), 1) : null;
        $ratingDistribution = $topic->ratings()
            ->selectRaw('stars, COUNT(*) AS quantity')->groupBy('stars')->pluck('quantity', 'stars');
        $userRating = $request->user()
            ? $topic->ratings()->where('user_id', $request->user()->id)->value('stars')
            : null;

        // Page by top-level discussions; never split a thread across pages.
        $comments = TopicComment::query()
            ->withTrashed()->where('topic_id', $topic->id)->whereNull('parent_id')
            ->with(['user', 'replyTo' => fn ($q) => $q->withTrashed()->with('user')])
            ->withSum('votes as vote_score', 'value')
            ->orderBy('id')
            ->paginate(10, ['*'], 'comments_page')
            ->withQueryString();
        $visibleCommentsCount = $topic->comments()->count();

        $all = new EloquentCollection($comments->items());
        $level = $all;
        for ($depth = 2; $depth <= 5 && $level->isNotEmpty(); $depth++) {
            $children = TopicComment::query()
                ->withTrashed()
                ->where('topic_id', $topic->id)
                ->whereIn('parent_id', $level->modelKeys())
                ->with(['user', 'replyTo' => fn ($q) => $q->withTrashed()->with('user')])
                ->withSum('votes as vote_score', 'value')
                ->orderBy('id')->get();
            $groups = $children->groupBy('parent_id');
            foreach ($level as $parent) {
                $parent->setRelation('replies', $groups->get($parent->id, new EloquentCollection()));
            }
            $all = $all->merge($children);
            $level = $children;
        }
        foreach ($all as $comment) {
            if (! $comment->relationLoaded('replies')) {
                $comment->setRelation('replies', new EloquentCollection());
            }
        }

        $myVotes = $request->user() && $all->isNotEmpty()
            ? TopicCommentVote::query()->where('user_id', $request->user()->id)
                ->whereIn('topic_comment_id', $all->modelKeys())->pluck('value', 'topic_comment_id')
            : collect();

        return view('main.forms.topic', compact(
            'topic', 'comments', 'ratingCount', 'ratingAverage',
            'ratingDistribution', 'userRating', 'visibleCommentsCount', 'myVotes'
        ));
    }

    public function create(Request $request): View
    {
        $this->assertCanWrite($request);

        return view('main.forms.blog-editor', [
            'categories' => TopicsCategory::query()->orderBy('name')->get(),
            'topic' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $values = $this->validatedTopic($request);
        $galleryPlan = $this->galleryPlan($request, null);
        $inlineFiles = BlogInlineMedia::validate($request, (string) $values['content'], null);
        $journal = new BlogMediaJournal(); // nh-blog-security-v4
        try {
            $topic = DB::transaction(function () use ($values, $user, $request, $galleryPlan, $inlineFiles, $journal): Topic {
                $created = Topic::query()->create($values + ['user_id' => $user->id]);
                BlogInlineMedia::synchronize($created, (string) $values['content'], $inlineFiles, $journal);
                $this->syncGallery($request, $created, $galleryPlan, $journal);
                $this->syncCover($request, $created, $journal);
                return $created;
            });
        } catch (\Throwable $error) {
            $journal->rollback();
            throw $error;
        }
        $journal->commit();

        return redirect()->route('main.blog.topic', $topic->id)
            ->with('success', 'Тема опубликована. Теперь её можно обсудить.');
    }

    public function edit(Request $request, int $topic_id): View
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        $this->assertCanManage($user, $topic);

        return view('main.forms.blog-editor', [
            'categories' => TopicsCategory::query()->orderBy('name')->get(),
            'topic' => $topic,
        ]);
    }

    public function update(Request $request, int $topic_id): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        $this->assertCanManage($user, $topic);
        $values = $this->validatedTopic($request);
        $journal = new BlogMediaJournal();
        try {
            DB::transaction(function () use ($request, $values, $topic_id, $user, $journal): void {
                $topic = Topic::query()->lockForUpdate()->findOrFail($topic_id);
                $this->assertCanManage($user, $topic);
                $galleryPlan = $this->galleryPlan($request, $topic);
                $inlineFiles = BlogInlineMedia::validate($request, (string) $values['content'], $topic);
                $topic->update($values);
                BlogInlineMedia::synchronize($topic, (string) $values['content'], $inlineFiles, $journal);
                $this->syncGallery($request, $topic, $galleryPlan, $journal);
                $this->syncCover($request, $topic, $journal);
            });
        } catch (\Throwable $error) {
            $journal->rollback();
            throw $error;
        }
        $journal->commit();

        return redirect()->route('main.blog.topic', $topic_id)
            ->with('success', 'Изменения сохранены.');
    }

    public function destroy(Request $request, int $topic_id): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $journal = new BlogMediaJournal();
        try {
            DB::transaction(function () use ($user, $topic_id, $journal): void {
                $topic = Topic::query()->lockForUpdate()->findOrFail($topic_id);
                $this->assertCanManage($user, $topic);
                foreach ($topic->media()->get() as $media) {
                    $journal->queueDelete($media);
                }
                $topic->load('media');
                if (!$topic->delete()) {
                    throw new \RuntimeException('Не удалось удалить публикацию.');
                }
            });
        } catch (\Throwable $error) {
            $journal->rollback();
            throw $error;
        }
        $journal->commit();

        return redirect()->route('main.blog')->with('success', 'Тема удалена.');
    }

    public function rateTopic(Request $request, int $topic_id): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        abort_if((int) $topic->user_id === (int) $user->id, 403, 'Нельзя оценивать свою публикацию.');
        $data = $request->validate(['stars' => ['required', 'integer', 'between:1,5']]);
        TopicRating::query()->updateOrCreate(
            ['topic_id' => $topic->id, 'user_id' => $user->id],
            ['stars' => (int) $data['stars']]
        );

        return redirect()->to(route('main.blog.topic', $topic->id).'#topic-rating')
            ->with('success', 'Ваша оценка сохранена.');
    }

    public function comment(Request $request, int $topic_id): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:3500'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $created = DB::transaction(function () use ($topic, $user, $validated): TopicComment {
            $parentId = null;
            $depth = 1;
            $replyTo = null;
            if (! empty($validated['reply_to_id'])) {
                $target = $topic->comments()->lockForUpdate()->findOrFail($validated['reply_to_id']);
                $replyTo = $target->id;
                $targetDepth = max(1, min(5, (int) $target->depth));
                // Replies to level-five comments remain siblings on level five.
                $parentId = $targetDepth < 5 ? $target->id : $target->parent_id;
                $depth = min(5, $targetDepth + 1);
            }

            return $topic->comments()->create([
                'user_id' => $user->id,
                'body' => trim($validated['body']),
                'parent_id' => $parentId,
                'reply_to_id' => $replyTo,
                'depth' => $depth,
            ]);
        });

        // Preserve the original root-comment redirect expected by existing forms/tests.
        if ($created->parent_id === null) {
            return redirect()->to(route('main.blog.topic', $topic->id).'#discussion');
        }
        return redirect()->to($this->commentLink($topic, $created));
    }

    public function voteComment(Request $request, int $topic_id, int $comment): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        $entry = $topic->comments()->findOrFail($comment);
        abort_if((int) $entry->user_id === (int) $user->id, 403, 'Нельзя оценивать свой комментарий.');
        $data = $request->validate(['value' => ['required', 'integer', Rule::in([-1, 0, 1])]]);
        if ((int) $data['value'] === 0) {
            TopicCommentVote::query()->where('topic_comment_id', $entry->id)
                ->where('user_id', $user->id)->delete();
        } else {
            TopicCommentVote::query()->updateOrCreate(
                ['topic_comment_id' => $entry->id, 'user_id' => $user->id],
                ['value' => (int) $data['value']]
            );
        }

        return redirect()->to($this->commentLink($topic, $entry));
    }

    public function destroyComment(Request $request, int $topic_id, int $comment): RedirectResponse
    {
        $user = $this->assertCanWrite($request);
        $topic = Topic::query()->findOrFail($topic_id);
        $entry = $topic->comments()->findOrFail($comment);
        abort_unless($user->hasRole('admins') || (int) $entry->user_id === (int) $user->id, 403);
        // Soft-delete so replies and the thread structure survive moderation.
        $entry->delete();

        return redirect()->to(route('main.blog.topic', $topic->id).'#discussion');
    }

    private function commentLink(Topic $topic, TopicComment $comment): string
    {
        $parent = $comment;
        // The stored tree never exceeds five levels; the loop is bounded regardless.
        for ($step = 0; $step < 5 && $parent->parent_id; $step++) {
            $ancestor = TopicComment::query()->withTrashed()->where('topic_id', $topic->id)
                ->find($parent->parent_id);
            if (! $ancestor) break;
            $parent = $ancestor;
        }
        $rank = TopicComment::query()->withTrashed()->where('topic_id', $topic->id)
            ->whereNull('parent_id')->where('id', '<=', $parent->id)->count();
        $page = max(1, (int) ceil($rank / 10));
        return route('main.blog.topic', $topic->id)
            .($page > 1 ? '?comments_page='.$page : '').'#comment-'.$comment->id;
    }

    /** @return array{name: string, description: string, content: string, topics_category_id: int|string} */
    private function validatedTopic(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:5', 'max:180'],
            'topics_category_id' => ['required', 'integer', Rule::exists('topics_categories', 'id')],
            'description' => ['required', 'string', 'min:10', 'max:700'],
            'content' => ['required', 'string', 'min:20', 'max:25000'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            'remove_cover' => ['sometimes', 'boolean'],
            'gallery' => ['nullable', 'array', 'max:10'],
            'gallery.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            'remove_gallery' => ['sometimes', 'array', 'max:10'],
            'remove_gallery.*' => ['required', 'integer', 'distinct', 'min:1'],
            'gallery_sort' => ['nullable', 'string', 'max:240'],
            'inline_media' => ['nullable', 'array', 'max:20'],
            'inline_media.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);

        $files = array_merge(
            $request->hasFile('cover') ? [$request->file('cover')] : [],
            array_values($request->file('gallery') ?? []),
            array_values($request->file('inline_media') ?? [])
        );
        $totalBytes = 0;
        foreach ($files as $file) {
            $totalBytes += (int) filesize($file->getRealPath());
        }
        if ($totalBytes > 50 * 1024 * 1024) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'content' => 'Общий размер новых изображений не должен превышать 50 МБ.',
            ]);
        }

        unset($data['cover'], $data['remove_cover'], $data['gallery'], $data['remove_gallery'], $data['gallery_sort'], $data['inline_media']);
        return array_map(static fn ($value) => is_string($value) ? trim($value) : $value, $data);
    }

    private function assertCanWrite(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->hasVerifiedEmail(), 403, 'Для публикации необходимо подтвердить электронную почту.');

        return $user;
    }

    private function assertCanManage(User $user, Topic $topic): void
    {
        abort_unless($user->hasRole('admins') || (int) $topic->user_id === (int) $user->id, 403);
    }

    // nh-blog-spatie-cover-v1 — rewritten images and delayed deletion
    private function syncCover(Request $request, Topic $topic, BlogMediaJournal $journal): void
    {
        if ($request->hasFile('cover')) {
            $journal->replaceCover($topic, $request->file('cover'));
        } elseif ($request->boolean('remove_cover')) {
            $journal->removeCover($topic);
        }
    }

    // nh-blog-gallery-v1
    /**
     * Validate the entire requested gallery (including ownership and order) before any writes.
     * @return array{remove: list<int>, order: list<string>}
     */
    private function galleryPlan(Request $request, ?Topic $topic): array
    {
        $existing = $topic ? $topic->getMedia('blog_gallery') : collect();
        $byId = $existing->keyBy('id');
        $removed = array_map('intval', $request->input('remove_gallery', []));
        foreach ($removed as $id) {
            if (!$byId->has($id)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'remove_gallery' => 'Указано изображение, не принадлежащее этой публикации.',
                ]);
            }
        }
        $uploads = $request->file('gallery', []);
        $uploads = is_array($uploads) ? array_values($uploads) : [];
        $tokens = [];
        foreach ($existing as $media) {
            if (!in_array((int) $media->id, $removed, true)) {
                $tokens[] = 'e'.$media->id;
            }
        }
        foreach ($uploads as $index => $file) {
            $tokens[] = 'n'.$index;
        }
        if (count($tokens) > 10) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'gallery' => 'В карусели допускается не более 10 изображений.',
            ]);
        }
        $sort = trim((string) $request->input('gallery_sort', ''));
        $chosen = $sort !== '' ? explode(',', $sort) : $tokens;
        $expected = $tokens;
        sort($chosen);
        sort($expected);
        if ($chosen !== $expected) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'gallery_sort' => 'Порядок фотографий изменился. Обновите редактор и повторите попытку.',
            ]);
        }
        return [
            'remove' => $removed,
            'order' => $sort !== '' ? explode(',', $sort) : $tokens,
        ];
    }

    /** @param array{remove: list<int>, order: list<string>} $plan */
    private function syncGallery(Request $request, Topic $topic, array $plan, BlogMediaJournal $journal): void
    {
        foreach ($plan['remove'] as $mediaId) {
            $media = $topic->getMedia('blog_gallery')->firstWhere('id', $mediaId);
            if ($media) {
                $journal->queueDelete($media);
            }
        }
        $added = [];
        foreach (array_values($request->file('gallery', []) ?: []) as $index => $file) {
            $added['n'.$index] = $journal->upload($topic, $file, 'blog_gallery');
        }
        $topic->load('media');
        $existing = $topic->getMedia('blog_gallery')->keyBy('id');
        foreach ($plan['order'] as $offset => $token) {
            $media = str_starts_with($token, 'e')
                ? $existing->get((int) substr($token, 1))
                : ($added[$token] ?? null);
            if ($media === null) {
                throw new \RuntimeException('Некорректное состояние фотографий карусели.');
            }
            $media->order_column = $offset + 1;
            $media->save();
        }
    }

    private function validDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }
}
