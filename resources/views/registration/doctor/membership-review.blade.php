<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Заявки врачей — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / УПРАВЛЕНИЕ ДОСТУПОМ</div><h1>Дополнительные места работы врачей</h1>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@forelse($applications as $row)<section class="panel"><p class="meta">Заявка №{{ $row->id }} · {{ $row->clinic_name }}</p><h2>{{ trim($row->surname.' '.$row->name.' '.$row->patronym) }}</h2><p>{{ $row->profession }} · аккредитация до {{ $row->accreditation_valid_until }}</p>
<form method="POST" action="{{ route('registration.memberships.decide',$row->id) }}">@csrf<input type="hidden" name="version" value="{{ $row->version }}">
<label><input type="checkbox" name="checked" value="1" required> Я проверил личность врача, согласие на сотрудничество, специальность и разрешённые виды деятельности на этой лицензионной площадке.</label>
<div class="actions"><button name="decision" value="approve">Подтвердить сотрудничество</button><button class="reject" name="decision" value="reject">Отклонить</button></div></form></section>
@empty<section class="panel">Нет заявок в ваших клиниках.</section>@endforelse
{{ $applications->links() }}
@if($activeMemberships !== null)<section class="panel"><h2>Действующие дополнительные членства</h2><p class="meta">Завершение доступно только для неиспользованного дополнительного места работы. Пациенты, приёмы и расписание не удаляются.</p>
@forelse($activeMemberships as $r)<p>{{ $r->clinic_name }} · {{ trim($r->surname.' '.$r->name.' '.$r->patronym) }} · №{{ $r->id }}</p><form method="POST" action="{{ route('registration.memberships.staff-end',$r->id) }}">@csrf<input type="hidden" name="version" value="{{ $r->end_version }}"><label><input type="checkbox" name="checked" value="1" required> Подтверждаю прекращение сотрудничества.</label><button class="reject">Завершить</button></form>
@empty<p>Нет действующих дополнительных членств.</p>@endforelse {{ $activeMemberships->links() }}</section>@endif
<footer><a href="{{ route('registration.review.index') }}">Заявки на регистрацию</a></footer></main></body></html>
