<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Ограничения медицинских действий — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell"><div class="brand">НОРХНЕЙМ / КОНТРОЛЬ РЕГИСТРАЦИИ</div>
<h1>Управление медицинскими действиями</h1><p><a href="{{ route('registration.review.registry.monitoring') }}">← Контроль действующих аккаунтов</a></p>
<p class="notice">Решение ограничивает медицинские действия в новом зарегистрированном кабинете, новые подключения частной видеосвязи и новую запись через проверенные сервисы. Оно не меняет государственную лицензию, роли, историю, существующие записи или отдельные ограничения записи. Фактическое отключение уже подключённых участников и старые клинические маршруты требуют отдельной проверки.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>{{ $type==='doctor' ? 'Профиль врача' : 'Медицинская организация' }} №{{ $id }}</h2>
<p><strong>{{ $held ? 'Медицинские действия ограничены' : 'Административного ограничения медицинских действий нет' }}</strong></p>
<p class="meta">Отсутствие ограничения не означает, что документы или иные полномочия действительны. Для снятия ограничения необходимы действующие локально подтверждённые документы и ручная проверка.</p>
<form method="POST" action="{{ route('registration.review.registry.clinical-holds.decide',[$type,$id]) }}">@csrf
<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="decision" value="{{ $held ? 'release' : 'hold' }}">
<label>Основание решения (номер акта / дата проверки)<textarea name="reference" minlength="5" maxlength="300" required>{{ old('reference') }}</textarea></label>
<p class="meta">Не указывайте СНИЛС, сведения о пациентах или иные лишние персональные данные.</p>
<label><input type="checkbox" name="checked" value="1" required> {{ $held ? 'Лично проверил актуальные документы и подтверждаю снятие только ограничения медицинских действий.' : 'Подтверждаю основание административного ограничения медицинских действий.' }}</label>
<div class="actions"><button class="{{ $held ? '' : 'reject' }}">{{ $held ? 'Снять медицинское ограничение' : 'Приостановить медицинские действия' }}</button></div>
</form></section>
<section class="panel"><h2>История решений</h2>
@forelse($history as $event)
<p><strong>{{ $event->decision==='release' ? 'Ограничение снято' : 'Медицинские действия приостановлены' }}</strong> · {{ $event->decided_at }} · администратор №{{ $event->actor_user_id }}</p>
@php
try { $reference = \Illuminate\Support\Facades\Crypt::decryptString($event->encrypted_reference); }
catch (\Illuminate\Contracts\Encryption\DecryptException $e) { $reference = 'Не удалось прочитать основание.'; }
@endphp
<p>Основание: {{ $reference }}</p><hr>
@empty<p>Решений ещё нет.</p>@endforelse
{{ $history->links() }}</section></main></body></html>
