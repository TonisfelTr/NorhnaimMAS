<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Места работы — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / КАБИНЕТ ВРАЧА</div><h1>Дополнительные места работы</h1>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>Подать заявку</h2><p class="meta">Заявка относится к конкретной лицензированной амбулаторной площадке. Профиль врача не дублируется. Прежние места работы сохраняются. Пациенты, расписание и разрешение на телемедицину автоматически не переносятся.</p>
<form method="GET" action="{{ route('registration.memberships.index') }}"><label>Поиск клиники<input name="q" maxlength="100" value="{{ $q }}"></label><button>Найти</button></form>
@if($clinics->isNotEmpty())<form method="POST" action="{{ route('registration.memberships.submit') }}">@csrf
<label>Клиника<select name="clinic_id" required><option value="">Выберите площадку</option>@foreach($clinics as $clinic)<option value="{{ $clinic->id }}">{{ $clinic->name }} — {{ $clinic->address }}</option>@endforeach</select></label>
<label><input type="checkbox" name="checked" value="1" required> Согласен направить заявку и сведения о моей профессиональной квалификации администрации выбранной клиники.</label><button>Подать заявку</button></form>
@else<p>Подходящие площадки не найдены.</p>@endif</section>
<section class="panel"><h2>Мои заявки</h2>
@forelse($applications as $row)<p><strong>{{ $row->name }}</strong> · №{{ $row->id }} · {{ ['pending'=>'На рассмотрении','approved'=>'Одобрена','rejected'=>'Отклонена','withdrawn'=>'Отозвана'][$row->status] ?? 'Недоступна' }}</p>
@if($row->status === 'approved' && $row->membership_status === 'ended')<p class="meta">Сотрудничество завершено. История сохранена.</p>@endif
@if($row->end_version)<form method="POST" action="{{ route('registration.memberships.end',$row->id) }}">@csrf<input type="hidden" name="version" value="{{ $row->end_version }}"><label><input type="checkbox" name="checked" value="1" required> Завершить неиспользованное дополнительное место работы. При наличии пациентов, записей или настроек потребуется отдельная процедура.</label><button class="reject">Завершить сотрудничество</button></form>@endif
@if($row->status === 'pending')<form method="POST" action="{{ route('registration.memberships.withdraw',$row->id) }}">@csrf<button>Отозвать заявку</button></form>@endif
@empty<p>Заявок пока нет.</p>@endforelse
{{ $applications->links() }}</section>
<footer>@if($private)<a href="{{ route('registration.private.index') }}">Частная практика</a> · @endif<a href="{{ route('registration.doctor.index') }}">Кабинет врача клиники</a> · <a href="{{ route('registration.status') }}">Статус регистрации</a></footer></main></body></html>
