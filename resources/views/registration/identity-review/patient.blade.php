@extends('registration.identity-review.layout')
@section('title','Мои заявки на идентификацию')
@section('content')
<div class="row"><h1>Мои заявки на идентификацию</h1><a class="btn secondary" href="{{ route('patients.profile.index', ['tab'=>'identity']) }}">Мой профиль</a></div>
<p class="muted">Отслеживайте свои заявки, получайте код для очной проверки или отзывайте запросы. Здесь не отображаются результаты поиска медицинских карт.</p>
@if(config('patient_representatives.verification_enabled') === true)
<section class="panel"><h2>Законное представительство</h2><p>Подать заявку на очную проверку связи с ребёнком, не меняя собственную медицинскую карту.</p><a class="btn secondary" href="{{ route('patients.representatives.index') }}">Мои заявки представительства</a></section>
@endif
<section class="panel">
<h2>Привязка медицинской карты</h2>
<p>Для новой заявки или подтверждения по email перейдите в раздел идентификации в профиле. Очная проверка доступна только при соблюдении условий безопасности; выдача кода не означает, что карта найдена.</p>
<form method="GET" action="{{ route('patients.identity-review.index') }}">
<label for="clinic-search">Найти клинику для очной проверки</label><input id="clinic-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Название или адрес">
<div class="actions"><button class="secondary">Найти</button></div>
</form>
@forelse($links as $link)
<div class="item"><div class="row"><strong>Заявка №{{ $link->id }}</strong><span class="status">{{ $link->review_note === 'Отозвана пациентом.' ? 'Отозвана пациентом' : (['pending_email'=>'Ожидает код из письма','pending_review'=>'Ожидает очной проверки','approved'=>'Подтверждена','rejected'=>'Отклонена'][$link->status] ?? 'Недоступна') }}</span></div>
@if($link->status === 'pending_review')
@if($clinics->isNotEmpty())
<form method="POST" action="{{ route('patients.identity-review.start') }}">@csrf
<input type="hidden" name="request_id" value="{{ $link->id }}">
<label for="clinic-{{ $link->id }}">Клиника</label><select required name="clinic_id" id="clinic-{{ $link->id }}"><option value="">Выберите клинику</option>@foreach($clinics as $clinic)<option value="{{ $clinic->id }}">{{ $clinic->name }} — {{ $clinic->address }}</option>@endforeach</select>
<label for="target-{{ $link->id }}">Кому предъявите код</label><select required name="target" id="target-{{ $link->id }}"><option value="administration">Уполномоченному сотруднику клиники</option><option value="doctor">Лечащему врачу</option></select>
<div class="actions"><button>Получить код очной проверки</button></div>
</form>
@else<p class="muted">Клиники не найдены. Уточните поиск.</p>@endif
@endif
@if($link->isPending())
<form method="POST" action="{{ route('patients.identity-review.withdraw-link') }}">@csrf<input type="hidden" name="request_id" value="{{ $link->id }}"><label><input type="checkbox" name="checked" value="1" required>Подтверждаю отзыв заявки и всех её кодов</label><div class="actions"><button class="danger">Отозвать заявку</button></div></form>
@endif
</div>
@empty<p class="muted">Заявок пока нет.</p>@endforelse
</section>
<section class="panel"><h2>Изменение данных медицинской карты</h2><p class="muted">Показаны последние 30 заявок. Отзыв не меняет медицинскую карту. Для новой заявки перейдите в профиль.</p>
@forelse($changes as $change)
<div class="item"><div class="row"><strong>Заявка №{{ $change->id }}</strong><span class="status">{{ $change->review_note === 'Отозвана пациентом.' ? 'Отозвана пациентом' : (['pending'=>'На рассмотрении','approved'=>'Подтверждена','rejected'=>'Отклонена'][$change->status] ?? 'Недоступна') }}</span></div>
@if($change->isPending())
<form method="POST" action="{{ route('patients.identity-review.withdraw-profile') }}">@csrf<input type="hidden" name="request_id" value="{{ $change->id }}"><label><input type="checkbox" name="checked" value="1" required>Подтверждаю отзыв запроса</label><div class="actions"><button class="danger">Отозвать запрос</button></div></form>
@endif</div>
@empty<p class="muted">Запросов пока нет.</p>@endforelse
</section>
<footer><a href="{{ route('patients.profile.index', ['tab'=>'identity']) }}">Вернуться в профиль</a></footer>
@endsection
