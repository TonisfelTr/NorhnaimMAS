@extends('registration.permission-shell')

@section('title', 'Допуск к частной телемедицине')
@section('symbol', 'telemedicine')
@section('context', 'Администратор платформы')
@section('intro', 'Проверяйте документы частной практики и управляйте допуском врача к дистанционным приёмам.')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/registration-telemedicine-panel.css') }}">
@endpush

@section('content')
    <section class="tm-gate {{ config('private_telemedicine.booking_enabled') ? 'tm-gate-on' : 'tm-gate-off' }}" aria-labelledby="tm-gate-title">
        <span class="tm-gate-icon" aria-hidden="true"><span></span></span>
        <div>
            @if(config('private_telemedicine.booking_enabled'))
                <h2 id="tm-gate-title">Дистанционная запись включена на платформе</h2>
                <p>После выдачи допуска врач может открыть запись в своём кабинете.</p>
            @else
                <h2 id="tm-gate-title">Глобальная дистанционная запись выключена</h2>
                <p>Допуск можно оформить сейчас. Пациенты смогут записаться, когда запись включат на платформе и в кабинете врача.</p>
            @endif
        </div>
    </section>

    <div class="access-columns tm-layout">
        <section class="tm-directory" aria-labelledby="tm-doctors-title">
            <div class="tm-heading">
                <h2 id="tm-doctors-title">Частные врачи</h2>
                <a class="tm-process-link" href="#tm-process">Как появляется врач</a>
            </div>

            @forelse($items as $item)
                <details class="tm-card" @if(old('version') === $item['version']) open @endif>
                    <summary>
                        <span class="tm-doctor-icon" aria-hidden="true"></span>
                        <span class="tm-person">
                            <small>Врач №{{ $item['doctorId'] }} · Заявка №{{ $item['applicationId'] }}</small>
                            <strong>{{ $item['doctorName'] ?: 'Врач №'.$item['doctorId'] }}</strong>
                            @if($item['profession'])<span>{{ $item['profession'] }}</span>@endif
                        </span>
                        <span class="tm-badge {{ $item['eligible'] && $item['granted'] ? 'tm-badge-on' : 'tm-badge-off' }}">
                            {{ $item['eligible'] && $item['granted'] ? 'Допуск действует' : 'Без допуска' }}
                        </span>
                        <span class="tm-chevron" aria-hidden="true"></span>
                    </summary>
                    <div class="tm-dossier">
                        <h3>Сведения о практике</h3>
                        <dl class="tm-facts">
                            <div><dt>Организация</dt><dd>{{ $item['organizationName'] ?? 'Сведения недоступны' }}</dd></div>
                            <div><dt>Аккредитация до</dt><dd>{{ $item['accreditationUntil'] ?? 'Не подтверждена' }}</dd></div>
                            <div><dt>Медицинская лицензия</dt><dd>{{ $item['licenseNumber'] ?? 'Не подтверждена' }}@if($item['licenseUntil'])<br><small>До {{ $item['licenseUntil'] }}</small>@endif</dd></div>
                            <div><dt>Настройка дистанционной записи у врача</dt><dd>{{ $item['published'] ? 'Включена' : 'Выключена' }}</dd></div>
                        </dl>
                        @if($item['lastDecision'])
                            <div class="tm-event">
                                <h4>Последнее решение</h4>
                                <p><strong>{{ $item['lastDecision'] === 'grant' ? 'Разрешение выдано' : 'Разрешение отозвано' }}</strong> · {{ $item['lastAt'] }} · Администратор №{{ $item['lastActor'] }}</p>
                                @if($item['lastEvidence'])
                                    <p>Основание — {{ $item['lastEvidence'] }}</p>
                                @elseif($item['lastReason'])
                                    <p>Основание — {{ ['credentials' => 'Изменение или неподтверждённость полномочий', 'security' => 'Безопасность', 'request' => 'По обращению', 'other' => 'Иное административное основание', 'manual_verification' => 'Ручная проверка'][$item['lastReason']] ?? $item['lastReason'] }}</p>
                                @endif
                            </div>
                        @endif
                        @if(!$item['eligible'])
                            <p class="tm-warning">Выдача допуска недоступна. Проверьте статус частной практики, срок аккредитации, лицензию и часовой пояс приёма.</p>
                        @endif
                        @if($item['legacyFlag'] && !$item['granted'])
                            <p class="tm-warning">У врача установлен старый флаг телемедицины. Для новых сеансов требуется действующее решение администратора.</p>
                        @endif
                        @if((int)$item['doctorUserId'] === (int)auth()->id())
                            <p class="tm-note">Решение по вашему профилю принимает другой администратор платформы.</p>
                        @else
                            @if($item['eligible'] && !$item['granted'])
                                <form class="tm-action" method="POST" action="{{ route('registration.review.private-telemedicine.decide', $item['doctorId']) }}" aria-labelledby="tm-grant-{{ $item['doctorId'] }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="grant">
                                    <input type="hidden" name="version" value="{{ $item['version'] }}">
                                    <h4 id="tm-grant-{{ $item['doctorId'] }}">Выдача допуска</h4>
                                    <label for="tm-evidence-{{ $item['doctorId'] }}">Основание решения</label>
                                    <input id="tm-evidence-{{ $item['doctorId'] }}" type="text" name="evidence_reference" maxlength="160" required aria-describedby="tm-evidence-help-{{ $item['doctorId'] }}"
                                           value="{{ old('version') === $item['version'] && old('decision') === 'grant' && is_string(old('evidence_reference')) ? old('evidence_reference') : '' }}">
                                    <p class="tm-hint" id="tm-evidence-help-{{ $item['doctorId'] }}">Укажите ссылку на внутренний акт проверки или номер решения. Персональные и медицинские данные в это поле не вносят.</p>
                                    <label class="tm-check"><input type="checkbox" name="checked" value="1" required><span>Я проверил полномочия врача, допустимые виды деятельности и условия дистанционного оказания помощи.</span></label>
                                    <button type="submit" class="tm-primary">Предоставить разрешение</button>
                                </form>
                            @endif
                            @if($item['granted'] || $item['legacyFlag'] || $item['published'] || $item['lastDecision'] === 'grant')
                                <details class="tm-revoke" @if(old('version') === $item['version'] && old('decision') === 'revoke') open @endif>
                                    <summary>Отзыв разрешения <span class="tm-chevron" aria-hidden="true"></span></summary>
                                    <form class="tm-action" method="POST" action="{{ route('registration.review.private-telemedicine.decide', $item['doctorId']) }}">
                                        @csrf
                                        <input type="hidden" name="decision" value="revoke">
                                        <input type="hidden" name="version" value="{{ $item['version'] }}">
                                        <label for="tm-reason-{{ $item['doctorId'] }}">Причина отзыва</label>
                                        <select id="tm-reason-{{ $item['doctorId'] }}" name="reason_code" required>
                                            <option value="">Выберите причину</option>
                                            @foreach(['credentials' => 'Изменение или неподтверждённость полномочий', 'security' => 'Безопасность', 'request' => 'По обращению', 'other' => 'Иное административное основание'] as $code => $label)
                                                <option value="{{ $code }}" @selected(old('version') === $item['version'] && old('decision') === 'revoke' && old('reason_code') === $code)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <p class="tm-hint">После отзыва дистанционная запись у врача будет выключена.</p>
                                        <button class="tm-danger" type="submit">Отозвать разрешение</button>
                                    </form>
                                </details>
                            @endif
                        @endif
                    </div>
                </details>
            @empty
                <div class="tm-empty">
                    <div class="tm-empty-icon" aria-hidden="true"><span></span></div>
                    <h3>На этой странице пока нет врачей</h3>
                    <p>Профиль появится после одобрения регистрации и активации частной практики. Заявку врача до активации можно найти в очереди регистрации.</p>
                    <a href="{{ route('registration.review.index') }}" class="tm-primary">К заявкам на регистрацию</a>
                </div>
            @endforelse

            @if($doctors->hasPages())
                <nav class="tm-pagination" aria-label="Страницы списка врачей">
                    @unless($doctors->onFirstPage())<a rel="prev" href="{{ $doctors->previousPageUrl() }}#tm-doctors-title">Назад</a>@endunless
                    <span>Страница {{ $doctors->currentPage() }}</span>
                    @if($doctors->hasMorePages())<a rel="next" href="{{ $doctors->nextPageUrl() }}#tm-doctors-title">Далее</a>@endif
                </nav>
            @endif
        </section>

        <aside class="access-panel tm-guide" id="tm-process" aria-labelledby="tm-process-title">
            <h2 id="tm-process-title">Как врач получает допуск</h2>
            <ol class="tm-process-list">
                <li><strong>Регистрация врача</strong><p>На главной врач открывает «Авторизация» → «Регистрация» и выбирает «Частный врач». После подтверждения почты в «Статусе регистрации» можно дополнить сведения об ИП и лицензии.</p></li>
                <li><strong>Решение платформы</strong><p>После активации практики врач появляется в этом списке автоматически. Администратор сверяет квалификацию, лицензию и условия оказания помощи, затем оформляет допуск в карточке.</p></li>
                <li><strong>Открытие записи</strong><p>Когда дистанционная запись включена на платформе, врач открывает «Онлайн-запись» в кабинете частной практики и включает запись для своих пациентов после очного приёма.</p></li>
            </ol>
            <p class="tm-guide-note">Для новых дистанционных сеансов нужен действующий допуск. При выдаче и отзыве разрешения настройка дистанционной записи у врача сбрасывается. Очные приёмы идут по своему расписанию.</p>
        </aside>
    </div>
@endsection
