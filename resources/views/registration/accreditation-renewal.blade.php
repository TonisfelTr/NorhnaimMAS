<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Актуализация аккредитации — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell">
<div class="brand">НОРХНЕЙМ / КОНТРОЛЬ РЕГИСТРАЦИИ</div>
<h1>Актуализация аккредитации врача</h1>
<p><a href="{{ route('registration.review.registry.monitoring') }}">← Контроль действующих аккаунтов</a></p>
<p class="notice">Ручная проверка конкретной аккредитации в официальном источнике. Не меняет личность, специальность, членство, роли или лицензию. Не является прямым запросом в ФРМР. Прежняя заявка и документы сохраняются.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>{{ $doctor->surname }} {{ $doctor->name }} {{ $doctor->patronym }}</h2>
<dl><dt>Профиль</dt><dd>№{{ $doctor->id }}</dd><dt>Дата рождения</dt><dd>{{ $doctor->getRawOriginal('birth_at') }}</dd><dt>Специальность</dt><dd>{{ $doctor->accreditation_speciality }}</dd><dt>Текущий номер</dt><dd>{{ $doctor->accreditation_number }}</dd><dt>Срок</dt><dd>{{ $doctor->getRawOriginal('accreditation_valid_until') }}</dd><dt>Первоначальная заявка</dt><dd><a href="{{ route('registration.review.registry.show',['application',$application->id]) }}">№{{ $application->id }}</a></dd></dl>
<p><a href="https://fmza.ru/faq/voprosy-o-svidetelstve/" target="_blank" rel="noopener noreferrer">Федеральный аккредитационный центр</a></p>
@if($pending)
<p class="error">Сначала необходимо отозвать действующие разрешения на телемедицину, чтобы обновление аккредитации не восстановило старые видеоприглашения. Разрешения выдаются повторно отдельным решением.</p>
@else
<form method="POST" action="{{ route('registration.review.registry.accreditation.store',$doctor->id) }}">
@csrf
<input type="hidden" name="version" value="{{ $version }}">
<p><label>Номер подтверждённого документа <input type="text" name="number" maxlength="255" value="{{ old('number',$doctor->accreditation_number) }}" required></label></p>
<p><label>Действует с <input type="date" name="valid_from" value="{{ old('valid_from',$doctor->getRawOriginal('accreditation_valid_from')) }}" required></label></p>
<p><label>Действует до <input type="date" name="valid_until" value="{{ old('valid_until',$doctor->getRawOriginal('accreditation_valid_until')) }}" required></label></p>
<p><label>Основание проверки <input type="text" name="reference" maxlength="200" placeholder="Дата и номер выписки / акта" required></label></p>
<p class="meta">Не указывайте в основании СНИЛС, пароли, медицинские сведения или содержимое выписки.</p>
<p><label><input type="checkbox" name="checked" value="1" required> Лично сверил личность, специальность, номер, даты и действующий статус аккредитации в официальном источнике.</label></p>
<button type="submit">Подтвердить актуальные сведения</button>
</form>
@endif
</section>
<section class="panel"><h2>Последние проверки текущего профиля</h2>
@forelse($history as $row)<p><strong>Проверка №{{ $row['id'] }}</strong> · {{ $row['at'] }} · администратор №{{ $row['actor_id'] }}</p><p>{{ $row['reference'] }}</p><hr>@empty<p>Проверок текущего профиля ещё нет.</p>@endforelse
</section></main></body></html>
