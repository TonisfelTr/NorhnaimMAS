@extends('layouts.welcome')
@section('title', 'Баланс')
@section('body_class', 'nh-wallet-page')
@section('assets')
    <link rel="stylesheet" href="{{ asset('assets/css/nh-wallet-v1.css') }}?v=1">
    <script defer src="{{ asset('assets/js/nh-wallet-v1.js') }}?v=1"></script>
@endsection
@section('page_header')
    <section class="nh-wallet-intro">
        <div class="nh-wallet-shell">
            <div class="nh-wallet-kicker"><i class="bi bi-wallet2" aria-hidden="true"></i> Личный кабинет / Финансы</div>
            <h1>Баланс и платежи</h1>
            <p>Пополняйте счёт, следите за операциями и управляйте оплатой услуг Норхнейма.</p>
        </div>
    </section>
@endsection
@section('main')
    @php
        $money = \App\Billing\Money::class;
        $scopeParams = $organization ? ['organization_id' => $organization->getKey()] : [];
    @endphp
    <div class="nh-wallet-shell nh-wallet-content">
        @if($organizations->isNotEmpty())
            <nav class="nh-wallet-accounts" aria-label="Выбор баланса">
                <a class="nh-wallet-account {{ !$organization ? 'is-current' : '' }}" href="{{ route('balance.index') }}" @if(!$organization) aria-current="page" @endif><i class="bi bi-person-circle"></i> Личный баланс</a>
                @foreach($organizations as $item)
                    <a class="nh-wallet-account {{ (string) $organization?->getKey() === (string) $item->getKey() ? 'is-current' : '' }}" href="{{ route('balance.index', ['organization_id' => $item->getKey()]) }}" @if((string) $organization?->getKey() === (string) $item->getKey()) aria-current="page" @endif><i class="bi bi-building"></i> {{ $item->name }}</a>
                @endforeach
            </nav>
        @endif
        @if($errors->any())
            <div class="nh-wallet-alert is-error" role="alert"><strong>Проверьте данные</strong>@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        @if(session('billing_error'))
            <div class="nh-wallet-alert is-error" role="alert">{{ session('billing_error') }}</div>
        @endif
        @if($enabled && $testMode)
            <div class="nh-wallet-alert"><i class="bi bi-info-circle"></i> Тестовый магазин. Платежи выполняются в тестовом режиме, не используйте реальные деньги.</div>
        @endif
        @if($focus)
            <div class="nh-wallet-alert {{ $focus->status === 'succeeded' ? 'is-success' : '' }}" role="status" @if(!$focus->isFinal()) data-wallet-status-url="{{ route('balance.topups.status', ['topup' => $focus->id] + $scopeParams) }}" @endif>
                <strong>Платёж {{ $focus->amountLabel() }} — {{ $focus->label() }}</strong>
                @if(!$focus->isFinal()) <p>Ожидаем подтверждение от платёжной системы. После него баланс изменится автоматически.</p> @endif
                @if($focus->status === 'canceled')<p>Платёж не завершён, средства не зачислены.</p>@endif
            </div>
        @endif
        <div class="nh-wallet-grid">
            <section class="nh-wallet-total" aria-labelledby="wallet-amount-title">
                <div class="nh-wallet-total-top"><span>{{ $organization ? 'БАЛАНС ОРГАНИЗАЦИИ' : 'ЛИЧНЫЙ БАЛАНС' }}</span><span class="nh-wallet-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span></div>
                <div class="nh-wallet-owner">{{ $organization?->name ?? $owner->login }}</div>
                <h2 id="wallet-amount-title" class="nh-wallet-amount">{{ $money::display($balanceMinor) }} <small>₽</small></h2>
                <p>{{ $balanceMinor < 0 ? 'Баланс отрицательный после возврата. Уточните состояние счёта перед оплатой услуг.' : 'Средства на оплату услуг Норхнейма.' }}</p>
                <div class="nh-wallet-total-foot"><i class="bi bi-shield-check" aria-hidden="true"></i><span>Зачисление только после подтверждения платежа.</span></div>
            </section>
            <section class="nh-wallet-card" id="topup" aria-labelledby="wallet-topup-title">
                <div class="nh-wallet-label">01 / Пополнение</div>
                <h2 id="wallet-topup-title">Пополнить баланс</h2>
                <p class="nh-wallet-muted">Выберите сумму. Вы будете перенаправлены на защищённую страницу ЮKassa.</p>
                @if(!$enabled)<div class="nh-wallet-alert">Приём платежей ещё не подключён. Средства не списываются.</div>@endif
                <form method="POST" action="{{ route('balance.topups.store') }}" data-wallet-topup>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    @if($organization)<input type="hidden" name="organization_id" value="{{ $organization->getKey() }}">@endif
                    <div class="nh-wallet-presets" aria-label="Готовые суммы">
                        @foreach([500, 1000, 3000, 5000] as $sum)
                            <button type="button" data-wallet-amount="{{ $sum }}" @disabled(!$enabled)>{{ number_format($sum, 0, '.', ' ') }} ₽</button>
                        @endforeach
                    </div>
                    <label class="nh-wallet-input-label" for="nh-wallet-sum">Сумма пополнения</label>
                    <div class="nh-wallet-input"><input id="nh-wallet-sum" name="amount" inputmode="decimal" type="text" maxlength="12" autocomplete="off" required placeholder="1 000" value="{{ is_scalar(old('amount')) ? old('amount') : '' }}" @disabled(!$enabled)><span>₽</span></div>
                    <p class="nh-wallet-hint">От 100 до 100 000 ₽ за один платёж.</p>
                    <button class="nh-wallet-btn" type="submit" @disabled(!$enabled)><i class="bi bi-credit-card" aria-hidden="true"></i> Перейти к оплате <i class="bi bi-arrow-up-right" aria-hidden="true"></i></button>
                    <p class="nh-wallet-hint">Карта и СБП — в зависимости от настроек магазина. Данные карты не передаются Норхнейму.</p>
                </form>
            </section>
        </div>
        <section class="nh-wallet-card nh-wallet-plans" aria-labelledby="wallet-plan-title">
            <div><div class="nh-wallet-label">02 / Тариф</div><h2 id="wallet-plan-title">Доступ к платформе</h2><p class="nh-wallet-muted">Подключение подписок и автоматическое списание ещё не включены. Пополнение само по себе не изменяет ваши права и тариф.</p></div>
            @if($plans->isNotEmpty())
                <div class="nh-wallet-plan-list">@foreach($plans as $plan)<div><strong>{{ $plan->name }}</strong><span>{{ $plan->is_starting_price && $plan->price_rub > 0 ? 'от ' : '' }}{{ $plan->displayPrice() }} / мес.</span></div>@endforeach</div>
            @else
                <a class="nh-wallet-link" href="{{ route('main.index') }}#nh-plans">Посмотреть тарифы <i class="bi bi-arrow-up-right"></i></a>
            @endif
        </section>
        <section class="nh-wallet-card" aria-labelledby="wallet-payments-title">
            <div class="nh-wallet-section-head"><div><div class="nh-wallet-label">03 / Платежи</div><h2 id="wallet-payments-title">Пополнения</h2><p class="nh-wallet-muted">Отслеживайте статус каждого платежа.</p></div><i class="bi bi-credit-card-2-front nh-wallet-section-icon" aria-hidden="true"></i></div>
            @if($topups->isEmpty())
                <div class="nh-wallet-empty"><i class="bi bi-credit-card" aria-hidden="true"></i><strong>Пополнений пока нет</strong><span>Ваши платежи появятся здесь.</span></div>
            @else
                <div class="nh-wallet-table-wrap"><table class="nh-wallet-table"><thead><tr><th>Дата и номер</th><th>Сумма</th><th>Статус</th><th>Действия</th></tr></thead><tbody>
                @foreach($topups as $payment)
                    <tr><td>{{ $payment->created_at->format('d.m.Y H:i') }}<small>{{ \Illuminate\Support\Str::limit($payment->id, 12, '…') }} @if($payment->is_test)· Тестовый@endif</small></td><td class="nh-wallet-numeric">{{ $payment->amountLabel() }}</td><td><span class="nh-wallet-status {{ $payment->status === 'succeeded' && $payment->refunded_minor === 0 ? 'is-paid' : '' }}">{{ $payment->label() }}</span>@if($payment->refunded_minor > 0)<small>Возврат: {{ $money::display($payment->refunded_minor) }} ₽</small>@endif</td>
                    <td><div class="nh-wallet-row-actions">
                        @if(!$payment->isFinal() && (int) $payment->user_id === (int) $owner->getKey())
                            <form method="POST" action="{{ route('balance.topups.resume', ['topup' => $payment->id] + $scopeParams) }}">@csrf<button class="nh-wallet-link" @disabled(!$enabled)>Продолжить</button></form>
                        @endif
                        @if(!$payment->isFinal() && $payment->provider_payment_id)
                            <form method="POST" action="{{ route('balance.topups.refresh', ['topup' => $payment->id] + $scopeParams) }}">@csrf<button class="nh-wallet-link" @disabled(!$enabled)>Проверить</button></form>
                        @endif
                        @if($payment->isFinal())<span class="nh-wallet-muted">—</span>@endif
                    </div></td></tr>
                @endforeach
                </tbody></table></div>
                {{ $topups->links() }}
            @endif
        </section>
        <section class="nh-wallet-card" aria-labelledby="wallet-history-title">
            <div class="nh-wallet-section-head"><div><div class="nh-wallet-label">04 / Движение средств</div><h2 id="wallet-history-title">История операций</h2><p class="nh-wallet-muted">Здесь отражаются только проведённые операции.</p></div><i class="bi bi-clock-history nh-wallet-section-icon" aria-hidden="true"></i></div>
            @if($operations->isEmpty())
                <div class="nh-wallet-empty"><i class="bi bi-receipt" aria-hidden="true"></i><strong>Операций пока нет</strong><span>После первого пополнения появится запись об изменении баланса.</span></div>
            @else
                <div class="nh-wallet-table-wrap"><table class="nh-wallet-table"><thead><tr><th>Дата</th><th>Операция</th><th>Изменение</th><th>Остаток</th></tr></thead><tbody>
                @foreach($operations as $entry)
                    @php($delta = $money::minor((string) $entry->new_balance) - $money::minor((string) $entry->old_balance))
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($entry->created_at)->format('d.m.Y H:i') }}</td><td>{{ $entry->reason }}</td><td class="nh-wallet-numeric {{ $delta > 0 ? 'is-credit' : ($delta < 0 ? 'is-debit' : '') }}">{{ $delta > 0 ? '+' : '' }}{{ $money::display($delta) }} ₽</td><td class="nh-wallet-numeric">{{ $money::display($money::minor((string) $entry->new_balance)) }} ₽</td></tr>
                @endforeach
                </tbody></table></div>{{ $operations->links() }}
            @endif
        </section>
        <p class="nh-wallet-help"><i class="bi bi-info-circle"></i> Если платежи не отображаются, проверьте статус в истории. Не отправляйте повторную оплату, пока предыдущая не проверена. <a href="{{ route('main.feedback') }}">Связаться с поддержкой</a>.</p>
    </div>
@endsection
