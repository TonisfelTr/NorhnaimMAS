<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Заявки сотрудников и врачей — Норхнейм</title>
    <link rel="stylesheet" href="{{ asset('css/staff-registration-review.css') }}">
</head>
<body class="review-page">
<a class="skip-link" href="#queue">Перейти к заявкам</a>
<header class="topbar">
    <div class="wrap topbar-inner">
        <a class="brand" href="{{ route('main.index') }}">
            <img src="{{ asset('images/staff-review-brand.png') }}" width="42" height="44" alt="">
            <span><strong>Норхнейм</strong><small>Клиническая система</small></span>
        </a>
        <a class="home-link" href="{{ route('main.index') }}"><span aria-hidden="true">←</span> На главную</a>
    </div>
</header>

<main class="wrap workspace">
    <section class="masthead" aria-labelledby="page-title">
        <div class="mast-copy">
            <p class="scope"><span class="scope-dot" aria-hidden="true"></span>
                @if($platform && $managedClinics->isNotEmpty())
                    Платформа и клиника
                @elseif($platform)
                    Администратор платформы
                @else
                    Администратор клиники
                @endif
            </p>
            <h1 id="page-title">Заявки сотрудников и врачей</h1>
            <p class="mast-description">
                @if($platform && $managedClinics->isNotEmpty())
                    Проверяйте квалификацию врачей и рассматривайте заявки сотрудников своих клиник.
                @elseif($platform)
                    Проверяйте квалификацию врачей и документы для частной практики.
                @else
                    Проверяйте сведения о сотрудниках и подтверждайте их работу в вашей клинике.
                @endif
            </p>
            @if($reviewTools || $managedClinics->isNotEmpty() || ($platform && $awaitingClinics->isNotEmpty()))
                <a class="rail-shortcut" href="#admin-tools">К инструментам <span class="jump-arrow" aria-hidden="true"></span></a>
            @endif
        </div>
        <div class="mast-art" aria-hidden="true">
            <div class="file-stack">
                <div class="folder-back"></div>
                <div class="sheet-back"></div>
                <div class="sheet-front">
                    <span class="sheet-portrait"></span>
                    <span class="sheet-lines"></span>
                    <span class="sheet-rule"></span>
                    <span class="sheet-seal"></span>
                </div>
            </div>
        </div>
    </section>

    @if(session('success'))
        <p class="message message-success" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <div class="message message-error" role="alert">
            <strong>Проверьте введённые данные</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <div @class(['workspace-grid', 'with-rail' => $reviewTools || $managedClinics->isNotEmpty() || ($platform && $awaitingClinics->isNotEmpty())])>
        <section class="queue" id="queue" aria-labelledby="queue-title">
            <header class="section-head">
                <div class="section-title"><h2 id="queue-title">Очередь заявок</h2><span class="count">{{ $applications->total() }}</span></div>
                @if($applications->isNotEmpty())
                    <span class="sort-label"><span class="glyph glyph-sort" aria-hidden="true"></span> По дате подачи</span>
                @endif
            </header>

            @forelse($applications as $application)
                <details id="request-{{ $application->id }}" class="application" @if($reviewOld['review_application_id'] === (string)$application->id) open @endif>
                    <summary class="application-summary">
                        <span aria-hidden="true" class="avatar avatar-{{ $application->request_type }}">{{ $reviewRows[$application->id]['initials'] }}</span>
                        <span class="app-main">
                            <span class="app-reference">Заявка №{{ $application->id }}@if($application->submitted_at)<span class="date-divider" aria-hidden="true">·</span><time datetime="{{ $application->submitted_at->format('c') }}">{{ $application->submitted_at->format('d.m.Y, H:i') }}</time>@endif</span>
                            <strong class="person-name">{{ $reviewRows[$application->id]['name'] }}</strong>
                            <span class="job-line">{{ \App\Services\PublicRegistrationService::TYPES[$application->request_type] ?? $application->request_type }}@if($application->clinic?->name)<span class="dot" aria-hidden="true">·</span>{{ $application->clinic->name }}@endif</span>
                        </span>
                        <span class="stage stage-{{ $application->status }}">{{ $reviewRows[$application->id]['stage'] }}</span>
                        <span class="disclosure-control" aria-hidden="true"><span class="chevron"></span></span>
                    </summary>
                    <div class="app-body">
                        <section class="dossier" aria-labelledby="data-title-{{ $application->id }}">
                            <h3 id="data-title-{{ $application->id }}">Сведения о заявителе</h3>
                            <dl class="field-list">
                                @foreach($reviewRows[$application->id]['details'] as $label => $value)
                                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                @endforeach
                            </dl>
                            @if($reviewRows[$application->id]['registryUrl'])
                                <a class="detail-link" href="{{ $reviewRows[$application->id]['registryUrl'] }}">Открыть проверки этой заявки <span aria-hidden="true">→</span></a>
                            @endif
                        </section>
                        <form class="decision-form" method="POST" action="{{ route('registration.review.decide', $application->id) }}" aria-labelledby="decision-title-{{ $application->id }}">
                            @csrf
                            <input type="hidden" name="review_application_id" value="{{ $application->id }}">
                            <h3 id="decision-title-{{ $application->id }}">Решение по заявке</h3>
                            @if(config('registration_registry.approval_required') && in_array($application->request_type, ['doctor', 'private_doctor'], true))
                                <input type="hidden" name="registry_decision_version" value="{{ \App\Services\RegistrationReviewService::registryDecisionVersion($application) }}">
                                <p class="field-help">Перед подтверждением нужны актуальные ручные проверки официальных реестров администратором платформы.</p>
                            @endif
                            @if($application->request_type === 'laborant')
                                <label class="control-label" for="lab-{{ $application->id }}">Назначить лабораторию</label>
                                <select id="lab-{{ $application->id }}" name="laboratory_id">
                                    <option value="">{{ $application->status === 'clinic_confirmed' ? 'Выберите лабораторию для активации' : 'Подтвердить без активации' }}</option>
                                    @foreach(($laboratories->get($application->clinic_id) ?? collect()) as $lab)
                                        <option value="{{ $lab->id }}" @selected((int)($reviewOld['review_application_id'] === (string)$application->id ? $reviewOld['laboratory_id'] : ($application->payload['laboratory_id'] ?? 0)) === (int)$lab->id)>{{ $lab->name }}</option>
                                    @endforeach
                                </select>
                            @endif
                            @if($application->request_type === 'private_doctor')
                                <input type="hidden" name="review_version" value="{{ \App\Services\PrivatePracticeRegistration::reviewVersion($application) }}">
                                <p class="field-help">Сверьте личность врача, сведения об ИП, действие лицензии, разрешённые виды медицинской деятельности и адрес практики.</p>
                            @endif
                            @if($platformRechecks[$application->id])
                                <p class="field-help">После повторной проверки квалификации потребуется новое подтверждение от клиники.</p>
                            @endif
                            <label class="checkbox-line"><input type="checkbox" name="checked" value="1"><span>Я проверил сведения и подтверждающие документы заявителя</span></label>
                            <label class="control-label" for="comment-{{ $application->id }}">Комментарий <span>Обязателен при отклонении</span></label>
                            <textarea id="comment-{{ $application->id }}" name="comment" rows="3" maxlength="1000" aria-describedby="comment-help-{{ $application->id }}">{{ $reviewOld['review_application_id'] === (string)$application->id ? $reviewOld['comment'] : '' }}</textarea>
                            <p class="control-hint" id="comment-help-{{ $application->id }}">Опишите решение без медицинских данных и номеров документов.</p>
                            <div class="form-actions">
                                @if($platformRechecks[$application->id])
                                    <button class="primary-button" type="submit" name="decision" value="reconfirm_platform">Повторно подтвердить квалификацию</button>
                                @endif
                                @if(!$platformRechecks[$application->id] || $clinicDecisions[$application->id])
                                    <button class="primary-button" type="submit" name="decision" value="confirm">
                                        @if($platformRechecks[$application->id])
                                            Подтвердить от имени клиники
                                        @elseif($application->request_type === 'registrar')
                                            Подтвердить и активировать регистратора
                                        @else
                                            Подтвердить сведения
                                        @endif
                                    </button>
                                    @if($application->status !== 'clinic_confirmed')
                                        <button class="reject-button" type="submit" name="decision" value="reject">Отклонить</button>
                                    @endif
                                @endif
                            </div>
                        </form>
                    </div>
                </details>
            @empty
                <div class="empty-state">
                    <span class="empty-art" aria-hidden="true"><span class="empty-card"></span><span class="empty-tick"></span></span>
                    <h3>В очереди пока нет заявок</h3>
                    <p>Здесь появятся заявки, которые вы можете рассмотреть.</p>
                </div>
            @endforelse

            @if($applications->hasPages())
                <nav class="pagination" aria-label="Страницы заявок">
                    @if($applications->onFirstPage())
                        <span class="page-button inactive" aria-disabled="true">← Назад</span>
                    @else
                        <a class="page-button" rel="prev" href="{{ $applications->previousPageUrl() }}#queue">← Назад</a>
                    @endif
                    <span class="page-index">Страница {{ $applications->currentPage() }} из {{ $applications->lastPage() }}</span>
                    <span class="page-numbers">
                        @if($applications->currentPage() > 2)
                            <a href="{{ $applications->url(1) }}#queue" aria-label="Страница 1">1</a>
                            @if($applications->currentPage() > 3)<span aria-hidden="true">…</span>@endif
                        @endif
                        @foreach($applications->getUrlRange(max(1, min($applications->currentPage(), $applications->lastPage()) - 1), min($applications->lastPage(), $applications->currentPage() + 1)) as $page => $url)
                            @if($page === $applications->currentPage())
                                <span aria-label="Страница {{ $page }}" aria-current="page">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}#queue" aria-label="Страница {{ $page }}">{{ $page }}</a>
                            @endif
                        @endforeach
                        @if($applications->currentPage() < $applications->lastPage() - 1)
                            @if($applications->currentPage() < $applications->lastPage() - 2)<span aria-hidden="true">…</span>@endif
                            <a href="{{ $applications->url($applications->lastPage()) }}#queue" aria-label="Страница {{ $applications->lastPage() }}">{{ $applications->lastPage() }}</a>
                        @endif
                    </span>
                    @if($applications->hasMorePages())
                        <a class="page-button" rel="next" href="{{ $applications->nextPageUrl() }}#queue">Далее →</a>
                    @else
                        <span class="page-button inactive" aria-disabled="true">Далее →</span>
                    @endif
                </nav>
            @endif
        </section>

        @if($reviewTools || $managedClinics->isNotEmpty() || ($platform && $awaitingClinics->isNotEmpty()))
            <aside class="rail" id="admin-tools" tabindex="-1" aria-label="Инструменты администратора">
                @if($reviewTools)
                    <nav class="tool-panel" aria-labelledby="tools-title">
                        <h2 id="tools-title">Связанные разделы</h2>
                        <ul class="tool-list">
                            @foreach($reviewTools as $tool)
                                <li><a href="{{ $tool['url'] }}"><span class="tool-glyph" aria-hidden="true"><span class="glyph glyph-{{ $tool['icon'] }}"></span></span><span>{{ $tool['label'] }}</span><span class="tool-arrow" aria-hidden="true"></span></a></li>
                            @endforeach
                        </ul>
                    </nav>
                @endif
                @if($platform && $awaitingClinics->isNotEmpty())
                    <section class="rail-panel awaiting-panel">
                        <h2>Ожидают решения клиник</h2>
                        <ul class="clinic-list">
                            @foreach($awaitingClinics as $clinic)
                                <li><span>{{ $clinic->name }} <small>ID {{ $clinic->id }}</small></span><b>{{ $clinic->total }}</b></li>
                            @endforeach
                        </ul>
                        <p>Если в клинике нет активного администратора, назначьте его в системе управления доступом.</p>
                    </section>
                @endif
                @if($managedClinics->isNotEmpty())
                    <details class="rail-panel lab-panel" @if($reviewOld['registration_review_form'] === 'laboratory') open @endif>
                        <summary><span class="tool-glyph" aria-hidden="true"><span class="glyph glyph-lab"></span></span><strong>Добавить лабораторию</strong><span class="chevron" aria-hidden="true"></span></summary>
                        <form method="POST" action="{{ route('registration.review.laboratories.store') }}">
                            @csrf
                            <input type="hidden" name="registration_review_form" value="laboratory">
                            <label class="control-label" for="new-lab-clinic">Клиника</label>
                            <select id="new-lab-clinic" name="clinic_id" required>
                                @foreach($managedClinics as $clinic)
                                    <option value="{{ $clinic->id }}" @selected($reviewOld['registration_review_form'] === 'laboratory' && $reviewOld['clinic_id'] === (string)$clinic->id)>{{ $clinic->name }}</option>
                                @endforeach
                            </select>
                            <label class="control-label" for="new-lab-name">Название лаборатории</label>
                            <input type="text" id="new-lab-name" name="name" value="{{ $reviewOld['registration_review_form'] === 'laboratory' ? $reviewOld['name'] : '' }}" maxlength="255" required>
                            <button type="submit" class="primary-button">Создать лабораторию</button>
                        </form>
                    </details>
                @endif
            </aside>
        @endif
    </div>
</main>
</body>
</html>
