@extends('layouts.welcome')
@section('title'){{ $clinic->name }}@endsection
@section('body_class', 'nh-public-page nh-clinic-detail')

@section('assets')
<style>
.nh-clinic-detail {
    --cd-bg: #f7f7f2; --cd-paper: #fffefa; --cd-ink: #1c3b31; --cd-muted: #52645a;
    --cd-line: #d9dfd5; --cd-pine: #193e34; --cd-sage: #dce9be;
    --cd-font: Manrope, "Segoe UI", sans-serif;
    color: var(--cd-ink); background: var(--cd-bg);
}
body.nh-clinic-detail main { background: var(--cd-bg); }
.cd-shell { width: min(1200px, calc(100% - 64px)); margin: 0 auto; font: 400 1rem/1.55 var(--cd-font); }
.cd-shell *, .cd-shell *::before, .cd-shell *::after, .cd-viewer * { box-sizing: border-box; }
.cd-shell h1, .cd-shell h2, .cd-shell h3, .cd-shell p, .cd-shell dl, .cd-shell dd, .cd-shell figure { margin: 0; }
body.nh-clinic-detail .cd-shell a { color: var(--cd-ink); }
.cd-shell :focus-visible, .cd-viewer :focus-visible { outline: 3px solid #3f856b; outline-offset: 4px; }
.cd-backbar { display: flex; padding: 15px 2px; }
body.nh-clinic-detail a.cd-back {
    display: inline-flex; align-items: center; min-height: 30px; color: var(--cd-muted);
    font-size: .87rem; font-weight: 600; text-decoration: none;
}
.cd-back i { margin-right: 8px; }
body.nh-clinic-detail a.cd-back:hover { color: var(--cd-pine); text-decoration: underline; text-underline-offset: 3px; }
.cd-hero {
    display: grid; grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr); min-height: 265px;
    overflow: hidden; border-radius: 18px; color: #f8faf3; background: var(--cd-pine); isolation: isolate;
}
.cd-lead { align-self: center; min-width: 0; padding: clamp(24px, 3.25vw, 46px); }
.cd-type {
    display: inline-flex; align-items: center; margin-bottom: 14px; color: #dfeddb;
    font-size: .79rem; font-weight: 600; line-height: 1.3;
}
.cd-type i { margin-right: 8px; font-size: 1rem; color: var(--cd-sage); }
.cd-hero h1 {
    color: #fffef7; font: 600 clamp(2.05rem, 3.8vw, 3.38rem)/1.13 var(--cd-font);
    letter-spacing: -.037em; overflow-wrap: anywhere; text-wrap: balance;
}
.cd-where { display: flex; align-items: baseline; color: #e1eadd; font-size: .95rem; overflow-wrap: anywhere; }
.cd-hero .cd-where { margin-top: 14px; }
.cd-where i { flex: none; margin-right: 7px; color: #b8d0ba; }
.cd-hero-actions { display: flex; align-items: center; flex-wrap: wrap; margin: 17px -8px -4px 0; }
.cd-hero-actions > * { margin: 4px 8px 4px 0; }
.cd-btn, body.nh-clinic-detail .cd-shell .cd-btn {
    display: inline-flex; justify-content: center; align-items: center; min-height: 43px;
    padding: 9px 16px; border: 1px solid transparent; border-radius: 8px;
    font: 650 .88rem/1.35 var(--cd-font); text-align: center; text-decoration: none; cursor: pointer;
}
.cd-btn i { margin-right: 8px; }
body.nh-clinic-detail .cd-shell .cd-btn--light { background: var(--cd-sage); color: #203d2e; }
body.nh-clinic-detail .cd-shell .cd-btn--light:hover { background: #e7f3cd; }
.cd-hero :focus-visible { outline-color: #dce9be; }
.cd-cover { position: relative; display: block; min-height: 100%; background: #456456; }
.cd-cover img { display: block; position: absolute; width: 100%; height: 100%; object-fit: cover; }
.cd-zoom {
    position: absolute; right: 16px; bottom: 14px; display: inline-flex; align-items: center;
    padding: 6px 10px; border-radius: 6px; background: #15392fe8; color: white; font-size: .78rem; font-weight: 650;
}
.cd-zoom i { margin-right: 6px; }
.cd-hero--plain { position: relative; display: block; min-height: 0; }
.cd-hero--plain .cd-lead { position: relative; z-index: 1; width: 86%; max-width: 950px; }
.cd-pattern { position: absolute; overflow: hidden; right: 0; top: 0; bottom: 0; width: 28%; pointer-events: none; }
.cd-pattern::before, .cd-pattern::after {
    position: absolute; content: ""; width: 260px; height: 410px; right: -34px; bottom: -220px;
    border: 1px solid #709980; border-radius: 150px 150px 0 0; transform: rotate(17deg);
    box-shadow: 0 0 0 16px #214538, 0 0 0 17px #557a64, 0 0 0 34px #214538, 0 0 0 35px #496f5b;
    opacity: .62;
}
.cd-pattern::after { right: -185px; bottom: -135px; opacity: .36; }
.cd-jumps { display: flex; flex-wrap: wrap; padding: 6px 0 0; border-bottom: 1px solid #d1d9cd; }
body.nh-clinic-detail .cd-jumps a {
    display: inline-flex; align-items: center; min-height: 48px; padding: 4px 0;
    color: #435b4d; font-size: .87rem; font-weight: 650; text-decoration: none;
}
.cd-jumps a { margin-right: 26px; }
body.nh-clinic-detail .cd-jumps a:hover { text-decoration: underline; text-underline-offset: 5px; }
.cd-count { display: inline-flex; align-items: center; margin-left: 8px; padding: 2px 7px; border-radius: 5px; background: #e4ecdf; color: #345b40; font: 650 .76rem/1.35 var(--cd-font); }
.cd-layout {
    display: grid; grid-template-columns: minmax(0, 1fr) minmax(260px, 31%); align-items: start;
    grid-template-areas: "content side"; gap: clamp(22px, 4vw, 56px);
    padding: 30px 0 clamp(42px, 6vw, 80px);
}
.cd-layout--full { grid-template-columns: minmax(0, 1fr); grid-template-areas: "content"; max-width: 900px; }
.cd-content { grid-area: content; min-width: 0; }
.cd-section { min-width: 0; padding: 0 0 27px; }
.cd-section + .cd-section { padding-top: 25px; border-top: 1px solid var(--cd-line); }
.cd-shell [id] { scroll-margin-top: 90px; }
.cd-section h2, .cd-contact h2 {
    font: 600 clamp(1.4rem, 2.1vw, 1.9rem)/1.25 var(--cd-font); letter-spacing: -.028em; color: var(--cd-ink);
}
.cd-head { display: flex; align-items: center; flex-wrap: wrap; }
.cd-prose, .cd-review-body { white-space: pre-line; overflow-wrap: anywhere; }
.cd-section .cd-prose { margin-top: 12px; color: #3f5148; line-height: 1.75; }
.cd-theme-list { list-style: none; margin: 14px 0 0; padding: 0; display: flex; flex-wrap: wrap; }
.cd-theme-list li { display: inline-flex; align-items: baseline; padding: 6px 11px; margin: 0 7px 7px 0; border: 1px solid #cfdccc; border-radius: 7px; background: #edf3e8; color: #36593f; font-size: .87rem; overflow-wrap: anywhere; }
.cd-theme-list i { margin-right: 6px; flex: none; }
.cd-pricelist { margin-top:14px; border:1px solid var(--cd-line); border-radius:10px; overflow:hidden; background:var(--cd-paper); }
.cd-pricelist-group { padding:10px 14px; background:#edf3e8; color:#36593f; font-size:.82rem; font-weight:700; }
.cd-pricelist-row { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; padding:12px 14px; border-top:1px solid var(--cd-line); }
.cd-pricelist-row:first-child { border-top:0; }
.cd-pricelist-name { min-width:0; color:var(--cd-ink); font-size:.91rem; overflow-wrap:anywhere; }
.cd-pricelist-price { flex:none; text-align:right; color:var(--cd-ink); font-size:.91rem; font-weight:750; font-variant-numeric:tabular-nums; white-space:nowrap; }
.cd-pricelist-price del { margin-right:6px; color:var(--cd-muted); font-size:.78rem; font-weight:450; }
.cd-contact {
    grid-area: side; min-width: 0; padding: 21px 23px; border: 1px solid var(--cd-line);
    border-radius: 13px; background: var(--cd-paper);
}
.cd-contact h2 { font-size: 1.25rem; }
.cd-contact dl > div { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--cd-line); }
.cd-contact dt { color: var(--cd-muted); font-size: .78rem; font-weight: 550; }
.cd-contact dt i { margin-right: 5px; }
.cd-contact dd { margin-top: 4px; font-weight: 600; font-size: .98rem; overflow-wrap: anywhere; }
body.nh-clinic-detail .cd-contact a { color: #245640; text-decoration: underline; text-decoration-color: #a7b9a6; text-underline-offset: 3px; }
.cd-map {
    display: block; width: 100%; min-width: 0; height: 455px; margin-top: 17px;
    border: 1px solid var(--cd-line); border-radius: 9px; background: #eaf0e6;
}
@media (min-width: 941px) {
    .cd-layout--mapped { grid-template-columns: minmax(0, 1fr) minmax(350px, 33%); }
}
.cd-staff { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; padding: 0; margin: 15px 0 0; list-style: none; }
.cd-staff li { min-width: 0; }
body.nh-clinic-detail .cd-staff a {
    display: grid; grid-template-columns: 46px minmax(0, 1fr) 16px; align-items: center; gap: 12px;
    height: 100%; min-height: 84px; padding: 13px; border: 1px solid var(--cd-line);
    border-radius: 10px; background: var(--cd-paper); color: var(--cd-ink); text-decoration: none;
}
body.nh-clinic-detail .cd-staff a:hover, body.nh-clinic-detail .cd-staff a:focus-visible {
    background: #f1f6eb; border-color: #9eb79f;
}
.cd-staff-face {
    display: grid; place-items: center; width: 46px; height: 46px; overflow: hidden;
    border-radius: 50%; background: #e0ebdb; color: #315641; font-size: .9rem; font-weight: 700;
}
.cd-staff-face img { width: 100%; height: 100%; object-fit: cover; }
.cd-staff-name { display: block; font-weight: 650; line-height: 1.35; overflow-wrap: anywhere; }
.cd-staff-role { display: block; margin-top: 4px; color: var(--cd-muted); font-size: .83rem; line-height: 1.42; overflow-wrap: anywhere; }
.cd-staff-arrow { color: #426d54; }
@media (max-width: 680px) {
    .cd-staff { grid-template-columns: minmax(0,1fr); }
    body.nh-clinic-detail .cd-staff a { min-height: 74px; }
}
.cd-gallery { display: grid; grid-template-columns: repeat(3, minmax(0,1fr)); gap: 10px; margin-top: 14px; }
.cd-photo { position: relative; display: block; overflow: hidden; border-radius: 9px; background: #e3eadf; }
.cd-photo::before { display: block; content: ""; padding-top: 66%; }
.cd-photo img { display: block; position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; }
.cd-more { margin-top: 9px; }
.cd-more summary { width: fit-content; color: #315b41; padding: 6px 0; font-size: .88rem; font-weight: 650; cursor: pointer; }
.cd-viewer {
    position: fixed; top: 0; right: 0; bottom: 0; left: 0; margin: auto; padding: 0; width: min(930px, calc(100% - 28px)); max-height: 92vh;
    border: 1px solid #748379; border-radius: 12px; overflow: auto; background: #14251f; color: white; font-family: var(--cd-font);
}
.cd-viewer:not([open]) { display: none; }
.cd-viewer::backdrop { background: rgba(8,21,15,.8); }
.cd-viewbar { display: flex; align-items: center; justify-content: space-between; padding: 9px 13px; }
.cd-viewbar button { cursor: pointer; border: 1px solid #789084; color: #fff; background: #254335; border-radius: 6px; min-width: 40px; min-height: 40px; margin-left: 4px; }
.cd-viewer img { display: block; width: 100%; height: min(68vh, 640px); object-fit: contain; }
.cd-review-score i { color: #946d13; margin-right: 5px; font-size: .82em; }
.cd-review { margin-top: 12px; padding: 17px 18px; border: 1px solid var(--cd-line); border-radius: 10px; background: var(--cd-paper); }
.cd-review-top { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.cd-byline { color: var(--cd-ink); font-size: .89rem; font-weight: 650; overflow-wrap: anywhere; }
.cd-date { color: var(--cd-muted); font-size: .78rem; display: inline-block; margin-left: 6px; font-weight: 400; }
.cd-review-score { font-size: .82rem; font-weight: 650; color: #594722; }
.cd-review .cd-review-body { margin-top: 8px; font-size: .92rem; line-height: 1.62; color: #3b5043; }
.cd-review dl { margin-top: 9px; }
.cd-review dt { font-size: .80rem; color: #4e6857; font-weight: 650; }
.cd-review dd { white-space: pre-line; font-size: .9rem; margin: 1px 0 7px; overflow-wrap: anywhere; }
.cd-shell .cd-note { color: var(--cd-muted); font-size: .93rem; margin-top: 12px; }
.cd-pages { margin-top: 16px; }
.cd-pages .pagination { flex-wrap: wrap; }
.cd-pages .pagination .active .page-link { color: white; background: var(--cd-pine); border-color: var(--cd-pine); }
@media (max-width: 880px) {
    .cd-layout { grid-template-columns: minmax(0,1fr) minmax(225px,32%); gap: 22px; }
    .cd-layout--full { grid-template-columns: minmax(0,1fr); }
    .cd-contact { padding: 16px; }
}
@media (min-width: 681px) and (max-width: 940px) {
    .cd-layout--mapped { grid-template-columns: minmax(0, 1fr); grid-template-areas: "side" "content"; }
    .cd-layout--mapped .cd-contact {
        display: grid; grid-template-columns: minmax(0, .85fr) minmax(0, 1.15fr);
        grid-template-rows: auto 1fr; column-gap: 24px;
    }
    .cd-layout--mapped .cd-contact h2, .cd-layout--mapped .cd-contact dl { grid-column: 1; }
    .cd-layout--mapped .cd-map { grid-area: 1 / 2 / 3 / 3; margin: 0; }
}
@media (max-width: 680px) {
    .cd-shell { width: calc(100% - 32px); }
    .cd-backbar { padding: 8px 0; }
    .cd-hero { display: flex; flex-direction: column; min-height: auto; border-radius: 13px; }
    .cd-lead, .cd-hero--plain .cd-lead { align-self: stretch; width: auto; padding: 22px 19px; }
    .cd-cover { min-height: 0; height: clamp(125px, 35vw, 208px); }
    .cd-pattern { width: 21%; opacity: .5; }
    .cd-type { margin-bottom: 8px; }
    .cd-hero h1 { font-size: clamp(1.75rem, 6.5vw, 2.55rem); }
    .cd-hero .cd-where { margin-top: 9px; font-size: .87rem; }
    .cd-hero-actions { margin-top: 10px; }
    .cd-jumps a { margin-right: 16px; }
    .nh-clinic-detail .cd-jumps a[href="#contacts"] { display: none; }
    .cd-layout, .cd-layout--full { display: flex; flex-direction: column; gap: 0; padding-top: 18px; }
    .cd-content, .cd-contact { width: 100%; }
    .cd-contact { margin-bottom: 20px; }
    .cd-map { margin-top: 14px; }
    .cd-gallery { gap: 6px; }
    .cd-section { padding-bottom: 20px; }
    .cd-section + .cd-section { padding-top: 19px; }
}
@media (max-width: 375px) {
    .cd-shell { width: calc(100% - 22px); }
    .cd-hero-actions .cd-btn { padding: 8px 10px; }
    .cd-jumps a { margin-right: 12px; }
    body.nh-clinic-detail .cd-jumps a { font-size: .8rem; }
    .cd-gallery { grid-template-columns: repeat(2,minmax(0,1fr)); }
}
</style>
@include('main.partials.directory-review-assets')
@endsection

@section('page_header')
    <div class="cd-shell">
        <nav class="cd-backbar" aria-label="Навигация по каталогу">
            <a class="cd-back" href="{{ route('main.clinics') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i>Врачи и клиники</a>
        </nav>
        <header @class(['cd-hero', 'cd-hero--plain' => $photos->isEmpty()])>
            <div class="cd-lead">
                @if(in_array($clinic->clinic_type, ['outpatient', 'inpatient'], true))
                    <div class="cd-type"><i class="bi bi-hospital" aria-hidden="true"></i>{{ $clinic->clinic_type === 'inpatient' ? 'Стационар' : 'Амбулаторная клиника' }}</div>
                @endif
                <h1>{{ $clinic->name }}</h1>
                @if($address || filled($clinic->city))
                    <p class="cd-where"><i class="bi bi-geo-alt" aria-hidden="true"></i><span>{{ $address ?: $clinic->city }}</span></p>
                @endif
                <div class="cd-hero-actions">
                    @include('main.partials.directory-rating-link', ['ratingLabel' => 'Рейтинг клиники'])
                    @if($phones->firstWhere('href'))
                        <a class="cd-btn cd-btn--light" href="{{ $phones->firstWhere('href')['href'] }}"><i class="bi bi-telephone" aria-hidden="true"></i>Позвонить</a>
                    @endif
                </div>
            </div>
            @if($photos->isNotEmpty())
                <a class="cd-cover" href="{{ $photos->first() }}" data-cd-cover aria-label="Открыть фотографии клиники">
                    <img src="{{ $photos->first() }}" alt="" fetchpriority="high">
                    <span class="cd-zoom"><i class="bi bi-images" aria-hidden="true"></i>{{ $photos->count() }} фото</span>
                </a>
            @else
                <div class="cd-pattern" aria-hidden="true"></div>
            @endif
        </header>
    </div>
@endsection

@section('main')
    <div class="cd-shell">
        <nav class="cd-jumps" aria-label="Разделы карточки">
            @if($description)<a href="#about">О клинике</a>@endif
            <a href="#staff">Врачи</a>
            @if($services->isNotEmpty())<a href="#services">Услуги</a>@endif
            @if($clinicPricelist->isNotEmpty())<a href="#pricelist">Прайс-лист</a>@endif
            @if($photos->count() > 1)<a href="#photos">Фотографии</a>@endif
            <a href="#reviews">Отзывы<span class="cd-count">{{ $reviews->total() }}</span></a>
            @if($address || $phones->isNotEmpty() || $mapEmbedUrl)<a href="#contacts">Контакты</a>@endif
        </nav>

        <div @class(['cd-layout', 'cd-layout--mapped' => (bool) $mapEmbedUrl, 'cd-layout--full' => !$address && $phones->isEmpty() && !$mapEmbedUrl])>
            @if($address || $phones->isNotEmpty() || $mapEmbedUrl)
                <aside id="contacts" class="cd-contact" aria-labelledby="cd-contact-title">
                    <h2 id="cd-contact-title">Контакты</h2>
                    <dl>
                        @if($address)
                            <div><dt><i class="bi bi-geo-alt" aria-hidden="true"></i>Адрес</dt><dd>{{ $address }}</dd></div>
                        @endif
                        @foreach($phones as $phone)
                            <div>
                                <dt><i class="bi bi-telephone" aria-hidden="true"></i>{{ $phone['caption'] ?: 'Телефон' }}</dt>
                                <dd>@if($phone['href'])<a href="{{ $phone['href'] }}">{{ $phone['label'] }}</a>@else{{ $phone['label'] }}@endif</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if($mapEmbedUrl)
                        <iframe class="cd-map" title="Клиника на Яндекс Картах"
                                src="{{ $mapEmbedUrl }}" loading="eager" referrerpolicy="no-referrer" allowfullscreen></iframe>
                    @endif
                </aside>
            @endif

            <div class="cd-content">
                @if($description)
                    <section class="cd-section" id="about" aria-labelledby="cd-about-title">
                        <h2 id="cd-about-title">О клинике</h2>
                        <p class="cd-prose">{{ $description }}</p>
                    </section>
                @endif

                <section class="cd-section" id="staff" aria-labelledby="cd-staff-title">
                    <div class="cd-head"><h2 id="cd-staff-title">Врачи клиники</h2>@if($staffDoctors->total() > 0)<span class="cd-count">{{ $staffDoctors->total() }}</span>@endif</div>
                    @if($staffDoctors->count() > 0)
                        <ul class="cd-staff">
                            @foreach($staffDoctors as $person)
                                <li>
                                    <a href="{{ $person['url'] }}" data-cd-doctor="{{ $person['id'] }}" aria-label="Открыть карточку врача {{ $person['name'] }}">
                                        <span class="cd-staff-face" aria-hidden="true">
                                            @if($person['photo'])
                                                <img src="{{ $person['photo'] }}" alt="" loading="lazy" width="46" height="46">
                                            @else
                                                {{ $person['initials'] }}
                                            @endif
                                        </span>
                                        <span>
                                            <span class="cd-staff-name">{{ $person['name'] }}</span>
                                            @if($person['profession'])<span class="cd-staff-role">{{ $person['profession'] }}</span>@endif
                                        </span>
                                        <i class="bi bi-arrow-right cd-staff-arrow" aria-hidden="true"></i>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                        @if($staffDoctors->hasPages())
                            <div class="cd-pages">{{ $staffDoctors->links('pagination::bootstrap-5') }}</div>
                        @endif
                    @elseif($staffDoctors->total() > 0)
                        <p class="cd-note">На этой странице нет врачей. <a href="{{ $staffDoctors->url(1) }}">К началу списка</a></p>
                    @else
                        <p class="cd-note">В справочнике пока нет врачей этой клиники.</p>
                    @endif
                </section>

                @if($services->isNotEmpty())
                    <section class="cd-section" id="services" aria-labelledby="cd-services-title">
                        <h2 id="cd-services-title">Услуги</h2>
                        <ul class="cd-theme-list">
                            @foreach($services as $service)
                                <li><i class="bi bi-check2" aria-hidden="true"></i>{{ $service }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if($clinicPricelist->isNotEmpty())
                    <section class="cd-section" id="pricelist" aria-labelledby="cd-pricelist-title">
                        <h2 id="cd-pricelist-title">Прайс-лист клиники</h2>
                        <div class="cd-pricelist">
                            @foreach($clinicPricelist->groupBy('group') as $group => $items)
                                @if($group)<div class="cd-pricelist-group">{{ $group }}</div>@endif
                                @foreach($items as $item)
                                    <div class="cd-pricelist-row">
                                        <span class="cd-pricelist-name">{{ $item->name }}</span>
                                        <strong class="cd-pricelist-price">
                                            @if($item->discount_price > 0 && $item->discount_price < $item->price)
                                                <del>{{ number_format($item->price, 0, ',', ' ') }} ₽</del>{{ number_format($item->discount_price, 0, ',', ' ') }} ₽
                                            @elseif($item->price == 0) Бесплатно
                                            @else {{ number_format($item->price, 0, ',', ' ') }} ₽
                                            @endif
                                        </strong>
                                    </div>
                                @endforeach
                            @endforeach
                        </div>
                    </section>
                @endif

                @if($photos->count() > 1)
                    <section class="cd-section" id="photos" aria-labelledby="cd-photos-title">
                        <div class="cd-head"><h2 id="cd-photos-title">Фотографии</h2><span class="cd-count">{{ $photos->count() }}</span></div>
                        <div class="cd-gallery">
                            @foreach($photos->take(3) as $index => $photo)
                                <a class="cd-photo" href="{{ $photo }}" data-cd-photo aria-label="Открыть фото {{ $index + 1 }}"><img src="{{ $photo }}" alt="" loading="lazy"></a>
                            @endforeach
                        </div>
                        @if($photos->count() > 3)
                            <details class="cd-more">
                                <summary>Ещё {{ $photos->count() - 3 }} фото</summary>
                                <div class="cd-gallery">
                                    @foreach($photos->slice(3) as $index => $photo)
                                        <a class="cd-photo" href="{{ $photo }}" data-cd-photo aria-label="Открыть фото {{ $index + 1 }}"><img src="{{ $photo }}" alt="" loading="lazy"></a>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </section>
                @endif

                <section class="cd-section" id="reviews" aria-labelledby="cd-reviews-title">
                    <div class="cd-head"><h2 id="cd-reviews-title">Отзывы</h2><span class="cd-count">{{ $reviews->total() }}</span></div>
                    @include('main.partials.directory-review-panel', [
                        'ratingLabel' => 'Рейтинг клиники', 'clinicFields' => true,
                        'reviewUrl' => route('main.clinics.form.feedback-create', $clinic->id),
                        'reviewErrors' => $errors->clinicReview, 'postedReview' => $hasReviewed,
                        'reviewSuccess' => session('clinicReviewSuccess'),
                    ])
                    @if($reviews->total() === 0)
                        <p class="cd-note">Об этой клинике пока нет отзывов.</p>
                    @endif
                    @foreach($reviews as $review)
                        <article class="cd-review">
                            <div class="cd-review-top">
                                <p class="cd-byline">{{ $review['author'] }} @if($review['date'])<span class="cd-date">{{ $review['date'] }}</span>@endif</p>
                                @if($review['mark'] !== null)
                                    <span class="cd-review-score" aria-label="Оценка {{ $review['mark'] }} из 5"><i class="bi bi-star-fill" aria-hidden="true"></i>{{ $review['mark'] }} / 5</span>
                                @endif
                            </div>
                            @if($review['description'])<p class="cd-review-body">{{ $review['description'] }}</p>@endif
                            @if($review['positive'] || $review['negative'])
                                <dl>
                                    @if($review['positive'])<dt>Понравилось</dt><dd>{{ $review['positive'] }}</dd>@endif
                                    @if($review['negative'])<dt>Можно улучшить</dt><dd>{{ $review['negative'] }}</dd>@endif
                                </dl>
                            @endif
                        </article>
                    @endforeach
                    @if($reviews->hasPages())<div class="cd-pages">{{ $reviews->links('pagination::bootstrap-5') }}</div>@endif

                </section>
            </div>
        </div>
    </div>

    @if($photos->isNotEmpty())
        <dialog class="cd-viewer" data-cd-viewer aria-label="Фотографии клиники">
            <div class="cd-viewbar">
                <span data-cd-counter aria-live="polite"></span>
                <div>
                    @if($photos->count() > 1)
                        <button type="button" data-cd-prev aria-label="Предыдущее фото"><i class="bi bi-arrow-left" aria-hidden="true"></i></button>
                        <button type="button" data-cd-next aria-label="Следующее фото"><i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                    @endif
                    <button type="button" data-cd-close aria-label="Закрыть просмотр"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                </div>
            </div>
            <img data-cd-large alt="Фотография клиники">
        </dialog>
    @endif
    <script>
        (() => {
            const viewer = document.querySelector('[data-cd-viewer]');
            if (!viewer || typeof viewer.showModal !== 'function') return;
            const cover = document.querySelector('[data-cd-cover]');
            const thumbs = Array.from(document.querySelectorAll('[data-cd-photo]'));
            const gallery = thumbs.length ? thumbs : [cover];
            const photo = viewer.querySelector('[data-cd-large]');
            const counter = viewer.querySelector('[data-cd-counter]');
            const close = viewer.querySelector('[data-cd-close]');
            let current = 0;
            let opener;
            function display(index) {
                current = (index + gallery.length) % gallery.length;
                photo.src = gallery[current].href;
                photo.alt = 'Фото клиники ' + (current + 1);
                counter.textContent = (current + 1) + ' из ' + gallery.length;
            }
            [cover, ...thumbs].forEach(link => {
                link.addEventListener('click', event => {
                    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                    event.preventDefault();
                    opener = link;
                    display(link === cover ? 0 : thumbs.indexOf(link));
                    viewer.showModal();
                    close.focus();
                });
            });
            close.addEventListener('click', () => viewer.close());
            viewer.addEventListener('close', () => { if (opener) opener.focus(); });
            viewer.addEventListener('click', event => { if (event.target === viewer) viewer.close(); });
            if (gallery.length > 1) {
                viewer.querySelector('[data-cd-prev]').addEventListener('click', () => display(current - 1));
                viewer.querySelector('[data-cd-next]').addEventListener('click', () => display(current + 1));
                viewer.addEventListener('keydown', event => {
                    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                        event.preventDefault();
                        display(current + (event.key === 'ArrowLeft' ? -1 : 1));
                    }
                });
            }
        })();
    </script>
@endsection
