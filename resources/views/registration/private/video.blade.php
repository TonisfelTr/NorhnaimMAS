<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Видеосвязь — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЧАСТНАЯ ПРАКТИКА</div><h1>Дистанционная консультация</h1>
<p><a href="{{ route($role==='doctor'?'registration.private.index':'patients.private-booking.index') }}">← Вернуться к записям</a></p>
<section class="panel"><h2>Подключение к видеосеансу</h2>
<p>Приём: {{ \Illuminate\Support\Carbon::createFromTimestamp($start,$timezone)->format('d.m.Y H:i') }} ({{ $timezone }})</p>
<p>Окно подключения: {{ \Illuminate\Support\Carbon::createFromTimestamp($opens,$timezone)->format('d.m.Y H:i') }} — {{ \Illuminate\Support\Carbon::createFromTimestamp($closes,$timezone)->format('d.m.Y H:i') }}.</p>
<p class="notice">Технический пилот видеосвязи. @if(config('private_telemedicine.protocol_enabled')) Доступен отдельный пилотный протокол. @else Дистанционный протокол ещё не подключён. @endif Не используйте для реального лечения. Не передавайте приглашение третьим лицам.</p>
@if($canPrepare)
<form method="POST" action="{{ route('registration.private.video.prepare',$recordId) }}">@csrf<button>Подготовить видеосеанс</button></form>
@elseif($canJoin)
<form method="POST" action="{{ route($role==='doctor'?'registration.private.video.join':'patients.private-booking.video.join',$recordId) }}">@csrf<button>Подключиться к видеосвязи</button></form>
@elseif(!$ready && $role==='patient')<p>Врач ещё не подготовил видеосеанс. Обновите страницу в назначенное время.</p>
@else<p>Подключение пока недоступно или окно завершилось.</p>@endif
@if($role==='doctor' && $ready && config('private_telemedicine.protocol_enabled'))<p><a href="{{ route('registration.private.protocol.show',$recordId) }}">Открыть пилотный протокол →</a></p>@endif
</section><p class="meta">Подключение не подтверждает факт оказания медицинской помощи. Запись разговора в этом модуле не ведётся.</p>
</main></body></html>
