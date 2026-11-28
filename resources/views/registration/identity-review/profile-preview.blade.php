@extends('registration.identity-review.layout')
@section('title','Проверка изменения данных')
@section('content')
<h1>Запрос №{{ $preview['id'] }}</h1>
<section class="panel"><h2>{{ $preview['patient_name'] }}</h2>
@if(!$preview['can_approve'])<p class="alert">Одобрение недоступно: данные изменились либо запрос содержит поля, требующие отдельной проверки. Такие сведения здесь не раскрываются.</p>@endif
@foreach($preview['changes'] as $field=>$change)
<div class="item"><strong>{{ ['phone'=>'Телефон','address_registration'=>'Адрес регистрации','address_residence'=>'Адрес проживания'][$field] ?? 'Контактные данные' }}</strong><div class="change"><div><span class="muted">Сейчас</span><p>{{ $change['current'] ?? 'Не указано' }}</p></div><div><span class="muted">Запрошено</span><p>{{ $change['proposed'] ?? 'Не указано' }}</p></div></div></div>
@endforeach
<form method="POST" action="{{ route('registration.identity-review.profile-decide') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="target" value="{{ $target }}"><input type="hidden" name="request_id" value="{{ $preview['id'] }}"><input type="hidden" name="version" value="{{ $preview['version'] }}">
<label for="note">Комментарий пациенту</label><textarea id="note" name="note" rows="3" maxlength="2000" placeholder="При отказе укажите причину (не менее 5 символов). Не включайте номера документов."></textarea>
<label><input type="checkbox" name="checked" value="1" required>Я проверил представленные сведения и основание для изменения или отказа.</label>
<div class="actions">@if($preview['can_approve'])<button name="decision" value="approve">Подтвердить изменение</button>@endif<button name="decision" value="reject" class="danger">Отклонить запрос</button></div>
</form></section><footer><a href="{{ route('registration.identity-review.index',['clinic_id'=>$clinicId,'target'=>$target]) }}">К заявкам</a></footer>
@endsection
