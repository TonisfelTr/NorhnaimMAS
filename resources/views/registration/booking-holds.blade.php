<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Ограничения записи — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell"><div class="brand">НОРХНЕЙМ / КОНТРОЛЬ РЕГИСТРАЦИИ</div>
<h1>Управление новой записью</h1><p><a href="{{ route('registration.review.registry.monitoring') }}">← Контроль действующих аккаунтов</a></p>
<p class="notice">Решение действует только для новой записи через общий сервис интервалов и частную онлайн-запись. Оно не приостанавливает государственную лицензию, не меняет роль, не отменяет существующие записи, не прекращает видеосеансы и не ограничивает медицинскую карту. Старые маршруты требуют отдельного аудита.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>{{ $type==='doctor' ? 'Профиль врача' : 'Медицинская организация' }} №{{ $id }}</h2>
<p><strong>{{ $held ? 'Новая запись ограничена' : 'Административного ограничения записи нет' }}</strong></p>
<p class="meta">Отсутствие ограничения не означает, что документы или иные полномочия действительны. Для снятия ограничения необходимы действующие локально подтверждённые документы и ручная проверка.</p>
<form method="POST" action="{{ route('registration.review.registry.booking-holds.decide',[$type,$id]) }}">@csrf
<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="decision" value="{{ $held ? 'release' : 'hold' }}">
<label>Основание решения (номер акта / дата проверки)<textarea name="reference" minlength="5" maxlength="300" required>{{ old('reference') }}</textarea></label>
<p class="meta">Не указывайте СНИЛС, сведения о пациентах или иные лишние персональные данные.</p>
<label><input type="checkbox" name="checked" value="1" required> {{ $held ? 'Лично проверил актуальные документы и подтверждаю снятие только ограничения новой записи.' : 'Подтверждаю основание административного ограничения новой записи.' }}</label>
<div class="actions"><button class="{{ $held ? '' : 'reject' }}">{{ $held ? 'Снять ограничение записи' : 'Приостановить новую запись' }}</button></div>
</form></section>
<section class="panel"><h2>История решений</h2>
@forelse($history as $event)
<p><strong>{{ $event->decision==='release' ? 'Ограничение снято' : 'Новая запись приостановлена' }}</strong> · {{ $event->decided_at }} · администратор №{{ $event->actor_user_id }}</p>
@php
try { $reference = \Illuminate\Support\Facades\Crypt::decryptString($event->encrypted_reference); }
catch (\Illuminate\Contracts\Encryption\DecryptException $e) { $reference = 'Не удалось прочитать основание.'; }
@endphp
<p>Основание: {{ $reference }}</p><hr>
@empty<p>Решений ещё нет.</p>@endforelse
{{ $history->links() }}</section></main></body></html>
