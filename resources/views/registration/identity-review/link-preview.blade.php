@extends('registration.identity-review.layout')
@section('title','Очная проверка заявки')
@section('content')
<h1>Очная проверка заявки №{{ $preview['id'] }}</h1>
<section class="panel"><h2>{{ $preview['patient_name'] }}</h2><p>Дата рождения: {{ $preview['birth_at'] }}</p>
@if($preview['snils_suffix'])<p>СНИЛС: •••••••{{ $preview['snils_suffix'] }}</p>@endif
@if($preview['document_suffix'])<p>Документ: {{ \App\Models\PatientIdentityDocument::typeOptions()[$preview['document_type']] ?? 'Удостоверяющий документ' }} · ••••{{ $preview['document_suffix'] }}</p>@endif
<p class="alert">Сверьте личность заявителя по оригиналам документов и убедитесь, что он владеет авторизованным аккаунтом. Сотрудник вводит реквизит из оригинала, а не из заявки. Полные номера документов в интерфейсе не отображаются.</p>
<form method="POST" action="{{ route('registration.identity-review.link-decide') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="target" value="{{ $target }}"><input type="hidden" name="request_id" value="{{ $preview['id'] }}"><input type="hidden" name="code" value="{{ $code }}"><input type="hidden" name="version" value="{{ $preview['version'] }}">
<label for="kind">Проверяемый реквизит</label><select id="kind" name="identifier[kind]"><option value="">Выберите для одобрения</option>@if($preview['snils_suffix'])<option value="snils">СНИЛС</option>@endif @if($preview['document_suffix'])<option value="document">Удостоверяющий документ</option>@endif</select>
<label for="number">Номер из оригинала</label><input id="number" name="identifier[number]" maxlength="100" autocomplete="off" spellcheck="false">
@if($preview['document_suffix'])<div class="grid"><div><label for="type">Тип документа</label><select id="type" name="identifier[type]"><option value="">Выберите тип</option>@foreach(\App\Models\PatientIdentityDocument::typeOptions() as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div><div><label for="series">Серия из оригинала (если есть)</label><input id="series" name="identifier[series]" maxlength="50" autocomplete="off"></div></div>@endif
<label for="reason">Причина отклонения (только для отказа)</label><select id="reason" name="reason"><option value="">Выберите причину</option><option value="identity_mismatch">Личность не подтверждена</option><option value="document_invalid">Документ не подтверждён</option><option value="declined">Заявитель отказался</option></select>
<label><input type="checkbox" name="checked" value="1" required>Я лично проверил заявителя и его документы, убедился во владении аккаунтом либо установил основание для отказа.</label>
<div class="actions"><button name="decision" value="approve">Подтвердить привязку</button><button name="decision" value="reject" class="danger">Отклонить заявку</button></div>
</form></section><footer><a href="{{ route('registration.identity-review.index',['clinic_id'=>$clinicId,'target'=>$target]) }}">К заявкам</a></footer>
@endsection
