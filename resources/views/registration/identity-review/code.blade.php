@extends('registration.identity-review.layout')
@section('title','Код очной проверки')
@section('content')
<h1>Код очной проверки</h1>
<section class="panel">
<p>Заявка №{{ $requestId }}</p>
<div class="code" aria-label="Одноразовый код">{{ $code }}</div>
<p class="alert">Код действует 15 минут. Покажите его лично уполномоченному сотруднику выбранной клиники вместе с оригиналами документов и своим авторизованным кабинетом. Не пересылайте код в мессенджерах или по email.</p>
<p>Выдача кода не подтверждает наличие медицинской карты. Сотрудник сможет открыть заявку только при наличии всех необходимых полномочий и действующего прикрепления.</p>
<a class="btn secondary" href="{{ route('patients.identity-review.index') }}">К моим заявкам</a>
</section>
@endsection
