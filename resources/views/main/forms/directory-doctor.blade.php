@extends('layouts.welcome')
@section('title'){{ $displayName }}@endsection
@section('body_class', 'nh-public-page nh-doctor-page nh-detail-page')
@section('assets')
    <style>
        .nh-doctor-page .nh-doctor-photo--initials { display: grid; place-items: center; background: #e3eddf; color: #365b49; font: 600 clamp(2.5rem, 6vw, 4.5rem)/1 Manrope, sans-serif; min-height: 145px; }
        .nh-doctor-page .nh-workplaces { list-style: none; margin: 0; padding: 0; }
        .nh-doctor-page .nh-workplaces li + li { margin-top: .3rem; }
        .nh-doctor-page .nh-public-text { white-space: pre-line; overflow-wrap: anywhere; }
        .nh-doctor-page .nh-doctor-map { width: 100%; height: clamp(230px, 42vw, 380px); display: block; border: 1px solid #d9dfd5; border-radius: 12px; }
    </style>
@endsection

@section('page_header')
    <section class="nh-public-hero nh-detail-hero">
        <div class="nh-public-shell nh-detail-hero__grid">
            <div>
                <div class="nh-public-kicker">Карточка специалиста</div>
                <h1>{{ $displayName }}</h1>
                @if(filled($doctor->profession) || filled($doctor->status))
                    <p class="nh-detail-hero__subtitle">{{ $doctor->profession ?: $doctor->status }}</p>
                @endif
            </div>
            @if($rating !== null)
                <div class="nh-score-card">
                    <span>Рейтинг</span>
                    <strong>{{ str_replace('.', ',', (string) $rating) }}</strong>
                    <div class="nh-score-stars">
                        @for($i = 1; $i <= 5; $i++)
                            <i class="bi bi-star-fill @if($i <= round($rating)) is-active @endif"></i>
                        @endfor
                    </div>
                </div>
            @endif
        </div>
    </section>
@endsection

@section('main')
    <section class="nh-public-section nh-detail-content">
        <div class="nh-public-shell">
            <div class="nh-doctor-intro">
                @if($photoUrl)
                    <picture class="nh-doctor-photo"><img src="{{ $photoUrl }}" alt="{{ $displayName }}" loading="eager"></picture>
                @else
                    <span class="nh-doctor-photo nh-doctor-photo--initials" aria-hidden="true">{{ $doctor->initials }}</span>
                @endif
                <article class="nh-detail-summary">
                    <div class="nh-section-label"><span>О специалисте</span></div>
                    <dl class="nh-facts">
                        @if($doctor->experience_years || $doctor->experience_months)
                            <div><dt>Стаж</dt><dd>{{ $doctor->experience }}</dd></div>
                        @endif
                        @if($address !== '')
                            <div><dt>Адрес приёма</dt><dd>{{ $address }}</dd></div>
                        @endif
                        @if($workplaces->isNotEmpty())
                            <div>
                                <dt>Место работы</dt>
                                <dd><ul class="nh-workplaces">
                                    @foreach($workplaces as $workplace)
                                        <li><a href="{{ route('main.clinics.form', $workplace->id) }}">{{ $workplace->name }}</a></li>
                                    @endforeach
                                </ul></dd>
                            </div>
                        @endif
                    </dl>
                    @if($about !== '')
                        <p class="nh-prose nh-prose--compact nh-public-text">{{ $about }}</p>
                    @endif
                </article>
            </div>

            <section class="nh-detail-section">
                <div class="nh-section-label"><span>Услуги</span></div>
                <div class="nh-table-card">
                    <table class="table nh-table">
                        <thead>
                            @if($dpTable->isNotEmpty())
                                <tr><th>Название услуги</th><th>Цена</th></tr>
                            @endif
                        </thead>
                        <tbody>
                            @if($dpTable->isNotEmpty())
                                @foreach ($dpTable as $group => $services)
                                    <tr class="nh-table__group"><td colspan="2">{{ $group }}</td></tr>
                                    @foreach ($services as $service)
                                        <tr>
                                            <td>{{ $service->name }}</td>
                                            <td class="nh-table__price">
                                                @if($service->discount_price)
                                                    <s>{{ $service->price }}</s> {{ $service->discount_price }} ₽
                                                @else
                                                    {{ $service->price }} ₽
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            @else
                                <tr><td colspan="2" class="text-center"><i class="bi bi-info-circle"></i> Нет зарегистрированных услуг</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>

            @if($feedbacks->total() > 0)
                <section class="nh-detail-section" id="doctor-reviews">
                    <div class="nh-section-label"><span>Отзывы</span></div>
                    <div class="nh-doctor-reviews">
                        @if($rating !== null)
                        <aside class="nh-rating-breakdown">
                            <div class="nh-rating-breakdown__overall">
                                <strong>{{ str_replace('.', ',', (string) $rating) }}</strong><span>из 5</span>
                            </div>
                            @foreach($feedbackMarks as $index => $mark)
                                <div class="nh-rating-breakdown__row">
                                    <span>{{ $index }}</span>
                                    <div><i style="width: {{ $totalFeedbacks > 0 ? ($mark / $totalFeedbacks) * 100 : 0 }}%"></i></div>
                                    <b>{{ $mark }}</b>
                                </div>
                            @endforeach
                        </aside>
                        @endif
                        <div class="nh-review-stack">
                            @foreach ($feedbacks as $feedback)
                                <article class="nh-review-card">
                                    <div class="nh-review-card__head">
                                        <div><strong>Автор отзыва</strong><span>{{ $feedback->created_at }}</span></div>
                                        <div>
                                            @for($i = 1; $i <= 5; $i++)
                                                <i class="bi bi-star-fill @if($feedback->mark >= $i) is-active @endif"></i>
                                            @endfor
                                        </div>
                                    </div>
                                    @if ($feedback->positive_feedback)
                                        <div><span>Понравилось</span><p>{{ $feedback->positive_feedback }}</p></div>
                                    @endif
                                    @if ($feedback->negative_feedback)
                                        <div><span>Не понравилось</span><p>{{ $feedback->negative_feedback }}</p></div>
                                    @endif
                                    @if ($feedback->description)
                                        <p class="nh-review-card__text nh-public-text">{{ $feedback->description }}</p>
                                    @endif
                                </article>
                            @endforeach
                            <div class="nh-pagination">{{ $feedbacks->links('pagination::bootstrap-5') }}</div>
                        </div>
                    </div>
                </section>
            @endif

            @if($canReview)
                <section class="nh-detail-section">
                    <form class="nh-feedback-card" method="post" enctype="multipart/form-data" action="{{ route('main.doctors.form.feedback-create', $doctor->id) }}">
                        @csrf
                        <div class="nh-section-label"><span>Оставить оценку</span></div>
                        <h2>Поделитесь впечатлением о специалисте</h2>
                        <input type="hidden" name="mark" id="mark" value="5">
                        <div class="nh-rating-input" aria-label="Оценка">
                            @for($i = 1; $i <= 5; $i++)
                                <button class="btn border-0 text-warning" data-mark="{{ $i }}" type="button"><span class="bi bi-star-fill"></span></button>
                            @endfor
                        </div>
                        <div class="nh-form">
                            <textarea class="form-control" name="positive_feedback" placeholder="Что Вам понравилось?"></textarea>
                            <textarea class="form-control" name="negative_feedback" placeholder="Что можно улучшить?"></textarea>
                            <textarea class="form-control" name="description" id="description" placeholder="Ваш отзыв"></textarea>
                            <button class="nh-public-button nh-public-button--primary" type="submit"><i class="bi bi-send"></i> Отправить отзыв</button>
                        </div>
                    </form>
                </section>
            @endif

            @if($mapEmbedUrl)
                <section class="nh-detail-section">
                    <h2 class="nh-detail-section__title">Место приёма на карте</h2>
                    <iframe class="nh-doctor-map" title="Адрес приёма врача на Яндекс Картах" src="{{ $mapEmbedUrl }}" loading="lazy" referrerpolicy="no-referrer" allowfullscreen></iframe>
                </section>
            @endif
        </div>
    </section>

    @if($canReview)
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            let buttons = document.querySelectorAll('.nh-rating-input button[data-mark]');

            buttons.forEach(function (e) {
                e.addEventListener('click', function () {
                    let mark = e.dataset.mark;

                    buttons.forEach(function (button) {
                        if (button.dataset.mark > mark) {
                            button.classList.remove('text-warning');
                            button.classList.add('text-secondary');
                        } else {
                            button.classList.remove('text-secondary');
                            button.classList.add('text-warning');
                        }
                    });

                    document.querySelector('#mark').value = mark;
                });
            });
        });

    </script>
    @endif
@endsection
