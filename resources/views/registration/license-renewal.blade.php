<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Актуализация лицензии — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell">
<div class="brand">НОРХНЕЙМ / КОНТРОЛЬ РЕГИСТРАЦИИ</div>
<h1>Актуализация медицинской лицензии</h1>
<p><a href="{{ route('registration.review.registry.monitoring') }}">← Контроль действующих аккаунтов</a></p>
<p class="notice">Ручная сверка уже действующей лицензии. Номер, принадлежность, виды деятельности и площадки не изменяются. Можно подтвердить срок действия и заполнить отсутствующие реквизиты. При смене номера или области действия требуется отдельная процедура. Не является прямым запросом в государственные реестры.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>{{ $org->name }}</h2>
<dl><dt>Организация</dt><dd>№{{ $org->id }}</dd><dt>ИНН</dt><dd>{{ $org->inn }}</dd><dt>ОГРН / ОГРНИП</dt><dd>{{ $org->ogrn }}</dd><dt>Адрес</dt><dd>{{ $org->legal_address ?? 'не указан' }}</dd><dt>Лицензия</dt><dd>{{ $license->license_number }}</dd><dt>Текущий срок</dt><dd>{{ $license->getRawOriginal('valid_until') ?? 'дата окончания не указана' }}</dd></dl>
<h2>Лицензионная область</h2>
@if($private)
<p>{{ $license->verification_payload['activity_address'] ?? '—' }} · {{ $license->verification_payload['speciality'] ?? '—' }}</p>
@else
@foreach($scope['places'] as $place)<p>Клиника №{{ $place->clinic_id }} · {{ $place->activity_address }}<br>{{ $place->activity_types }}</p>@endforeach
@endif
<p><a href="https://roszdravnadzor.gov.ru/services/licenses/registry" target="_blank" rel="noopener noreferrer">Реестр медицинских лицензий</a></p>
@if($pending)
<p class="error">Сначала отзовите разрешения на телемедицину и отключите дистанционную запись. Актуализация не должна восстановить старые видеокомнаты.</p>
@else
<form method="POST" action="{{ route('registration.review.registry.license.store',$org->id) }}">
@csrf
<input type="hidden" name="version" value="{{ $version }}">
<p><label>Регистрационный номер в реестре <input type="text" name="registry_number" maxlength="100" value="{{ old('registry_number',$license->registry_number ?? $license->license_number) }}" required @readonly(filled($license->registry_number))></label></p>
<p><label>Лицензирующий орган <input type="text" name="issuer" maxlength="500" value="{{ old('issuer',$license->issuer) }}" required @readonly(filled($license->issuer))></label></p>
<p><label>Дата выдачи <input type="date" name="issued_at" value="{{ old('issued_at',$license->getRawOriginal('issued_at')) }}" required @readonly(filled($license->getRawOriginal('issued_at')))></label></p>
<p><label>Дата окончания <input type="date" name="valid_until" value="{{ old('valid_until',$license->getRawOriginal('valid_until')) }}"></label></p>
<p><label><input type="checkbox" name="no_end" value="1" @checked(old('no_end',false))> По официальным сведениям срок действия не ограничен.</label></p>
<p><label>Основание проверки лицензии <input type="text" name="reference" maxlength="200" placeholder="Дата и номер выписки / акта" required></label></p>
<p><label><input type="checkbox" name="checked" value="1" required> Лично проверил владельца, действующий статус, номер, даты и совпадение всей указанной лицензионной области с официальным источником.</label></p>
@if(!$private)
<p><a href="https://egrul.nalog.ru/" target="_blank" rel="noopener noreferrer">ФНС — ЕГРЮЛ</a></p>
<p><label>Основание отдельной проверки ФНС <input type="text" name="fns_reference" maxlength="200" placeholder="Дата и номер выписки / акта" required></label></p>
<p><label><input type="checkbox" name="fns_checked" value="1" required> Отдельно сверил действующий статус, наименование и регистрационные реквизиты юридического лица.</label></p>
@endif
<p class="meta">Не вводите СНИЛС, пароли, медицинские сведения или содержимое выписок в основания проверки. Система не восстанавливает отозванные разрешения. Изменение срока может вернуть доступ по уже действующим полномочиям.</p>
<button type="submit">Подтвердить актуальные сведения</button>
</form>
@endif
</section>
<section class="panel"><h2>Последние актуализации лицензии</h2>
@forelse($history as $row)
<p><strong>Проверка №{{ $row['id'] }}</strong> · {{ $row['at'] }} · администратор №{{ $row['actor_id'] }}</p><p>{{ $row['reference'] }}</p>
<dl><dt>Прежний срок</dt><dd>{{ $row['before']['valid_until'] ?? 'дата не указана' }}</dd><dt>Новый срок</dt><dd>{{ $row['after']['valid_until'] ?? 'дата не указана' }}</dd><dt>Регистрационный номер</dt><dd>{{ $row['after']['registry_number'] ?? '—' }}</dd></dl><hr>
@empty<p>Проверок текущей лицензии ещё нет.</p>@endforelse
</section></main></body></html>
