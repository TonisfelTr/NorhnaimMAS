<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Контроль действующих аккаунтов — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell">
<div class="brand">НОРХНЕЙМ / КОНТРОЛЬ РЕГИСТРАЦИИ</div>
<h1>Контроль действующих аккаунтов</h1>
<p><a href="{{ route('registration.review.registry.index') }}">← Проверки реестров</a></p>
<p class="notice">Отчёт по локальным сведениям, а не результат онлайн-запроса в государственные реестры. Показаны профили с ролью врача и статусом approved либо legacy, а также активные организации. Собственные записи администратора исключены. Отчёт не изменяет роли, членство, лицензии или доступ к медицинским данным. Отсутствие замечаний не подтверждает право на медицинскую деятельность.</p>
<p class="notice">Строгий контроль новых записей: <strong>{{ config('registration_registry.booking_eligibility_required') ? 'включён' : 'выключен' }}</strong>. Он применяется к общему сервису расчёта интервалов и новой частной онлайн-записи. Для него необходимы текущая подтверждённая аккредитация и действующая лицензия конкретной площадки. Это не изменение ролей или статусов, не блокировка всей медицинской карты и не автоматическая отмена существующих приёмов. Старые маршруты записи, обходящие эти сервисы, требуют отдельной проверки.</p>
<p class="notice">Административные ограничения новой записи действуют независимо от строгой проверки документов и переключателя интерфейса. Они не ограничивают уже запланированную медицинскую работу.</p>
@if($notice)
<section class="panel"><h2>Последнее системное уведомление</h2>
<p>{{ $notice->data['date'] ?? '—' }} · врачей требуют внимания: {{ $notice->data['summary']['doctors_attention'] ?? '—' }} · организаций: {{ $notice->data['summary']['organizations_attention'] ?? '—' }}</p>
<p class="meta">Сводка на момент запуска задания, а не текущее состояние. Ниже — актуальная выборка.</p></section>
@endif
<section class="panel"><h2>Врачи — {{ $doctors->total() }}</h2>
@forelse($doctors as $row)
<p><strong>Профиль №{{ $row['id'] }} · {{ $row['kind'] }}</strong> · срок аккредитации: {{ $row['until'] ?? 'не указан' }}</p>
@if(config('registration_registry.booking_hold_management_enabled'))<p><a href="{{ route('registration.review.registry.booking-holds.show',['doctor',$row['id']]) }}">Управление новой записью врача</a></p>@endif
@if(config('registration_registry.clinical_hold_management_enabled'))<p><a href="{{ route('registration.review.registry.clinical-holds.show',['doctor',$row['id']]) }}">Управление медицинскими действиями врача</a></p>@endif
@if($row['application_id'])<p><a href="{{ route('registration.review.registry.show',['application',$row['application_id']]) }}">История проверки заявки №{{ $row['application_id'] }}</a></p>
@if(config('registration_registry.accreditation_renewal_enabled'))<p><a href="{{ route('registration.review.registry.accreditation.show',$row['id']) }}">Актуализировать аккредитацию</a></p>@endif
@endif
@if($row['issues'])<ul>@foreach($row['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>@else<p class="meta">Замечаний по проверенным локальным полям нет.</p>@endif<hr>
@empty<p>Нет профилей в выборке.</p>@endforelse
{{ $doctors->appends(request()->except('doctors_page'))->links() }}</section>
<section class="panel"><h2>Медицинские организации — {{ $organizations->total() }}</h2>
@forelse($organizations as $row)
<p><strong>{{ $row['kind'] }} №{{ $row['id'] }}</strong></p>
@if(config('registration_registry.booking_hold_management_enabled'))<p><a href="{{ route('registration.review.registry.booking-holds.show',['organization',$row['id']]) }}">Управление новой записью организации</a></p>@endif
@if(config('registration_registry.clinical_hold_management_enabled'))<p><a href="{{ route('registration.review.registry.clinical-holds.show',['organization',$row['id']]) }}">Управление медицинскими действиями организации</a></p>@endif
@if($row['application_id'])<p><a href="{{ route('registration.review.registry.show',['application',$row['application_id']]) }}">История заявки частного врача №{{ $row['application_id'] }}</a></p>@else<p><a href="{{ route('registration.review.registry.show',['organization',$row['id']]) }}">История проверок организации</a></p>@endif
@if(config('registration_registry.license_renewal_enabled') && count($row['licenses']) === 1 && $row['licenses'][0]['status'] === 'active')<p><a href="{{ route('registration.review.registry.license.show',$row['id']) }}">Актуализировать медицинскую лицензию</a></p>@endif
@foreach($row['licenses'] as $license)<p class="meta">Лицензия ID {{ $license['id'] }} · статус в системе: {{ $license['status'] }} · срок: {{ $license['until'] ?? 'дата окончания не указана' }}</p>@endforeach
@if($row['issues'])<ul>@foreach($row['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>@else<p class="meta">Замечаний по проверенным локальным полям нет.</p>@endif<hr>
@empty<p>Нет активных организаций.</p>@endforelse
{{ $organizations->appends(request()->except('organizations_page'))->links() }}</section>
</main></body></html>
