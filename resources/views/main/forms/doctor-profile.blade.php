@extends('layouts.welcome')
@section('title'){{ $displayName }}@endsection
@section('body_class', 'nh-public-page nh-physician')
@section('assets')
<style>
.nh-physician{--dp-ink:#203e33;--dp-green:#183e33;--dp-muted:#52675c;--dp-line:#d9e2d7;--dp-paper:#fffefa;--dp-bg:#f5f6f0;--dp-font:Manrope,"Segoe UI",sans-serif;background:var(--dp-bg)}
body.nh-physician main{background:var(--dp-bg)}
.dp-shell{width:min(1152px,calc(100% - 56px));margin:auto;color:var(--dp-ink);font:400 1rem/1.55 var(--dp-font);overflow-wrap:anywhere}
.dp-shell *,.dp-shell *::before,.dp-shell *::after{box-sizing:border-box}
.dp-shell h1,.dp-shell h2,.dp-shell h3,.dp-shell p,.dp-shell figure,.dp-shell dl,.dp-shell dt,.dp-shell dd,.dp-shell fieldset,.dp-shell ul{margin:0}
.dp-shell a{color:#255b46;text-underline-offset:3px}.dp-shell :focus-visible{outline:3px solid #5a946c;outline-offset:3px}
.dp-shell h1,.dp-shell h2,.dp-shell h3{font-family:var(--dp-font);color:inherit}
.dp-back{display:inline-flex;align-items:center;gap:8px;padding:15px 0;font-weight:600;font-size:.87rem;text-decoration:none}
.dp-back:hover{text-decoration:underline}
.dp-hero{display:grid;grid-template-columns:minmax(126px,205px) minmax(0,1fr);align-items:center;gap:clamp(20px,3.8vw,52px);padding:clamp(23px,3.8vw,49px);border-radius:20px;color:#fffef8;background:#193e33}
.dp-portrait{width:100%;aspect-ratio:4/5;min-height:180px;border-radius:12px;background:#d7e4cd;color:#274b39;overflow:hidden;display:grid;place-items:center}
.dp-portrait img{display:block;width:100%;height:100%;object-fit:cover;object-position:center 30%}
.dp-portrait span{font-size:clamp(2.1rem,5vw,4.5rem);font-weight:550;letter-spacing:-.045em}
.dp-kind{color:#cce0bc;font-size:.94rem;font-weight:600}
.dp-hero h1{margin:.36rem 0 .55rem;font-size:clamp(2.05rem,4.4vw,3.75rem);letter-spacing:-.045em;line-height:1.09;font-weight:650;text-wrap:balance}
.dp-specialty{font-size:clamp(1.03rem,1.7vw,1.23rem);color:#f0f5e9}
.dp-meta{display:flex;flex-wrap:wrap;margin-top:20px;padding-top:15px;border-top:1px solid #587367;align-items:center;font-size:.93rem}
.dp-meta>*{margin:3px 20px 3px 0}.dp-meta i{margin-right:6px}.dp-meta span,.dp-meta a{display:inline-flex;align-items:center}
.dp-hero .dp-meta a{color:#fffef8}.dp-meta i{color:#d9e9ac}
.dp-jump{display:flex;flex-wrap:wrap;border-bottom:1px solid var(--dp-line);padding:8px 0}
.dp-jump a{margin-right:22px;display:inline-flex;align-items:center;min-height:36px;text-decoration:none;font-size:.91rem;font-weight:650}
.dp-jump a:hover{text-decoration:underline}.dp-content{padding:26px 0 62px}
.dp-columns{display:grid;grid-template-columns:minmax(0,1.12fr) minmax(0,1fr);gap:18px;align-items:start}
.dp-card,.dp-block{scroll-margin-top:95px}
.dp-card{padding:clamp(20px,2.7vw,32px);border:1px solid var(--dp-line);border-radius:14px;background:var(--dp-paper)}
.dp-block{margin-top:24px}.dp-shell h2{font-size:clamp(1.35rem,2.7vw,1.88rem);line-height:1.18;letter-spacing:-.033em;font-weight:650}.dp-shell h3{font-size:1.04rem;font-weight:650;line-height:1.35}
.dp-facts{display:grid;margin-top:15px!important;gap:0}.dp-facts>div{display:grid;grid-template-columns:minmax(88px,.62fr) minmax(0,1.4fr);gap:12px;padding:12px 0;border-top:1px solid var(--dp-line)}
.dp-facts dt,.dp-secondary,.dp-empty{color:var(--dp-muted)}.dp-facts dt,.dp-secondary{font-size:.87rem}.dp-facts dd{font-weight:550}.dp-facts ul{padding:0;list-style:none}.dp-facts li+li{margin-top:.4rem}
.dp-location+.dp-location{margin-top:22px;padding-top:4px}
.dp-shell .dp-office{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,150px),1fr));gap:10px 16px;padding:12px 16px;background:#f0f4ed;border:1px solid #d8e2d3;border-radius:10px}
.dp-office+.dp-office{margin-top:8px}
.dp-office dt{font-size:.82rem;color:var(--dp-muted)}.dp-office dd{font-weight:650}.dp-office dd.dp-secondary,.dp-unspecified{font-weight:400;color:var(--dp-muted)}
.dp-shell .dp-phone{margin-top:8px!important}.dp-phone>div:last-child{padding-bottom:0}
.dp-prose{white-space:pre-line}.dp-prose:not(:first-child){margin-top:12px}
.dp-empty{margin-top:13px!important}.dp-place{display:flex;justify-content:space-between;gap:8px;align-items:baseline;flex-wrap:wrap;margin:19px 0 7px}
.dp-week{padding:0;list-style:none}.dp-week li,.dp-fee{display:flex;align-items:baseline;justify-content:space-between;gap:12px;border-top:1px solid var(--dp-line);padding:8px 0}
.dp-week li b{font-weight:550}.dp-fee{padding:13px 0}.dp-fee>*{min-width:0}.dp-price{font-weight:700;text-align:right;font-variant-numeric:tabular-nums}.dp-price span,.dp-price del{white-space:nowrap;display:inline-block}.dp-price del{color:var(--dp-muted);font-size:.84rem;font-weight:450;margin-right:6px}
#map .dp-map{min-height:455px}
.dp-group{margin-top:21px!important;margin-bottom:7px!important;font-size:.92rem!important;color:#49614f!important}.dp-priceplace{margin-top:18px!important}
.dp-map{width:100%;height:clamp(230px,34vw,340px);border:1px solid var(--dp-line);border-radius:11px;display:block;margin-top:15px}
.dp-reviews{margin-top:20px;display:grid;gap:12px}.dp-review{padding:16px 0;border-top:1px solid var(--dp-line)}.dp-reviewhead{display:flex;align-items:center;justify-content:space-between;gap:10px}.dp-reviewhead strong{font-size:1rem}.dp-mark{color:#644b15;background:#f5efd9;border-radius:6px;padding:2px 8px;font-weight:600;font-size:.88rem}
@media(max-width:760px){.dp-shell{width:calc(100% - 32px)}.dp-columns{grid-template-columns:1fr}.dp-hero{grid-template-columns:minmax(90px,145px) minmax(0,1fr)}.dp-jump a{margin-right:15px}}
@media(max-width:530px){.dp-shell{width:calc(100% - 24px)}.dp-hero{grid-template-columns:76px minmax(0,1fr);gap:14px;padding:18px;border-radius:13px}.dp-portrait{border-radius:8px;align-self:start;min-height:90px}.dp-hero h1{font-size:clamp(1.35rem,6vw,2rem);margin:.2rem 0}.dp-kind{font-size:.78rem}.dp-specialty{font-size:.91rem}.dp-identity{display:contents}.dp-meta{grid-column:1/-1;margin-top:0;padding-top:10px;font-size:.83rem}.dp-jump a{font-size:.82rem}.dp-card{padding:16px}.dp-content{padding-top:15px}.dp-columns{gap:12px}.dp-block{margin-top:14px}.dp-facts>div{grid-template-columns:1fr;gap:3px}.dp-place{display:block}.dp-shell .dp-back{padding:10px 0}}
</style>
@include('main.partials.directory-review-assets')
@endsection

@section('page_header')
<div class="dp-shell">
    <a class="dp-back" href="{{ route('main.clinics', ['section' => 'doctors']) }}#directory-results"><i class="bi bi-arrow-left" aria-hidden="true" style="margin-right:6px"></i>Врачи и клиники</a>
    <section class="dp-hero" aria-labelledby="dp-name">
        <div class="dp-portrait">
            @if($photoUrl)<img src="{{ $photoUrl }}" alt="Фото врача {{ $displayName }}" decoding="async">
            @else<span aria-hidden="true">{{ $initials ?: '✚' }}</span>@endif
        </div>
        <div class="dp-identity">
            <div><p class="dp-kind">{{ $isPrivate ? 'Частная практика' : 'Врач клиники' }}</p>
                <h1 id="dp-name">{{ $displayName }}</h1>
                @if(filled($doctor->profession) || filled($doctor->status))<p class="dp-specialty">{{ $doctor->profession ?: $doctor->status }}</p>@endif
            </div>
            <div class="dp-meta">
                <span><i class="bi bi-briefcase" aria-hidden="true"></i>{{ $experience ? 'Стаж · ' . $experience : 'Стаж не указан' }}</span>
                @include('main.partials.directory-rating-link', ['ratingLabel' => 'Рейтинг врача'])
            </div>
        </div>
    </section>
    <nav class="dp-jump" aria-label="Разделы карточки врача">
        <a href="#contacts">Контакты</a><a href="#schedule">График работы</a><a href="#prices">{{ $isPrivate ? 'Прайс-лист' : 'Услуги и цены' }}</a><a href="#reviews">Отзывы</a>
        @if($mapEmbedUrl)<a href="#map">На карте</a>@endif
    </nav>
</div>
@endsection

@section('main')
<div class="dp-shell">
    <div class="dp-content">
        <div class="dp-columns">
            <section class="dp-card" id="contacts">
                <h2>О специалисте</h2>
                @if($about !== '')<p class="dp-prose">{{ $about }}</p>@endif
                <div class="dp-locations" data-practice-locations>
                    @forelse($practiceLocations as $location)
                        <div class="dp-location" data-practice-location="{{ $location['clinic_id'] ?? 'private' }}">
                            <dl class="dp-facts">
                                <div><dt>Место приёма</dt><dd>
                                    @if($location['clinic_id'] !== null)
                                        <a href="{{ route('main.clinics.form', $location['clinic_id']) }}">{{ $location['name'] }}</a>
                                    @else
                                        {{ $location['name'] }}
                                    @endif
                                </dd></div>
                                @if($location['address'] !== '')
                                    <div><dt>Адрес приёма</dt><dd>{{ $location['address'] }}</dd></div>
                                @endif
                            </dl>
                            @foreach($location['offices'] ?: [null] as $office)
                                <dl class="dp-office" data-practice-office>
                                    <div><dt>Номер кабинета</dt>
                                        <dd data-room-number>@if(($office['number'] ?? '') !== ''){{ $office['number'] }}@else<span class="dp-unspecified">Не указан</span>@endif</dd>
                                        @if(!empty($office['building']))<dd class="dp-secondary">{{ $office['building'] }}</dd>@endif
                                    </div>
                                    @if($location['clinic_id'] !== null)
                                        <div><dt>Телефон кабинета</dt><dd data-room-phone>
                                            @if(isset($office['phone']))
                                                @if($office['phone']['href'])<a href="{{ $office['phone']['href'] }}">{{ $office['phone']['number'] }}</a>@else{{ $office['phone']['number'] }}@endif
                                            @else
                                                <span class="dp-unspecified">Не указан</span>
                                            @endif
                                        </dd></div>
                                    @endif
                                </dl>
                            @endforeach
                            @if($location['clinic_id'] === null)
                                <dl class="dp-facts dp-phone"><div><dt>Телефон частной практики</dt><dd data-private-phone>
                                    @if($location['privatePhone'])
                                        @if($location['privatePhone']['href'])<a href="{{ $location['privatePhone']['href'] }}">{{ $location['privatePhone']['number'] }}</a>@else{{ $location['privatePhone']['number'] }}@endif
                                    @else
                                        <span class="dp-unspecified">Не указан</span>
                                    @endif
                                </dd></div></dl>
                            @endif
                        </div>
                    @empty
                        <p class="dp-empty">Место приёма пока не указано.</p>
                    @endforelse
                    @if($workPhone)
                        <dl class="dp-facts dp-phone"><div><dt>Рабочий телефон</dt><dd data-work-phone>
                            @if($workPhone['href'])<a href="{{ $workPhone['href'] }}">{{ $workPhone['number'] }}</a>@else{{ $workPhone['number'] }}@endif
                        </dd></div></dl>
                    @endif
                </div>
            </section>
            <section class="dp-card" id="schedule">
                <h2>График работы</h2>
                @forelse($schedules as $schedule)
                    <div class="dp-place"><h3>{{ $schedule['label'] }}</h3><span class="dp-secondary">{{ $schedule['timezone'] }}</span></div>
                    <ul class="dp-week">@foreach($schedule['days'] as $day)<li><span>{{ $day['day'] }}</span><b>{{ $day['hours'] }}</b></li>@endforeach</ul>
                @empty
                    <p class="dp-empty">Врач пока не опубликовал часы приёма.</p>
                @endforelse
            </section>
        </div>
        <section class="dp-card dp-block" id="prices">
            <h2>{{ $isPrivate ? 'Прайс-лист частной практики' : 'Услуги и цены' }}</h2>
            @forelse($prices->groupBy('workplace') as $workplace => $items)
                @if($workplace)<h3 class="dp-priceplace">{{ $workplace }}</h3>@endif
                @foreach($items->groupBy('group') as $group => $services)
                    @if($group)<h3 class="dp-group">{{ $group }}</h3>@endif
                    @foreach($services as $service)
                        <div class="dp-fee"><span>{{ $service['name'] }}</span><strong class="dp-price">
                            @if($service['discount_price'] > 0 && $service['discount_price'] < $service['price'])
                                <del>{{ number_format($service['price'], 0, ',', ' ') }} ₽</del><span>{{ number_format($service['discount_price'], 0, ',', ' ') }} ₽</span>
                            @elseif($service['price'] == 0) Бесплатно
                            @else <span>{{ number_format($service['price'], 0, ',', ' ') }} ₽</span>
                            @endif
                        </strong></div>
                    @endforeach
                @endforeach
            @empty
                <p class="dp-empty">Стоимость услуг пока не опубликована.</p>
            @endforelse
        </section>
        @if($mapEmbedUrl)
            <section class="dp-card dp-block" id="map"><h2>Место приёма на карте</h2>
                @if($mapAddress !== '')<p class="dp-empty">{{ $mapAddress }}</p>@endif
                <iframe class="dp-map" src="{{ $mapEmbedUrl }}" title="Карта места приёма врача" loading="eager" referrerpolicy="no-referrer" allowfullscreen></iframe>
            </section>
        @endif
        <section class="dp-card dp-block" id="reviews">
            <h2>Отзывы о враче</h2>
            @if($reviews->total())<p class="dp-secondary">Всего отзывов · {{ $reviews->total() }}</p>@endif
            @include('main.partials.directory-review-panel', [
                'ratingLabel' => 'Рейтинг врача', 'clinicFields' => false,
                'reviewUrl' => route('directory.doctors.reviews.store', $doctor->id),
                'reviewErrors' => $errors->doctorReview, 'postedReview' => $alreadyReviewed,
                'reviewSuccess' => session('doctorReviewSuccess'),
            ])
            @if($reviews->count())
                <div class="dp-reviews">
                    @foreach($reviews as $review)
                        <article class="dp-review">
                            <div class="dp-reviewhead"><strong>{{ $review['date'] ? 'Отзыв от ' . $review['date'] : 'Отзыв о враче' }}</strong>
                                @if($review['mark'] !== null)<span class="dp-mark" aria-label="Оценка {{ $review['mark'] }} из 5">★ {{ $review['mark'] }} / 5</span>@endif
                            </div>
                            @if($review['positive'] !== '')<p class="dp-prose"><b>Понравилось</b> · {{ $review['positive'] }}</p>@endif
                            @if($review['negative'] !== '')<p class="dp-prose"><b>Можно улучшить</b> · {{ $review['negative'] }}</p>@endif
                            @if($review['text'] !== '')<p class="dp-prose">{{ $review['text'] }}</p>@endif
                        </article>
                    @endforeach
                </div>
                {{ $reviews->links('pagination::bootstrap-5') }}
            @endif
        </section>
    </div>
</div>
@endsection
