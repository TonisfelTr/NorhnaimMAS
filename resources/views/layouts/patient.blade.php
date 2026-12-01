<!doctype html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title') - Панель пациента СМА Норхнейм</title>

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    >
    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >
    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >
    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >
    <link
        href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700&family=Montserrat:wght@500;600;700&display=swap"
        rel="stylesheet"
    >

    @vite(['resources/sass/patients.sass'])
    @yield('assets')
    <!-- PATIENT_PAGE_HEADER_V1 -->
    <link rel="stylesheet" href="{{ asset('css/patient-page-header.css') }}?v=20261119-header1">
    
    <link rel="stylesheet" href="{{ asset('css/patient-activity.css') }}?v=20261121-portal1">
    
</head>

<body class="patient-panel-body" data-patient-user-id="{{ auth()->id() }}">
    <div
        id="patientSidebarBackdrop"
        class="patient-sidebar-backdrop"
        aria-hidden="true"
    ></div>

    <header class="patient-mobile-header">
        <button
            type="button"
            class="patient-mobile-header__menu"
            id="patientSidebarOpen"
            aria-label="Открыть меню"
            aria-controls="patientSidebar"
            aria-expanded="false"
        >
            <i class="bi bi-list"></i>
        </button>

        <a
            href="{{ route('patients.dashboard') }}"
            class="patient-mobile-header__brand"
        >
            <span class="patient-mobile-header__symbol">
                <i class="bi bi-heart-pulse-fill"></i>
            </span>
            <span>
                Норхнейм
                <small>Панель пациента</small>
            </span>
        </a>
    </header>

    <aside
        id="patientSidebar"
        class="patient-sidebar"
        aria-label="Навигация панели пациента"
    >
        <div class="patient-sidebar__top">
            <a
                class="patient-sidebar__brand"
                href="{{ route('patients.dashboard') }}"
            >
                <span class="patient-sidebar__brand-icon">
                    <i class="bi bi-heart-pulse-fill"></i>
                </span>

                <span class="patient-sidebar__brand-copy">
                    <strong>Норхнейм</strong>
                    <small>ПАНЕЛЬ ПАЦИЕНТА</small>
                </span>
            </a>

            <button
                type="button"
                id="patientSidebarClose"
                class="patient-sidebar__close"
                aria-label="Закрыть меню"
            >
                <i class="bi bi-x-lg"></i>
            </button>
        </div>

        <div class="patient-sidebar__scroll">
            <div class="patient-sidebar__group">
                <div class="patient-sidebar__heading">
                    <span>Моё лечение</span>
                </div>

                <nav aria-label="Основные разделы">
                    <ul class="patient-sidebar__nav">
                        <li>
                            <a
                                href="{{ route('patients.dashboard') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.dashboard')])
                                @if(request()->routeIs('patients.dashboard')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-grid-1x2-fill"></i>
                                </span>
                                <span>Обзор</span>
                            </a>
                        </li>
                        <li>
                            <a
                                href="{{ route('patients.profile.index') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.profile.*')])
                                @if(request()->routeIs('patients.profile.*')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-person-vcard"></i>
                                </span>
                                <span>Мой профиль</span>
                            </a>
                        </li>

                        <li>
                            <a
                                href="{{ route('patients.calendar') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.calendar')])
                                @if(request()->routeIs('patients.calendar')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-calendar3"></i>
                                </span>
                                <span>Календарь</span>
                            </a>
                        </li>
                        {{-- norhnaim:patient-identity-review-portal:v1 --}}
                        @if(config('patient_identity_review.enabled') === true && \App\Services\PatientLinkingService::canUseIdentity(auth()->user()))
                            <li>
                                <a href="{{ route('patients.identity-review.index') }}"
                                   @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.identity-review.*')])
                                   @if(request()->routeIs('patients.identity-review.*')) aria-current="page" @endif>
                                    <span class="patient-sidebar__link-icon"><i class="bi bi-person-check" aria-hidden="true"></i></span>
                                    <span>Мои заявки на идентификацию</span>
                                </a>
                            </li>
                        @endif
                        {{-- norhnaim:patient-attachment-portal:v1 --}}
                        @if(config('patient_attachments.enabled') === true && \Illuminate\Support\Facades\Route::has('patients.attachments.index'))
                            <li>
                                <a href="{{ route('patients.attachments.index') }}"
                                   @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.attachments.*')])
                                   @if(request()->routeIs('patients.attachments.*')) aria-current="page" @endif>
                                    <span class="patient-sidebar__link-icon"><i class="bi bi-hospital" aria-hidden="true"></i></span>
                                    <span>Мои клиники и врачи</span>
                                </a>
                            </li>
                        @endif
                        <li>
                            <a href="{{ route('patients.history.index') }}"
                               @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.history.*')])
                               @if(request()->routeIs('patients.history.*')) aria-current="page" @endif>
                                <span class="patient-sidebar__link-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                                <span>История обращений</span>
                            </a>
                        </li>

                        <li>
                            <a href="{{ route('patients.diagnoses.index') }}"
                               @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.diagnoses.*')])
                               @if(request()->routeIs('patients.diagnoses.*')) aria-current="page" @endif>
                                <span class="patient-sidebar__link-icon"><i class="bi bi-clipboard2-pulse" aria-hidden="true"></i></span>
                                <span>Мои диагнозы</span>
                            </a>
                        </li>
                        <li>
                            <a
                                href="{{ route('patients.assignments.index') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.assignments.*')])
                                @if(request()->routeIs('patients.assignments.*')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-capsule-pill"></i>
                                </span>
                                <span>Назначения</span>
                            </a>
                        </li>

                        <li>
                            <a href="{{ route('patients.research.index') }}"
                               class="patient-sidebar__link {{ request()->routeIs('patients.research.*') ? 'is-active' : '' }}"
                               title="Исследования" aria-label="Исследования"
                               @if(request()->routeIs('patients.research.*')) aria-current="page" @endif>
                                <span class="patient-sidebar__link-icon"><i class="bi bi-activity" aria-hidden="true"></i></span>
                                <span>Исследования</span>
                            </a>
                        </li>
                    </ul>
                </nav>
            </div>

            <div class="patient-sidebar__group">
                <div class="patient-sidebar__heading">
                    <span>Сервисы</span>
                </div>

                <nav aria-label="Сервисы пациента">
                    <ul class="patient-sidebar__nav">
                        <li>
                            <a
                                href="{{ route('patients.tests.index') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.tests.*')])
                                @if(request()->routeIs('patients.tests.*')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-ui-checks-grid"></i>
                                </span>
                                <span>Тестирования</span>
                            </a>
                        </li>

                        <li>
                            <a
                                href="{{ route('patients.documents.index') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.documents.*')])
                                @if(request()->routeIs('patients.documents.*')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-file-earmark-medical"></i>
                                </span>
                                <span>Документы</span>
                            </a>
                        </li>

                        <li>
                            <a
                                href="{{ route('patients.telemedicine.index') }}"
                                @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.telemedicine.*')])
                                @if(request()->routeIs('patients.telemedicine.*')) aria-current="page" @endif
                            >
                                <span class="patient-sidebar__link-icon">
                                    <i class="bi bi-camera-video"></i>
                                </span>
                                <span>Телемедицина</span>
                            </a>
                        </li>
                        <li>
                            <a href="{{ route('patients.notifications.index') }}"
                               @class(['patient-sidebar__link', 'is-active' => request()->routeIs('patients.notifications.*')])
                               @if(request()->routeIs('patients.notifications.*')) aria-current="page" @endif>
                                <span class="patient-sidebar__link-icon"><i class="bi bi-bell" aria-hidden="true"></i></span>
                                <span>Уведомления</span>
                                @if(($patientNotificationUnreadCount ?? 0) > 0)
                                    <span class="patient-notification-count">{{ $patientNotificationUnreadCount > 99 ? '99+' : $patientNotificationUnreadCount }}</span>
                                @endif
                            </a>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>

        <div class="patient-sidebar__footer">
            <div class="patient-sidebar__account">
                <span class="patient-sidebar__avatar">
                    {{ mb_strtoupper(mb_substr(auth()->user()->login ?? 'П', 0, 1)) }}
                </span>

                <span class="patient-sidebar__account-copy">
                    <strong>
                        {{ $patient?->name ?? auth()->user()->login }}
                    </strong>
                    <small>
                        {{ $patient ? 'Моя медицинская карта' : 'Учётная запись пациента' }}
                    </small>
                </span>
            </div>

            <div class="patient-sidebar__footer-actions">
                @if(\Illuminate\Support\Facades\Schema::hasTable('balance_topups') && \App\Billing\BalanceAccess::allows(auth()->user()))
                    <a href="{{ route('balance.index') }}"><i class="bi bi-wallet2" aria-hidden="true"></i>Баланс</a>
                @endif
                <a href="{{ route('main.index') }}">
                    <i class="bi bi-box-arrow-up-right"></i>
                    На сайт
                </a>

                <a href="{{ route('actions.logout') }}">
                    <i class="bi bi-box-arrow-right"></i>
                    Выйти
                </a>
            </div>
        </div>
    </aside>

    <main class="patient-main">
        @yield('content')
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const body = document.body;
            const sidebar = document.getElementById('patientSidebar');
            const backdrop = document.getElementById('patientSidebarBackdrop');
            const openButton = document.getElementById('patientSidebarOpen');
            const closeButton = document.getElementById('patientSidebarClose');

            function openSidebar() {
                body.classList.add('patient-sidebar-open');
                openButton?.setAttribute('aria-expanded', 'true');
                backdrop?.setAttribute('aria-hidden', 'false');
            }

            function closeSidebar() {
                body.classList.remove('patient-sidebar-open');
                openButton?.setAttribute('aria-expanded', 'false');
                backdrop?.setAttribute('aria-hidden', 'true');
            }

            openButton?.addEventListener('click', openSidebar);
            closeButton?.addEventListener('click', closeSidebar);
            backdrop?.addEventListener('click', closeSidebar);

            window.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    closeSidebar();
                }
            });

            sidebar?.querySelectorAll('a').forEach(function (link) {
                link.addEventListener('click', function () {
                    if (window.innerWidth < 992) {
                        closeSidebar();
                    }
                });
            });
        });
    </script>

    @yield('scripts')
    
    <script src="{{ asset('js/norhnaim-patient-notifications-ws.js') }}?v=2" defer></script>
</body>
</html>
