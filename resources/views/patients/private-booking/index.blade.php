<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Частные врачи — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЛИЧНЫЙ КАБИНЕТ ПАЦИЕНТА</div><h1>Запись к частному врачу</h1>
<p><a href="{{ route('patients.calendar') }}">← Календарь и запись в клиники</a></p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>Мои записи</h2>
@forelse($appointments as $record)
    @php($date = \App\Support\ClinicAppointmentTime::displayDate($record))
    <div style="border-bottom:1px solid #ddd;padding:12px 0">
        <strong>{{ $record->doctor ? trim($record->doctor->surname.' '.$record->doctor->name.' '.$record->doctor->patronym) : 'Врач' }}</strong>
        <p>{{ $date?->format('d.m.Y H:i') ?? 'Уточните время' }} · {{ $record->appointment_timezone }} · {{ $record->appointment_format==='telemedicine' ? ((config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) ? 'дистанционная запись (технический пилот)' : 'дистанционная запись (пилот, без подключения)') : 'очный приём' }}</p>
        @if((config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) && $record->appointment_format==='telemedicine')<p><a href="{{ route('patients.private-booking.video.show',$record->id) }}">Видеосвязь / статус →</a></p>@endif
        @if(!$record->appointment && (\App\Support\ClinicAppointmentTime::startInstant($record)?->getTimestamp() ?? 0)>time())
            <form method="POST" action="{{ route('patients.private-booking.cancel',$record->id) }}">@csrf @method('DELETE')<button>Отменить запись</button></form>
        @endif
    </div>
@empty<p>Нет предстоящих записей к частным врачам.</p>@endforelse
{{ $appointments->links() }}</section>
<section class="panel"><h2>Выбрать врача</h2><p class="meta">Только подтверждённые частные врачи, открывшие самостоятельную запись. Доступны очные приёмы; дистанционная запись возможна только при разрешении и наличии собственного состоявшегося очного приёма.</p>
<form method="GET" action="{{ route('patients.private-booking.index') }}"><label for="q">Поиск по ФИО или специальности</label><input id="q" name="q" maxlength="100" value="{{ $q }}"><button>Найти</button></form>
@forelse($visible as $entry)
    @php($doctor = $entry['doctor'])
    <div style="border-bottom:1px solid #ddd;padding:12px 0">
        <strong>{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</strong>
        <p>{{ $doctor->profession }} · {{ $doctor->address_job }}</p>
        <a href="{{ route('patients.private-booking.show',$doctor->id) }}">Выбрать дату и время →</a>
    </div>
@empty<p>На этой странице нет врачей, открывших запись.</p>@endforelse
{{ $providers->links() }}</section>
</main></body></html>
