<article class="nh-thread-comment {{ $comment->trashed() ? 'is-deleted' : '' }}" id="comment-{{ $comment->id }}" data-comment-depth="{{ $comment->depth }}">
    <div class="nh-thread-comment__header">
        <div class="nh-thread-comment__author">
            <span class="nh-thread-comment__avatar"><i class="bi bi-person"></i></span>
            <div><strong>{{ $comment->trashed() ? 'Удалённый комментарий' : ($comment->user?->login ?? 'Пользователь') }}</strong>
                <span>{{ $comment->created_at?->format('d.m.Y H:i') }}</span></div>
        </div>
        <span class="nh-thread-comment__level">Уровень {{ $comment->depth }} из 5</span>
    </div>
    @if($comment->trashed())
        <p class="nh-thread-comment__tombstone">Комментарий удалён. Ответы сохранены.</p>
    @else
        @if($comment->reply_to_id && $comment->replyTo && $comment->reply_to_id !== $comment->parent_id)
            <div class="nh-thread-comment__reply-target">В ответ {{ $comment->replyTo->trashed() ? 'на удалённый комментарий' : 'пользователю '.($comment->replyTo->user?->login ?? 'Пользователь') }}</div>
        @endif
        <p class="nh-thread-comment__body">{{ $comment->body }}</p>
        <div class="nh-thread-comment__actions">
            <div class="nh-thread-comment__votes" aria-label="Рейтинг комментария">
                @auth
                    @if(auth()->user()->hasVerifiedEmail() && auth()->id() !== $comment->user_id)
                        @foreach([1 => 'bi-hand-thumbs-up', -1 => 'bi-hand-thumbs-down'] as $value => $icon)
                            <form method="post" action="{{ route('main.blog.comments.vote', ['topic_id' => $topic->id, 'comment' => $comment->id]) }}">
                                @csrf
                                <input type="hidden" name="value" value="{{ (int) ($myVotes[$comment->id] ?? 0) === $value ? 0 : $value }}">
                                <button type="submit" @class(['nh-thread-vote', 'is-active' => (int) ($myVotes[$comment->id] ?? 0) === $value])
                                    aria-label="{{ $value === 1 ? 'Полезный комментарий' : 'Неполезный комментарий' }}"
                                    aria-pressed="{{ (int) ($myVotes[$comment->id] ?? 0) === $value ? 'true' : 'false' }}">
                                    <i class="bi {{ $icon }}" aria-hidden="true"></i>
                                </button>
                            </form>
                        @endforeach
                    @else
                        <span class="nh-thread-vote is-readonly"><i class="bi bi-hand-thumbs-up"></i></span>
                    @endif
                @else
                    <span class="nh-thread-vote is-readonly"><i class="bi bi-hand-thumbs-up"></i></span>
                @endauth
                <strong class="nh-thread-comment__score" title="Сумма полезных и неполезных оценок">{{ (int) ($comment->vote_score ?? 0) > 0 ? '+' : '' }}{{ (int) ($comment->vote_score ?? 0) }}</strong>
            </div>
            @auth
                @if(auth()->user()->hasVerifiedEmail())
                    <details class="nh-thread-reply-details">
                        <summary><i class="bi bi-reply" aria-hidden="true"></i> Ответить</summary>
                        <form method="post" action="{{ route('main.blog.comments.store', $topic->id) }}" class="nh-thread-reply-form">
                            @csrf
                            <input type="hidden" name="reply_to_id" value="{{ $comment->id }}">
                            <label for="thread-reply-{{ $comment->id }}">Ответ пользователю {{ $comment->user?->login ?? 'Пользователь' }}</label>
                            <textarea id="thread-reply-{{ $comment->id }}" name="body" rows="3" maxlength="3500" required placeholder="Ваш ответ…">{{ (int) old('reply_to_id') === (int) $comment->id ? old('body') : '' }}</textarea>
                            <div class="nh-thread-reply-form__bottom">
                                @if($comment->depth >= 5)<small>Ответ появится на пятом уровне.</small>@endif
                                <button type="submit" class="nh-blog-button nh-blog-button--primary">Отправить ответ</button>
                            </div>
                        </form>
                    </details>
                    @if(auth()->id() === $comment->user_id || auth()->user()->hasRole('admins'))
                        <form method="post" action="{{ route('main.blog.comments.destroy', ['topic_id' => $topic->id, 'comment' => $comment->id]) }}" onsubmit="return confirm('Удалить комментарий? Ответы останутся видны.')">
                            @csrf @method('DELETE')
                            <button type="submit" class="nh-blog-link-danger">Удалить</button>
                        </form>
                    @endif
                @endif
            @endauth
        </div>
    @endif
    @if($comment->replies->isNotEmpty())
        <div class="nh-thread-comment__replies" aria-label="Ответы на комментарий">
            @foreach($comment->replies as $reply)
                @include('main.partials.blog-thread-comment', ['comment' => $reply, 'topic' => $topic, 'myVotes' => $myVotes])
            @endforeach
        </div>
    @endif
</article>
