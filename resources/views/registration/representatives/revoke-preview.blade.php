@extends('registration.identity-review.layout')
@section('title','Отзыв подтверждения представительства')
@section('content')
<div class="row"><h1>Отзыв подтверждения представительства</h1><a class="btn secondary" href="{{ route('registration.representatives.index',['clinic_id'=>$preview['clinic_id']]) }}">Назад</a></div>
<section class="panel">
<h2>Подтверждение №{{ $preview['account_id'] }}</h2>
<p>Клиника №{{ $preview['clinic_id'] }} · ID карты №{{ $preview['patient_id'] }} · Заявка №{{ $preview['request_id'] }}</p>
<p class="muted">Проверено {{ $preview['verified_at'] }} · До {{ $preview['valid_until'] }}</p>
<p class="alert">Отзыв необратим для этой записи. Ранее выданные коды для этой связи аннулируются. Новая заявка сама по себе не снимает ограничение. Отзыв не является решением о лишении родительских прав.</p>
<form method="POST" action="{{ route('registration.representatives.revoke') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $preview['clinic_id'] }}">
<input type="hidden" name="patient_id" value="{{ $preview['patient_id'] }}">
<input type="hidden" name="account_id" value="{{ $preview['account_id'] }}">
<input type="hidden" name="version" value="{{ $preview['version'] }}">
<label for="reason">Основание отзыва</label>
<select id="reason" name="reason" required><option value="">Выберите основание</option>@foreach($reasons as $value=>$label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
<label><input type="checkbox" name="checked" value="1" required>Подтверждаю, что проверил указанную карту, подтверждение и основание отзыва.</label>
<div class="actions"><button class="danger">Отозвать подтверждение</button><a class="btn secondary" href="{{ route('registration.representatives.index',['clinic_id'=>$preview['clinic_id']]) }}">Отмена</a></div>
</form></section>
@endsection
