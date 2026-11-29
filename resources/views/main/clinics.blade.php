@extends('layouts.welcome')
@section('title', 'Врачи и клиники')
@section('body_class', 'nh-public-page nh-directory')

@section('assets')
<style>
.nh-directory {
    --dir-paper: #f7f7f2;
    --dir-card: #fffefa;
    --dir-ink: #17382f;
    --dir-muted: #50635b;
    --dir-rule: #d9dfd5;
    --dir-sans: Manrope, "Segoe UI", sans-serif;
    --dir-serif: Georgia, "Times New Roman", serif;
    background: var(--dir-paper);
    color: var(--dir-ink);
}
body.nh-directory main { background: var(--dir-paper); }
.nh-dir *, .nh-dir *::before, .nh-dir *::after { box-sizing: border-box; }
.nh-dir {
    width: min(1200px, calc(100% - 64px));
    margin-left: auto; margin-right: auto;
    font-family: var(--dir-sans);
}
.nh-dir h1, .nh-dir h2, .nh-dir h3, .nh-dir p, .nh-dir dl, .nh-dir dd { margin: 0; }
body.nh-directory .nh-dir a { color: var(--dir-ink); text-decoration: none; }
.nh-dir :is(a, button, input):focus-visible { outline: 3px solid #287c67; outline-offset: 4px; }
.nh-dir .dir-sr {
    position: absolute; width: 1px; height: 1px; overflow: hidden;
    clip-path: inset(50%); white-space: nowrap; padding: 0; border: 0;
}
.dir-mast { padding-top: 22px; }
.dir-hero {
    position: relative; isolation: isolate; overflow: hidden;
    display: grid; grid-template-columns: 57% 43%;
    border-radius: 20px; background: #193e34; color: #fffff6;
}
.dir-hero__picture { position: absolute; top: 0; right: 0; bottom: 0; width: 45%; z-index: -1; }
.dir-hero__picture img { width: 100%; height: 100%; display: block; object-fit: cover; object-position: 60% 51%; }
.dir-hero__picture::after {
    content: ""; position: absolute; top: 0; right: 0; bottom: 0; left: 0;
    background: linear-gradient(90deg, #193e34 0%, rgba(25,62,52,.62) 10%, rgba(25,62,52,.04) 43%);
}
.dir-hero__content { grid-column: 1; padding: 28px 12px 33px clamp(24px, 3.5vw, 50px); min-width: 0; }
.dir-crumb { display: flex; align-items: center; font-size: .78rem; line-height: 1.4; color: #d7e4d7; }
body.nh-directory .dir-crumb a { color: #f4f7ee; text-decoration: underline; text-decoration-color: #89a398; text-underline-offset: 3px; }
.dir-crumb > * + * { margin-left: 9px; }
.dir-crumb .bi { font-size: .67rem; }
.nh-dir .dir-hero h1 {
    margin: 21px 0 8px; font-family: var(--dir-sans); font-weight: 600; letter-spacing: -.035em;
    font-size: clamp(2.25rem, 4.5vw, 3.75rem); line-height: 1.12; color: #fffff6; overflow-wrap: break-word;
}
.dir-hero__accent { color: #d9e6bd; }
.nh-dir .dir-hero__text { color: #dfebdf; font-size: clamp(.87rem, 1.23vw, 1rem); line-height: 1.55; }
.dir-search {
    display: flex; align-items: center;
    width: min(100%, 542px); margin-top: 23px; padding: 5px 5px 5px 14px;
    min-height: 52px; border-radius: 10px; background: #fffefa; color: var(--dir-ink);
}
.dir-search:focus-within { box-shadow: 0 0 0 3px #97c7ac; }
.dir-search > .bi { margin-right: 9px; color: #52695d; font-size: 1.1rem; }
.dir-search input {
    flex: 1; min-width: 0; width: 100%; height: 42px; padding: 0;
    font: inherit; font-size: 1rem; border: 0; background: transparent; color: #16392c; border-radius: 0;
}
.dir-search input::placeholder { color: #627168; opacity: 1; }
.dir-search input:focus-visible { outline: 0; }
.dir-search button {
    margin-left: 7px; min-height: 42px; display: inline-flex; align-items: center; justify-content: center;
    border: 1px solid #cad7ac; padding: 0 17px; border-radius: 6px;
    background: #dce9be; color: #203d2e; font: 700 .9rem/1.1 Manrope, sans-serif; cursor: pointer;
}
.dir-search button .bi { margin-left: 8px; }
.dir-search button:hover { background: #cfdcae; }
.dir-results { padding-bottom: clamp(48px, 7vw, 94px); scroll-margin-top: 88px; }
.dir-nav {
    display: flex; align-items: stretch; margin-top: 17px;
    border-bottom: 1px solid #cfd7cd;
}
body.nh-directory .dir-nav__link {
    position: relative; display: inline-flex; align-items: center;
    padding: 16px 3px 15px; font-size: 1rem; font-weight: 650; line-height: 1.3; color: #56655b;
}
.dir-nav__link + .dir-nav__link { margin-left: 28px; }
.dir-nav__link > .bi { margin-right: 7px; font-size: 1.1em; }
body.nh-directory .dir-nav__link[aria-current="page"], body.nh-directory .dir-nav__link:hover { color: var(--dir-ink); }
.dir-nav__link[aria-current="page"]::after {
    position: absolute; content: ""; left: 0; right: 0; bottom: -1px; height: 3px; border-radius: 3px; background: #286049;
}
.dir-nav__count {
    margin-left: 7px; display: inline-grid; place-items: center; min-width: 24px; padding: 2px 6px; border-radius: 5px;
    background: #e8ebe3; color: #546253; font-size: .72rem; font-weight: 700; font-variant-numeric: tabular-nums;
}
.dir-nav__link[aria-current="page"] .dir-nav__count { background: #dce9db; color: #2d503b; }
.dir-heading {
    display: flex; align-items: baseline; justify-content: space-between; flex-wrap: wrap; gap: 6px 18px;
    margin: 25px 0 17px;
}
.nh-dir .dir-heading h2 {
    font-family: var(--dir-sans); font-size: clamp(1.55rem, 2.6vw, 2.125rem); line-height: 1.23;
    font-weight: 600; letter-spacing: -.026em; color: var(--dir-ink); overflow-wrap: anywhere;
}
.dir-heading__range { font-size: .84rem; color: var(--dir-muted); font-variant-numeric: tabular-nums; }
.dir-context { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin: -3px 0 16px; }
.dir-context__value { font-size: .86rem; color: var(--dir-muted); overflow-wrap: anywhere; }
body.nh-directory .dir-text-link { color: #2a5b45; text-underline-offset: 3px; text-decoration: underline; font-weight: 600; }
.dir-context .dir-text-link { font-size: .84rem; }
.dir-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 20px; }
.dir-card {
    display: flex; flex-direction: column; min-width: 0; overflow: hidden;
    background: var(--dir-card); border: 1px solid var(--dir-rule); border-radius: 14px;
}
.dir-card:hover, .dir-card:focus-within { border-color: #9bad9e; }
.dir-cover {
    position: relative; flex: none; overflow: hidden; height: clamp(135px, 13vw, 186px); background: #e0e8dd;
}
.dir-cover > img { width: 100%; height: 100%; display: block; object-fit: cover; }
.dir-cover--empty {
    display: grid; place-items: center;
    background-color: #e1e9df;
    background-image: repeating-linear-gradient(0deg, transparent 0 23px, #748d7714 23px 24px),
                      repeating-linear-gradient(90deg, transparent 0 23px, #748d7714 23px 24px);
}
.dir-cover__mark {
    display: grid; place-items: center; width: 58px; height: 58px; border-radius: 50%;
    border: 1px solid #c1d0c1; background: #f0f4ea; color: #456a53; font-size: 1.55rem;
}
.dir-rating {
    display: inline-flex; align-items: center; width: max-content; padding: 5px 8px;
    background: #fcfaeb; color: #59491c; border-radius: 6px; font: 700 .78rem/1.12 Manrope, sans-serif;
    font-variant-numeric: tabular-nums;
}
.dir-rating .bi { margin-right: 4px; color: #926a13; font-size: .78em; }
.dir-cover .dir-rating { position: absolute; top: 11px; right: 11px; }
.dir-card__body { display: flex; flex-direction: column; flex: 1; min-width: 0; padding: 20px 21px 15px; }
.nh-dir .dir-card h3 {
    color: var(--dir-ink); font: 650 clamp(1.05rem, 1.5vw, 1.25rem)/1.34 Manrope, "Segoe UI", sans-serif;
    letter-spacing: -.028em; overflow-wrap: anywhere;
}
.dir-address, .dir-place {
    display: flex; align-items: baseline; font-size: .85rem; line-height: 1.5;
    color: var(--dir-muted); overflow-wrap: anywhere;
}
.nh-dir .dir-address, .nh-dir .dir-place { margin-top: 8px; }
.dir-address > .bi, .dir-place > .bi { flex: none; margin-right: 6px; color: #54785f; }
.nh-dir .dir-summary { color: #4b5c52; font-size: .88rem; line-height: 1.63; margin-top: 11px; overflow-wrap: anywhere; }
.dir-card__foot { margin-top: auto; padding-top: 16px; }
body.nh-directory .dir-open {
    display: flex; justify-content: space-between; align-items: center; gap: 9px;
    border-top: 1px solid var(--dir-rule); padding: 11px 0 0; min-height: 43px;
    color: #28553d; font-size: .86rem; font-weight: 700;
}
.dir-open .bi {
    display: grid; place-items: center; flex: none; width: 29px; height: 29px;
    border: 1px solid #c6d6c6; border-radius: 50%; font-size: .86rem;
}
.dir-open:hover .bi, .dir-open:focus-visible .bi { color: #fff; background: #29573e; border-color: #29573e; }
.dir-person { display: flex; align-items: flex-start; min-width: 0; }
.dir-avatar {
    flex: none; width: 66px; height: 76px; border-radius: 9px; overflow: hidden;
    display: grid; place-items: center; background: #e2eadf; color: #416347;
    font: 400 1.45rem/1 var(--dir-serif); letter-spacing: -.03em;
}
.dir-avatar img { display: block; width: 100%; height: 100%; object-fit: cover; object-position: center 28%; }
.dir-person__info { flex: 1; min-width: 0; margin-left: 13px; }
.nh-dir .dir-specialty { margin-top: 4px; color: #4f6556; font-size: .86rem; line-height: 1.4; overflow-wrap: anywhere; }
.nh-dir .dir-credential { margin-top: 3px; color: var(--dir-muted); font-size: .76rem; line-height: 1.45; }
.dir-person .dir-rating { margin-top: 7px; }
.nh-dir .dir-facts {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(min(106px, 100%), 1fr)); gap: 7px 12px;
    padding: 11px 13px; margin-top: 15px; border-radius: 7px; background: #f0f3eb;
}
.dir-facts dt { font-size: .72rem; color: #50624f; font-weight: 500; }
.dir-facts dd { font-size: .93rem; color: #25452f; font-weight: 650; line-height: 1.45; }
body.nh-directory .dir-place a { text-decoration: underline; text-underline-offset: 2px; text-decoration-color: #a6b6a6; }
.dir-empty { border: 1px dashed #b6c5b6; border-radius: 13px; padding: 34px clamp(16px, 4vw, 50px); background: #f0f3ea; }
.nh-dir .dir-empty h3 { margin-bottom: 7px; font: 600 1.38rem/1.3 var(--dir-sans); }
.nh-dir .dir-empty p { color: var(--dir-muted); line-height: 1.6; }
.dir-empty__actions { display: flex; flex-wrap: wrap; gap: 6px 20px; margin-top: 10px; }
.dir-empty__actions a { padding-block: 5px; }
.dir-pages { margin-top: 24px; color: var(--dir-muted); }
.dir-pages .pagination { flex-wrap: wrap; gap: 4px; margin: 0; }
.dir-pages .pagination .page-link { color: var(--dir-ink); }
.dir-pages .pagination .active .page-link { background: #28573f; color: white; border-color: #28573f; }

@media (max-width: 980px) {
    .dir-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
    .dir-hero { grid-template-columns: 63% 37%; }
    .dir-hero__picture { width: 39%; }
}
@media (max-width: 720px) {
    .nh-dir { width: calc(100% - 32px); }
    .dir-mast { padding-top: 12px; }
    .dir-hero { display: block; border-radius: 15px; }
    .dir-hero__content { max-width: 560px; padding: 20px 19px 22px; }
    .dir-hero__picture { width: 59%; opacity: .48; }
    .dir-hero__picture::after { background: linear-gradient(90deg, #193e34 2%, rgba(25,62,52,.3) 70%), linear-gradient(0deg, #193e34 0%, transparent 92%); }
    .nh-dir .dir-hero h1 { margin-top: 18px; font-size: clamp(1.8rem, 7.8vw, 2.7rem); }
    .nh-dir .dir-hero__text { max-width: 35ch; }
    .dir-search { margin-top: 17px; }
    .dir-nav { margin-top: 7px; }
    .dir-heading { margin: 20px 0 14px; }
    .dir-cover { height: clamp(136px, 34vw, 195px); }
}
@media (max-width: 560px) {
    .dir-grid { grid-template-columns: 1fr; gap: 13px; }
    .dir-card__body { padding: 16px 17px 12px; }
    .dir-nav__link + .dir-nav__link { margin-left: 18px; }
    .dir-nav__link > .bi { display: none; }
    .dir-search { padding-left: 10px; }
    .dir-search button { padding: 0 12px; }
    .dir-search button .bi { display: none; }
    .dir-results { scroll-margin-top: 75px; }
    .dir-pages .pagination { margin: 0; }
}
@media (max-width: 359px) {
    .nh-dir { width: calc(100% - 22px); }
    .dir-hero__content { padding: 17px 14px; }
    .dir-search > .bi { display: none; }
    .dir-nav__link + .dir-nav__link { margin-left: 14px; }
}
</style>
@endsection

@section('page_header')
    <header class="nh-dir dir-mast">
        <div class="dir-hero">
            <div class="dir-hero__picture" aria-hidden="true">
                <img src="{{ asset('assets/directory/consultation-room.webp') }}" alt="" width="1067" height="800" fetchpriority="high">
            </div>
            <div class="dir-hero__content">
                <nav class="dir-crumb" aria-label="Хлебные крошки">
                    <a href="{{ route('main.index') }}">Главная</a>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                    <span aria-current="page">Справочник</span>
                </nav>
                <h1>Врачи и <span class="dir-hero__accent">клиники</span></h1>
                <p class="dir-hero__text">Адреса клиник, специалисты и стоимость приёма.</p>
                <form class="dir-search" role="search" action="{{ url()->current() }}#directory-results" method="get">
                    <input type="hidden" name="prefer" value="{{ $directoryTab }}">
                    <label for="directory-q" class="dir-sr">Поиск по названию клиники, фамилии врача или городу</label>
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input id="directory-q" type="search" name="q" maxlength="120" value="{{ $directoryQuery }}" placeholder="Название, ФИО, город" enterkeyhint="search">
                    <button type="submit">Найти <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                </form>
            </div>
        </div>
    </header>
@endsection

@section('main')
    <div class="nh-dir dir-results" id="directory-results">
        <nav class="dir-nav" aria-label="Разделы справочника">
            <a class="dir-nav__link" href="{{ $directoryLinks['clinics'] }}" @if($directoryTab === 'clinics') aria-current="page" @endif>
                <i class="bi bi-buildings" aria-hidden="true"></i> Клиники <span class="dir-nav__count">{{ $clinics->total() }}</span>
            </a>
            <a class="dir-nav__link" href="{{ $directoryLinks['doctors'] }}" @if($directoryTab === 'doctors') aria-current="page" @endif>
                <i class="bi bi-person" aria-hidden="true"></i> Врачи <span class="dir-nav__count">{{ $doctors->total() }}</span>
            </a>
        </nav>

        <section aria-labelledby="directory-heading">
            <div class="dir-heading">
                <h2 id="directory-heading">
                    @if($directoryQuery !== '' || $directoryCity)
                        {{ $directoryTab === 'doctors' ? 'Врачи' : 'Клиники' }}
                    @else
                        {{ $directoryTab === 'doctors' ? 'Все врачи' : 'Все клиники' }}
                    @endif
                </h2>
                @if($directoryTab === 'clinics' && $clinics->isNotEmpty())
                    <span class="dir-heading__range">{{ $clinics->firstItem() }}–{{ $clinics->lastItem() }} из {{ $clinics->total() }}</span>
                @elseif($directoryTab === 'doctors' && $doctors->isNotEmpty())
                    <span class="dir-heading__range">{{ $doctors->firstItem() }}–{{ $doctors->lastItem() }} из {{ $doctors->total() }}</span>
                @endif
            </div>
            @if($directoryQuery !== '' || $directoryCity)
                <div class="dir-context">
                    @if($directoryCity)
                        <span class="dir-context__value"><i class="bi bi-geo-alt" aria-hidden="true"></i> {{ $directoryCity }}</span>
                    @endif
                    @if($directoryQuery !== '')
                        <span class="dir-context__value">По запросу «{{ $directoryQuery }}»</span>
                        <a class="dir-text-link" href="{{ $directoryLinks['reset'] }}">Сбросить поиск</a>
                    @endif
                </div>
            @endif

            @if($directoryTab === 'clinics' && $clinics->isNotEmpty())
                <div class="dir-grid">
                    @foreach($clinics as $clinic)
                        <article class="dir-card">
                            <div @class(['dir-cover', 'dir-cover--empty' => !$clinic->directory_cover_url])>
                                @if($clinic->directory_cover_url)
                                    <img src="{{ $clinic->directory_cover_url }}" alt="" loading="lazy">
                                @else
                                    <span class="dir-cover__mark" aria-hidden="true"><i class="bi bi-buildings"></i></span>
                                @endif
                                @if($clinic->directory_rating > 0)
                                    <span class="dir-rating"><span class="dir-sr">Рейтинг </span><i class="bi bi-star-fill" aria-hidden="true"></i>{{ str_replace('.', ',', (string) round($clinic->directory_rating, 2)) }}</span>
                                @endif
                            </div>
                            <div class="dir-card__body">
                                <h3>{{ $clinic->name }}</h3>
                                @if(filled($clinic->address))
                                    <p class="dir-address"><i class="bi bi-geo-alt" aria-hidden="true"></i><span>{{ $clinic->address }}</span></p>
                                @endif
                                @if(filled(strip_tags($clinic->description ?? '')))
                                    <p class="dir-summary">{{ Str::limit(strip_tags($clinic->description), 135) }}</p>
                                @endif
                                <div class="dir-card__foot">
                                    <a class="dir-open" href="{{ route('main.clinics.form', $clinic->id) }}">
                                        <span>О клинике<span class="dir-sr"> — {{ $clinic->name }}</span></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                @if($clinics->hasPages())
                    <div class="dir-pages">{{ $clinics->links('pagination::bootstrap-5') }}</div>
                @endif
            @elseif($directoryTab === 'doctors' && $doctors->isNotEmpty())
                <div class="dir-grid">
                    @foreach($doctors as $doctor)
                        <article class="dir-card">
                            <div class="dir-card__body">
                                <div class="dir-person">
                                    <div class="dir-avatar" aria-hidden="true">
                                        @if($doctor->directory_photo_url)
                                            <img src="{{ $doctor->directory_photo_url }}" alt="" loading="lazy">
                                        @else
                                            {{ $doctor->initials }}
                                        @endif
                                    </div>
                                    <div class="dir-person__info">
                                        <h3>{{ $doctor->directory_name }}</h3>
                                        @if(filled($doctor->profession) || filled($doctor->status))
                                            <p class="dir-specialty">{{ $doctor->profession ?: $doctor->status }}</p>
                                        @endif
                                        @if(filled($doctor->profession) && filled($doctor->status) && $doctor->profession !== $doctor->status)
                                            <p class="dir-credential">{{ $doctor->status }}</p>
                                        @endif
                                        @if($doctor->directory_rating > 0)
                                            <span class="dir-rating"><span class="dir-sr">Рейтинг </span><i class="bi bi-star-fill" aria-hidden="true"></i>{{ str_replace('.', ',', (string) round($doctor->directory_rating, 2)) }}</span>
                                        @endif
                                    </div>
                                </div>
                                @if(filled($doctor->directory_fee) || filled($doctor->experience))
                                    <dl class="dir-facts">
                                        @if(filled($doctor->directory_fee))
                                            <div>
                                                <dt>Приём</dt>
                                                <dd>{{ $doctor->directory_fee }}</dd>
                                            </div>
                                        @endif
                                        @if(filled($doctor->experience))
                                            <div><dt>Стаж</dt><dd>{{ $doctor->experience }}</dd></div>
                                        @endif
                                    </dl>
                                @endif
                                @if($doctor->clinic_id && $doctor->clinic)
                                    <p class="dir-place"><i class="bi bi-buildings" aria-hidden="true"></i><a href="{{ route('main.clinics.form', $doctor->clinic_id) }}">{{ $doctor->clinic->name }}</a></p>
                                @endif
                                @if(filled($doctor->address_job))
                                    <p class="dir-address"><i class="bi bi-geo-alt" aria-hidden="true"></i><span>{{ $doctor->address_job }}</span></p>
                                @endif
                                @if(filled(strip_tags($doctor->about ?? '')))
                                    <p class="dir-summary">{{ Str::limit(strip_tags($doctor->about), 125) }}</p>
                                @endif
                                <div class="dir-card__foot">
                                    <a class="dir-open" href="{{ route('main.doctors.form', $doctor->id) }}">
                                        <span>Профиль врача<span class="dir-sr"> — {{ $doctor->directory_name }}</span></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                @if($doctors->hasPages())
                    <div class="dir-pages">{{ $doctors->links('pagination::bootstrap-5') }}</div>
                @endif
            @else
                <div class="dir-empty">
                    @if($directoryQuery !== '')
                        <h3>Совпадений в этом разделе нет</h3>
                        <p>Попробуйте другую фамилию, название или город.</p>
                    @else
                        <h3>{{ $directoryTab === 'doctors' ? 'На этой странице нет врачей' : 'На этой странице нет клиник' }}</h3>
                    @endif
                    <div class="dir-empty__actions">
                        @if($directoryTab === 'clinics' && $doctors->total() > 0)
                            <a class="dir-text-link" href="{{ $directoryLinks['doctors'] }}">Перейти к врачам ({{ $doctors->total() }})</a>
                        @elseif($directoryTab === 'doctors' && $clinics->total() > 0)
                            <a class="dir-text-link" href="{{ $directoryLinks['clinics'] }}">Перейти к клиникам ({{ $clinics->total() }})</a>
                        @endif
                        @if(($directoryTab === 'clinics' && $clinics->currentPage() > 1) || ($directoryTab === 'doctors' && $doctors->currentPage() > 1))
                            <a class="dir-text-link" href="{{ $directoryTab === 'clinics' ? $clinics->url(1) : $doctors->url(1) }}">На первую страницу</a>
                        @endif
                        @if($directoryCity)
                            <a class="dir-text-link" href="{{ route('main.clinics', ['section' => $directoryTab, 'q' => $directoryQuery]) }}#directory-results">Искать во всех городах</a>
                        @endif
                    </div>
                </div>
            @endif
        </section>
    </div>
@endsection
