@extends('registration.permission-shell')

@section('title', 'Полномочия проверки личности')
@section('symbol', 'identity')
@section('context', 'Администратор платформы')
@section('intro', 'Проверьте, кто вправе сверять личность пациентов в конкретной клинике, назначьте полномочие или отзовите его.')
@section('generic-errors', '1')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/registration-identity-panel.css') }}">
@endpush

@section('content')
<div class="access-columns idp-workspace">
    <div class="idp-main">
        <section class="access-panel idp-panel" aria-labelledby="scope-heading">
            <h2 id="scope-heading">Проверить полномочие</h2>
            <p class="idp-description">Укажите учётную запись сотрудника, клинику и категорию, в которой он проверяет документы.</p>
            <form method="GET" action="{{ route('registration.identity-review-permissions.index') }}" class="idp-form">
                <div class="idp-fields">
                    <div>
                        <label class="idp-label" for="idp-subject">ID сотрудника</label>
                        <input id="idp-subject" type="number" inputmode="numeric" name="subject_id" min="1" required
                               aria-describedby="idp-user-hint" value="{{ $scope['subject_id'] ?? '' }}">
                        <small id="idp-user-hint">ID учётной записи пользователя</small>
                    </div>
                    <div>
                        <label class="idp-label" for="idp-clinic">ID клиники</label>
                        <input id="idp-clinic" type="number" inputmode="numeric" name="clinic_id" min="1" required
                               aria-describedby="idp-clinic-hint" value="{{ $scope['clinic_id'] ?? '' }}">
                        <small id="idp-clinic-hint">Клиника, в которой работает сотрудник</small>
                    </div>
                </div>
                <fieldset class="idp-category">
                    <legend>Категория проверки</legend>
                    <div class="idp-choices">
                        <label class="idp-choice">
                            <input type="radio" name="target" value="administration" required @checked(($scope['target'] ?? 'administration') === 'administration')>
                            <span>Администрация клиники</span>
                        </label>
                        <label class="idp-choice">
                            <input type="radio" name="target" value="doctor" required @checked(($scope['target'] ?? '') === 'doctor')>
                            <span>Лечащий врач</span>
                        </label>
                    </div>
                </fieldset>
                <button class="idp-button" type="submit">Проверить полномочие</button>
            </form>
        </section>

        @if($scope)
            <section class="access-panel idp-panel idp-result" aria-labelledby="result-heading">
                <p class="access-kicker">Результат проверки</p>
                <h2 id="result-heading">Сотрудник №{{ $scope['subject_id'] }}</h2>
                <p class="idp-description">Клиника №{{ $scope['clinic_id'] }} · {{ $scope['target'] === 'doctor' ? 'Лечащий врач' : 'Администрация клиники' }}</p>
                <dl class="idp-states">
                    <div><dt>Назначение</dt><dd class="idp-state {{ $scope['active'] ? 'idp-yes' : 'idp-neutral' }}">
                        {{ $scope['active'] ? 'Выдано' : 'Не выдано' }}
                    </dd></div>
                    <div><dt>Условия допуска</dt><dd class="idp-state {{ $scope['eligible'] ? 'idp-yes' : 'idp-limited' }}">
                        {{ $scope['eligible'] ? 'Выполнены' : 'Не выполнены' }}
                    </dd></div>
                </dl>
                @if($scope['last_event'])
                    <p class="idp-event">Последнее решение №{{ $scope['version'] }} · сотрудник №{{ $scope['last_event']['actor_id'] }} · {{ $scope['last_event']['occurred_at'] }}</p>
                @endif
                @if(!$scope['eligible'])
                    <p class="idp-caution">{{ $scope['active'] ? 'Сотрудник больше не соответствует условиям допуска. Вы можете отозвать ранее выданное полномочие.' : 'Новое назначение станет доступно, когда сотрудник будет соответствовать условиям допуска.' }}</p>
                @endif
                @if($scope['active'] || $scope['eligible'])
                    <form method="POST" action="{{ route('registration.identity-review-permissions.decide') }}" class="idp-form idp-decision">
                        @csrf
                        @foreach(['subject_id', 'clinic_id', 'target', 'version'] as $key)
                            <input type="hidden" name="{{ $key }}" value="{{ $scope[$key] }}">
                        @endforeach
                        <input type="hidden" name="action" value="{{ $scope['active'] ? 'revoke' : 'grant' }}">
                        @if($scope['active'])
                            <div>
                                <label class="idp-label" for="idp-reason">Основание для отзыва</label>
                                <select id="idp-reason" name="reason">
                                    <option value="withdrawal">Отзыв назначения</option>
                                    <option value="staff_changed">Изменение полномочий сотрудника</option>
                                    <option value="security">Безопасность</option>
                                </select>
                            </div>
                        @else
                            <input type="hidden" name="reason" value="appointment">
                            <p class="idp-description">Назначайте полномочие сотруднику, которому поручена очная проверка оригиналов документов.</p>
                        @endif
                        <label class="idp-check"><input type="checkbox" name="checked" value="1" required>
                            <span>Подтверждаю основание решения, выбранную клинику и категорию проверки.</span>
                        </label>
                        <button class="idp-button {{ $scope['active'] ? 'idp-danger' : '' }}" type="submit">{{ $scope['active'] ? 'Отозвать полномочие' : 'Назначить полномочие' }}</button>
                    </form>
                @endif
            </section>
        @endif
    </div>

    <aside class="access-panel idp-guide" aria-labelledby="guide-heading">
        <h2 id="guide-heading">Где подать заявку?</h2>
        <section>
            <h3>Пациенту</h3>
            <p>В личном кабинете откройте «Мой профиль» → «Медицинская карта». Заполните форму и нажмите «Проверить данные и отправить заявку».</p>
            @if(config('patient_identity_review.enabled') === true)
                <p>Если нужна очная проверка, в разделе «Мои заявки на идентификацию» выберите клинику и получателя, затем нажмите «Получить код очной проверки».</p>
            @else
                <p>Портал очной проверки сейчас выключен. Статус заявки на привязку карты доступен в профиле пациента.</p>
            @endif
        </section>
        <section>
            <h3>Сотруднику</h3>
            <p>Администратор платформы назначает полномочие напрямую на этой странице.</p>
            @if(config('patient_identity_review.enabled') === true)
                <p>Для очной проверки откройте «Запросы пациентов» в панели врача либо «Проверка личности пациентов» в разделе заявок, если вам доступен этот пункт.</p>
            @endif
        </section>
    </aside>
</div>
@endsection
