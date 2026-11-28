<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Допуск к частной телемедицине — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / УПРАВЛЕНИЕ ДОСТУПОМ</div><h1>Допуск к частной телемедицине</h1>
<p class="meta">Разрешение платформы не заменяет медицинскую лицензию, квалификацию и юридическую проверку условий оказания помощи. Новые сеансы требуют действующего разрешения. При выдаче или отзыве разрешения дистанционная запись отключается до отдельного действия врача. Очная запись не изменяется.</p>
@if(!config('private_telemedicine.booking_enabled'))<p class="notice">Глобальная дистанционная запись выключена. Решения можно подготовить, но запись пациентов не откроется.</p>@endif
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@forelse($items as $item)
<section class="panel"><h2>{{ $item['doctorName'] }}</h2>
<p class="meta">Врач №{{ $item['doctorId'] }} · Заявка №{{ $item['applicationId'] }} · {{ $item['profession'] }}</p>
<dl><dt>Аккредитация до</dt><dd>{{ $item['accreditationUntil'] ?? 'Не подтверждена' }}</dd>
<dt>Организация</dt><dd>{{ $item['organizationName'] ?? 'Контекст недоступен' }}</dd>
<dt>Лицензия</dt><dd>{{ $item['licenseNumber'] ?? 'Не подтверждена' }} @if($item['licenseUntil']) · до {{ $item['licenseUntil'] }} @endif</dd>
<dt>Доступ</dt><dd>{{ $item['eligible'] && $item['granted'] ? 'Разрешён' : 'Не разрешён' }}</dd>
<dt>Публикация дистанционной записи</dt><dd>{{ $item['published'] ? 'Флаг включён' : 'Выключена' }}</dd>
@if($item['lastDecision'])<dt>Последнее решение</dt><dd>{{ $item['lastDecision']==='grant'?'Выдача':'Отзыв' }} · {{ $item['lastAt'] }} · администратор №{{ $item['lastActor'] }}<br>{{ $item['lastEvidence'] ?? $item['lastReason'] }}</dd>@endif</dl>
@if(!$item['eligible'])<p class="notice">Нет действующего подтверждённого контекста. Выдача разрешения недоступна.</p>@endif
@if($item['legacyFlag'] && !$item['granted'])<p class="notice">Обнаружен старый флаг без действующего решения администрации. Сам по себе он не даёт доступа.</p>@endif
@if($item['eligible'] && !$item['granted'] && $item['doctorUserId']!==auth()->id())
<form method="POST" action="{{ route('registration.review.private-telemedicine.decide',$item['doctorId']) }}">@csrf
<input type="hidden" name="decision" value="grant"><input type="hidden" name="version" value="{{ $item['version'] }}">
<label>Ссылка на внутренний акт проверки / номер решения (без персональных и медицинских данных)<input name="evidence_reference" maxlength="160" required></label>
<label><input type="checkbox" name="checked" value="1" required> Вручную проверены полномочия, допустимые виды деятельности и условия дистанционного оказания помощи.</label>
<button>Предоставить разрешение</button></form>@endif
@if(($item['granted'] || $item['legacyFlag'] || $item['published'] || $item['lastDecision']==='grant') && $item['doctorUserId']!==auth()->id())
<form method="POST" action="{{ route('registration.review.private-telemedicine.decide',$item['doctorId']) }}">@csrf
<input type="hidden" name="decision" value="revoke"><input type="hidden" name="version" value="{{ $item['version'] }}">
<label>Причина отзыва<select name="reason_code" required><option value="credentials">Изменение или неподтверждённость полномочий</option><option value="security">Безопасность</option><option value="request">По обращению</option><option value="other">Иное административное основание</option></select></label>
<button class="reject">Отозвать разрешение</button></form>@endif
</section>
@empty<section class="panel">Нет активированных частных врачей на этой странице.</section>@endforelse
{{ $doctors->links() }}
<footer><a href="{{ route('registration.review.index') }}">К заявкам на регистрацию</a></footer>
</main></body></html>
