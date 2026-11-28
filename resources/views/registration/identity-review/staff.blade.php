@extends('registration.identity-review.layout')
@section('title','Локальная проверка личности')
@section('content')
<h1>Локальная проверка личности</h1>
<p class="muted">Выберите клинику и адресата. Показаны только области, в которых у вашего аккаунта есть действующее право проверки.</p>
<nav class="scope" aria-label="Области проверки">
@foreach($scopes as $scope)
<a href="{{ route('registration.identity-review.index', ['clinic_id'=>$scope['clinic_id'],'target'=>$scope['target']]) }}" @if($selected === $scope) aria-current="page" @endif>{{ $scope['name'] }} · {{ $scope['target'] === 'doctor' ? 'Лечащий врач' : 'Администрация' }}</a>
@endforeach
</nav>
@if(config('patient_representatives.verification_enabled') === true && $selected['target'] === 'administration')
<section class="panel"><h2>Проверка законного представителя</h2><p>Очное подтверждение матери или отца по одноразовому коду.</p><a class="btn secondary" href="{{ route('registration.representatives.index',['clinic_id'=>$selected['clinic_id']]) }}">К проверке представительства</a></section>
@endif
<section class="panel"><h2>Очная привязка медицинской карты</h2><p>Попросите пациента открыть свой кабинет, предъявить номер заявки и одноразовый код. Глобального поиска пациентов в этом разделе нет.</p>
<form method="POST" action="{{ route('registration.identity-review.link-preview') }}">@csrf
<input type="hidden" name="clinic_id" value="{{ $selected['clinic_id'] }}"><input type="hidden" name="target" value="{{ $selected['target'] }}">
<div class="grid"><div><label for="link-id">Номер заявки</label><input id="link-id" name="request_id" type="number" min="1" required></div><div><label for="link-code">Код пациента</label><input id="link-code" name="code" type="text" minlength="24" maxlength="24" pattern="[A-Fa-f0-9]{24}" required autocomplete="off" spellcheck="false"></div></div>
<div class="actions"><button>Открыть заявку</button></div></form>
</section>
<section class="panel"><h2>Запросы на изменение данных</h2><p class="muted">До 30 последних ожидающих запросов в выбранной области. Подтверждение доступно только для допустимых изменений контактных данных. Другую свою заявку можно открыть по номеру.</p>
@forelse($rows as $row)
<div class="item row"><div><strong>{{ $row['patient_name'] }}</strong><div class="muted">Заявка №{{ $row['id'] }} · {{ $row['can_approve'] ? 'Доступна проверка' : 'Требуется дополнительная проверка' }}</div></div>
<form method="POST" action="{{ route('registration.identity-review.profile-preview') }}">@csrf<input type="hidden" name="clinic_id" value="{{ $selected['clinic_id'] }}"><input type="hidden" name="target" value="{{ $selected['target'] }}"><input type="hidden" name="request_id" value="{{ $row['id'] }}"><button class="secondary">Рассмотреть</button></form></div>
@empty<p class="muted">Нет доступных заявок.</p>@endforelse
<form method="POST" action="{{ route('registration.identity-review.profile-preview') }}">@csrf<input type="hidden" name="clinic_id" value="{{ $selected['clinic_id'] }}"><input type="hidden" name="target" value="{{ $selected['target'] }}"><label for="profile-id">Открыть свою заявку по номеру</label><input id="profile-id" name="request_id" type="number" min="1" required><div class="actions"><button class="secondary">Открыть</button></div></form>
</section><footer><a href="{{ route('main.index') }}">На главную</a></footer>
@endsection
