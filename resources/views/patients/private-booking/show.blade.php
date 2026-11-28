<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Запись на приём — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЧАСТНАЯ ПРАКТИКА</div><h1>{{ $format==='telemedicine' ? 'Дистанционная запись (пилот)' : 'Запись на очный приём' }}</h1>
<p><a href="{{ route('patients.private-booking.index') }}">← К списку врачей и моим записям</a></p>
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<section class="panel"><h2>{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</h2>
<p>{{ $doctor->profession }} · {{ $doctor->address_job }}</p>
<p>Лицензия № {{ $license->license_number }}. Время указано в часовом поясе врача: {{ $timezone }}. Продолжительность: {{ $duration }} мин.</p>
<form method="GET" action="{{ route('patients.private-booking.show',$doctor->id) }}">@if($telemedicineAvailable)<label for="appointment_format">Формат приёма</label><select id="appointment_format" name="appointment_format"><option value="in_person" @selected($format==='in_person')>Очный приём</option><option value="telemedicine" @selected($format==='telemedicine')>Дистанционная запись (пилот)</option></select>@endif
<label for="date">Дата</label><input type="date" id="date" name="date" min="{{ $today }}" max="{{ $until }}" value="{{ $date }}" required><button>Показать время</button></form></section>
<section class="panel"><h2>Свободное время на {{ \Carbon\Carbon::parse($date)->format('d.m.Y') }}</h2>
@if($slots === [])<p>Нет доступных интервалов. Выберите другую дату; также проверьте лимит онлайн-записей.</p>
@else<form method="POST" action="{{ route('patients.private-booking.store',$doctor->id) }}">@csrf
<label for="slot">Время врача</label><select id="slot" name="appointment_datetime" required><option value="">Выберите время</option>
@foreach($slots as $clock)<option value="{{ $date.'T'.$clock }}" @selected(old('appointment_datetime')===$date.'T'.$clock)>{{ $clock }}</option>@endforeach</select>
<label style="display:flex;align-items:flex-start;gap:8px"><input style="width:auto" type="checkbox" name="accept_attachment" value="1" required>Согласен на запись и прикрепление к выбранному врачу. Врач увидит мои ФИО, дату рождения и сведения о наших приёмах. Доступ к общей медицинской карте этим действием не предоставляется.</label>
<input type="hidden" name="appointment_format" value="{{ $format }}">
@if($format==='telemedicine')
<p class="notice">@if(config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) Технический пилот видеосвязи, без дистанционного протокола. @else Пилотный режим. Видеосвязь и дистанционный протокол ещё не подключены. @endif Не используйте эту запись для реального лечения.</p>
<label style="display:flex;align-items:flex-start;gap:8px"><input style="width:auto" type="checkbox" name="accept_telemedicine" value="1" required>@if(config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) Понимаю, что это техническая проверка видеосвязи, а не медицинская консультация. @else Понимаю, что это тестовая дистанционная запись без подключения. @endif</label>
@endif
<button>Записаться</button></form>@endif</section>
</main></body></html>
