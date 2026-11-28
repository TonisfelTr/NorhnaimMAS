@extends('registration.identity-review.layout')
@section('title','Очная проверка представительства')
@section('content')
<div class="row"><h1>Очная проверка представительства</h1><a class="btn secondary" href="{{ route('registration.identity-review.index',['clinic_id'=>$selected['clinic_id'],'target'=>'administration']) }}">К проверке личности</a></div>
<p class="muted">Доступны только клиники с действующим адресным полномочием администрации. Глобального поиска по детям, родителям и заявкам нет.</p>
<nav class="scope" aria-label="Клиники проверки">@foreach($scopes as $scope)<a href="{{ route('registration.representatives.index',['clinic_id'=>$scope['clinic_id']]) }}" @if($selected === $scope) aria-current="page" @endif>{{ $scope['name'] }}</a>@endforeach</nav>
<section class="panel"><h2>Открыть заявку по коду</h2><p>Попросите родителя лично предъявить авторизованный кабинет, номер заявки и код. Проверьте оригиналы паспорта и свидетельства о рождении.</p>
<form method="POST" action="{{ route('registration.representatives.preview') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $selected['clinic_id'] }}">
<div class="grid"><div><label for="request_id">Номер заявки</label><input id="request_id" name="request_id" type="number" min="1" required></div><div><label for="code">Одноразовый код</label><input id="code" name="code" minlength="24" maxlength="24" pattern="[A-Fa-f0-9]{24}" required autocomplete="off" spellcheck="false"></div></div>
@if(\App\Services\PatientRepresentativeVerification::exceptionalReviewEnabled())
<label><input type="checkbox" name="exception_review" value="1">Повторная идентификация после замены паспорта / рассмотрение служебного ограничения</label>
<p class="muted">Только новая заявка с действующими документами, тот же аккаунт и известная ранее подтверждённая связь. Для особой проверки нужен независимый уполномоченный сотрудник.</p>
@endif
<div class="actions"><button>Открыть заявку</button></div></form>
</section>
<section class="panel"><h2>Отозвать подтверждение представительства</h2>
<p>Укажите известные вам номера медицинской карты и подтверждения, оформленного в выбранной клинике. Глобального поиска нет. Отзыв не меняет документы или медицинскую карту пациента.</p>
<form method="POST" action="{{ route('registration.representatives.revoke-preview') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $selected['clinic_id'] }}">
<div class="grid"><div><label for="revoke_patient_id">ID медицинской карты ребёнка</label><input id="revoke_patient_id" name="patient_id" type="number" min="1" required></div><div><label for="revoke_account_id">Номер подтверждения</label><input id="revoke_account_id" name="account_id" type="number" min="1" required></div></div>
<div class="actions"><button class="secondary">Проверить подтверждение</button></div></form>
</section>
@endsection
