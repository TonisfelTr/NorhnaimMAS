@extends('layouts.welcome')
@section('title', $topic->name)
@section('body_class', 'nh-public-page nh-blog-page nh-blog-v3 nh-blog-threads-v2')
@section('assets')
    @include('main.partials.blog-gallery-styles')
    @include('main.partials.blog-inline-media-styles')
    <script defer src="{{ asset('assets/js/nh-blog-gallery-view.js') }}"></script>
    @include('main.partials.blog-cover-styles')
    <link rel="stylesheet" href="{{ asset('assets/css/norhnaim-blog.css') }}">
    @include('main.partials.blog-thread-styles')
    @include('main.partials.blog-reading-styles')
    @include('main.partials.blog-topic-masthead-styles')
@endsection

@section('page_header')
    <section class="nh-blog-article-hero nh-blog-article-hero--masthead" aria-labelledby="nh-topic-title">
        <div class="nh-blog-shell">
            <a class="nh-topic-back" href="{{ route('main.blog') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg>
                Все публикации
            </a>
            <div class="nh-topic-masthead">
                <div class="nh-topic-masthead__top">
                    <span class="nh-topic-masthead__label"><span class="nh-topic-masthead__dot" aria-hidden="true"></span>Блог Норхнейма</span>
                    <span class="nh-topic-masthead__category">{{ $topic->topics_category?->name ?? 'Обсуждение' }}</span>
                </div>
                <h1 id="nh-topic-title">{{ $topic->name }}</h1>
                <p class="nh-topic-masthead__description">{{ strip_tags($topic->description) }}</p>
                <div class="nh-topic-masthead__bottom">
                    <div class="nh-topic-masthead__author">
                        <span class="nh-topic-masthead__avatar" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="3.2"/><path d="M5.5 20v-1.6a6.5 6.5 0 0 1 13 0V20"/></svg></span>
                        <div class="nh-topic-masthead__identity">
                            <span class="nh-topic-masthead__username">{{ $topic->user?->login ?? 'Редакция' }}</span>
                            <span class="nh-topic-masthead__date">{{ $topic->created_at }}</span>
                        </div>
                    </div>
                    <div class="nh-topic-masthead__stats">
                        <a href="#topic-rating" class="nh-topic-masthead__stat nh-topic-masthead__stat--rating" aria-label="Перейти к рейтингу публикации">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9L12 3Z"/></svg>
                            <span>{{ $ratingAverage === null ? 'Пока нет оценок' : number_format($ratingAverage, 1, ',', ' ') . ' из 5' }} <span class="nh-topic-masthead__count">({{ $ratingCount }})</span></span>
                        </a>
                        <a href="#discussion" class="nh-topic-masthead__stat" aria-label="Перейти к комментариям публикации">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 11.5a8.5 8.5 0 0 1-8.5 8.5 9.3 9.3 0 0 1-3.6-.7L4 20.5l1.2-4.4a8.5 8.5 0 1 1 15.3-4.6Z"/><path d="M8 11.5h8"/></svg>
                            <span>Комментарии <span class="nh-topic-masthead__count">{{ $visibleCommentsCount }}</span></span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

@section('main')
    <div class="nh-blog-shell nh-blog-detail-grid">
        <div class="nh-blog-detail-main">
            @if(session('success'))
                <div class="nh-blog-notice nh-blog-notice--success" role="status"><i class="bi bi-check-circle"></i> {{ session('success') }}</div>
            @endif
            <article class="nh-blog-article">
                @if($topic->getFirstMedia('blog_cover'))
                    <figure class="nh-blog-article__cover">
                        <img src="{{ $topic->getFirstMediaUrl('blog_cover') }}" alt="Обложка: {{ $topic->name }}" loading="eager" decoding="async">
                    </figure>
                @endif
                <div class="nh-blog-prose">{!! \App\Support\BlogInlineMedia::render($topic) !!}</div>

            </article>

            @php($gallerySlides = $topic->getMedia('blog_gallery'))
            @if($gallerySlides->isNotEmpty())
                <section class="nh-blog-gallery" data-nh-blog-gallery aria-label="Карусель фотографий к публикации" tabindex="0">
                    <div class="nh-blog-gallery__head"><h2>Фотографии к публикации</h2><span class="nh-blog-gallery__counter" data-gallery-counter>1 / {{ $gallerySlides->count() }}</span></div>
                    <div class="nh-blog-gallery__stage" data-gallery-stage>
                        @foreach($gallerySlides as $slide)
                            <figure class="nh-blog-gallery__slide" data-gallery-slide>
                                <img src="{{ $slide->getUrl() }}" alt="Фотография {{ $loop->iteration }} к теме {{ $topic->name }}" loading="{{ $loop->first ? 'eager' : 'lazy' }}" decoding="async">
                                <figcaption>Фото {{ $loop->iteration }} из {{ $gallerySlides->count() }}</figcaption>
                            </figure>
                        @endforeach
                        @if($gallerySlides->count() > 1)
                            <button type="button" class="nh-blog-gallery__arrow nh-blog-gallery__arrow--prev" data-gallery-prev aria-label="Предыдущее фото"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
                            <button type="button" class="nh-blog-gallery__arrow nh-blog-gallery__arrow--next" data-gallery-next aria-label="Следующее фото"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
                        @endif
                    </div>
                    @if($gallerySlides->count() > 1)
                        <div class="nh-blog-gallery__thumbs" aria-label="Выбор фотографии">
                            @foreach($gallerySlides as $slide)
                                <button type="button" class="nh-blog-gallery__thumb" data-gallery-thumb aria-label="Показать фото {{ $loop->iteration }}">
                                    <img src="{{ $slide->getUrl() }}" alt="" loading="lazy">
                                </button>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            <section class="nh-thread-rating-panel" id="topic-rating" aria-labelledby="nh-topic-rating-title">
                <div class="nh-thread-rating-panel__top">
                    <div>
                        <span class="nh-blog-eyebrow">Мнение сообщества</span>
                        <h2 id="nh-topic-rating-title">Рейтинг публикации</h2>
                        <p>Оценки читателей этой темы</p>
                    </div>
                    <div class="nh-thread-rating-panel__summary" data-rating-count="{{ $ratingCount }}">
                        <strong>{{ $ratingAverage === null ? '—' : number_format($ratingAverage, 1, ',', ' ') }}</strong>
                        <span>из 5</span>
                        <div class="nh-thread-star-display" aria-label="Средняя оценка {{ $ratingAverage ?? 'отсутствует' }} из 5">
                            @for($i = 1; $i <= 5; $i++)
                                <i class="bi {{ $ratingAverage !== null && $i <= round($ratingAverage) ? 'bi-star-fill' : 'bi-star' }}" aria-hidden="true"></i>
                            @endfor
                        </div>
                        <small>{{ $ratingCount }} {{ $ratingCount === 1 ? 'оценка' : 'оценок' }}</small>
                    </div>
                </div>
                <div class="nh-thread-rating-panel__body">
                    <div class="nh-thread-rating-bars" aria-label="Распределение оценок">
                        @for($i = 5; $i >= 1; $i--)
                            @php($votes = (int) ($ratingDistribution[$i] ?? 0))
                            <div class="nh-thread-rating-bars__row">
                                <span>{{ $i }} <i class="bi bi-star-fill" aria-hidden="true"></i></span>
                                <div class="nh-thread-rating-bars__track"><span style="width: {{ $ratingCount ? ($votes / $ratingCount * 100) : 0 }}%"></span></div>
                                <span>{{ $votes }}</span>
                            </div>
                        @endfor
                    </div>
                    <div class="nh-thread-rate-form">
                        @auth
                            @if(auth()->user()->hasVerifiedEmail() && auth()->id() !== $topic->user_id)
                                <form action="{{ route('main.blog.ratings.store', $topic->id) }}" method="post">
                                    @csrf
                                    <strong>{{ $userRating ? 'Изменить свою оценку' : 'Оцените эту тему' }}</strong>
                                    <fieldset class="nh-thread-star-picker">
                                        <legend class="visually-hidden">Выберите от одной до пяти звёзд</legend>
                                        @for($i = 1; $i <= 5; $i++)
                                            <label>
                                                <input type="radio" name="stars" value="{{ $i }}" @checked((int) old('stars', $userRating ?? 0) === $i) required>
                                                <span>{{ $i }} <i class="bi bi-star-fill" aria-hidden="true"></i></span>
                                            </label>
                                        @endfor
                                    </fieldset>
                                    @error('stars')<small role="alert" class="nh-blog-field-error">{{ $message }}</small>@enderror
                                    <button type="submit" class="nh-blog-button nh-blog-button--primary">{{ $userRating ? 'Обновить оценку' : 'Оценить публикацию' }}</button>
                                </form>
                            @elseif(auth()->id() === $topic->user_id)
                                <p>Авторы не оценивают собственные публикации.</p>
                            @else
                                <p>Подтвердите email, чтобы оценивать публикации.</p>
                            @endif
                        @else
                            <p>Войдите, чтобы поставить оценку.</p>
                            <button type="button" class="nh-blog-button nh-blog-button--primary" data-bs-toggle="modal" data-bs-target="#authorization-block">Войти</button>
                        @endauth
                    </div>
                </div>
            </section>

            <section class="nh-blog-discussion" id="discussion" aria-labelledby="blog-discussion-title">
                <div class="nh-blog-discussion__heading">
                    <div><span class="nh-blog-eyebrow">Обсуждение</span><h2 id="blog-discussion-title">Комментарии и ответы</h2></div>
                    <span class="nh-blog-count">{{ $visibleCommentsCount }}</span>
                </div>
                <p class="nh-thread-discussion-hint">Ответы группируются в ветки. Максимальная вложенность — 5 уровней; более глубокие ответы продолжаются на пятом уровне.</p>
                @if($comments->isNotEmpty())
                    <div class="nh-thread-root-list" data-thread-list>
                        @foreach($comments as $comment)
                            @include('main.partials.blog-thread-comment', ['comment' => $comment, 'topic' => $topic, 'myVotes' => $myVotes])
                        @endforeach
                    </div>
                    <div class="nh-blog-pagination">{{ $comments->links('pagination::bootstrap-5') }}</div>
                @else
                    <div class="nh-blog-empty nh-blog-empty--compact"><i class="bi bi-chat-left-text"></i><h3>Пока нет комментариев</h3><p>Начните обсуждение этой темы.</p></div>
                @endif

                @auth
                    @if(auth()->user()->hasVerifiedEmail())
                        <form class="nh-blog-comment-form nh-thread-new-comment" method="post" action="{{ route('main.blog.comments.store', $topic->id) }}">
                            @csrf
                            <label for="blog-comment-body">Новый комментарий</label>
                            <textarea name="body" id="blog-comment-body" rows="4" maxlength="3500" required placeholder="Поделитесь своим мнением…">{{ old('reply_to_id') ? '' : old('body') }}</textarea>
                            @error('body')<span class="nh-blog-field-error" role="alert">{{ $message }}</span>@enderror
                            <button type="submit" class="nh-blog-button nh-blog-button--primary"><i class="bi bi-send"></i> Опубликовать комментарий</button>
                        </form>
                    @else
                        <div class="nh-blog-notice">Подтвердите электронную почту, чтобы оставить комментарий или поставить оценку.</div>
                    @endif
                @else
                    <div class="nh-blog-comment-prompt">Хотите участвовать в обсуждении?
                        <button type="button" data-bs-toggle="modal" data-bs-target="#authorization-block" class="nh-blog-button nh-blog-button--primary">Войти в аккаунт</button>
                    </div>
                @endauth
            </section>
        </div>

        <aside class="nh-blog-detail-aside">
            <div class="nh-blog-aside-card">
                <h2>О публикации</h2>
                <dl>
                    <div><dt>Автор</dt><dd>{{ $topic->user?->login ?? 'Редакция' }}</dd></div>
                    <div><dt>Категория</dt><dd>{{ $topic->topics_category?->name ?? 'Без категории' }}</dd></div>
                    <div><dt>Создана</dt><dd>{{ $topic->created_at }}</dd></div>
                    <div><dt>Рейтинг</dt><dd>{{ $ratingAverage === null ? 'Нет оценок' : number_format($ratingAverage, 1, ',', ' ').' / 5' }}</dd></div>
                    <div><dt>Комментарии</dt><dd>{{ $visibleCommentsCount }}</dd></div>
                </dl>
                @auth
                    @if(auth()->id() === $topic->user_id || auth()->user()->hasRole('admins'))
                        <a class="nh-blog-button nh-blog-button--light w-100" href="{{ route('main.blog.edit', $topic->id) }}"><i class="bi bi-pencil-square"></i> Редактировать</a>
                        <form method="post" action="{{ route('main.blog.destroy', $topic->id) }}" onsubmit="return confirm('Удалить тему вместе с комментариями?')">
                            @csrf @method('DELETE')
                            <button class="nh-blog-link-danger" type="submit"><i class="bi bi-trash3"></i> Удалить тему</button>
                        </form>
                    @endif
                @endauth
            </div>
            <a class="nh-blog-aside-back" href="{{ route('main.blog') }}"><i class="bi bi-arrow-left"></i> Все темы блога</a>
        </aside>
    </div>
@endsection
