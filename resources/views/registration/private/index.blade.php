<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Частная практика — Норхнейм</title>@include('registration.styles')
<style>.workspace-scroll{overflow-x:auto}.workspace-table{width:100%;border-collapse:collapse;font-size:14px}.workspace-table th,.workspace-table td{text-align:left;border-bottom:1px solid #e4eaea;padding:9px 6px;vertical-align:middle}.workspace-table input[type=time]{width:7.5rem;min-width:0}.workspace-table input[type=checkbox]{width:auto}.scope-form{display:flex;gap:12px;align-items:center;flex-wrap:wrap}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЧАСТНАЯ ПРАКТИКА</div><h1>Частная практика</h1>
@if(\Illuminate\Support\Facades\Schema::hasTable('balance_topups') && \App\Billing\BalanceAccess::allows(auth()->user()))<p><a class="btn" href="{{ route('balance.index') }}">Баланс и платежи</a></p>@endif

@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@if(\App\Services\DoctorClinicMembershipService::enabled())<p><a class="btn" href="{{ route('registration.memberships.index') }}">Дополнительные места работы</a></p>@endif
<section class="panel"><h2>{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</h2>
<p>{{ $doctor->profession }} · {{ $organization->name }}</p><p>Лицензия № {{ $license->license_number }}</p>
<p class="meta">Документы подтверждены платформой вручную. Адрес: {{ $doctor->address_job }}. Часовой пояс: {{ $timezone }}.</p>
</section>
<section class="panel"><h2>Моё расписание</h2><p class="meta">Настройка рабочих часов на неделю. При открытой онлайн-записи новые интервалы рассчитываются по этому графику. Ранее созданные приёмы не изменяются.</p>
<form method="POST" action="{{ route('registration.private.schedule') }}">@csrf @method('PUT')
<div class="workspace-scroll"><table class="workspace-table"><thead><tr><th>День</th><th>Работаю</th><th>С</th><th>До</th></tr></thead><tbody>
@foreach(['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'] as $offset=>$label)
@php($day = $offset+1) @php($row = $schedule->get($day))
<tr><td>{{ $label }}</td><td><input type="checkbox" name="days[{{ $day }}][enabled]" value="1" aria-label="{{ $label }} — рабочий день" @checked((bool)old('days.'.$day.'.enabled',$row?->enabled ?? false))></td>
<td><input type="time" name="days[{{ $day }}][start]" aria-label="{{ $label }} — начало" value="{{ old('days.'.$day.'.start',substr((string)($row?->start_time ?? '09:00'),0,5)) }}"></td>
<td><input type="time" name="days[{{ $day }}][end]" aria-label="{{ $label }} — окончание" value="{{ old('days.'.$day.'.end',substr((string)($row?->end_time ?? '18:00'),0,5)) }}"></td></tr>
@endforeach
</tbody></table></div><button>Сохранить расписание</button></form></section>
<section class="panel"><h2>Онлайн-запись</h2>
<p class="meta">При включении подтверждённый профиль, специальность и адрес приёма доступны пациентам с привязанной медкартой. Очные и дистанционные записи используют общие свободные интервалы.</p>
<form method="POST" action="{{ route('registration.private.booking-settings') }}">@csrf @method('PUT')
<input type="hidden" name="enabled" value="0"><label style="display:flex;align-items:center;gap:8px"><input style="width:auto" type="checkbox" name="enabled" value="1" @checked($doctor->private_booking_enabled)> Принимать онлайн-записи</label>
@if(config('private_telemedicine.booking_enabled'))
    @if($telemedicinePermitted)
        <input type="hidden" name="telemedicine_enabled" value="0"><label style="display:flex;align-items:center;gap:8px"><input style="width:auto" type="checkbox" name="telemedicine_enabled" value="1" @checked($doctor->private_telemedicine_booking_enabled)> Открыть дистанционную запись для своих пациентов после очного приёма</label>
        <p class="meta">@if(config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) Технический пилот видеосвязи: дистанционный протокол ещё недоступен. @else Тестовый режим записи: видеоподключение и дистанционный протокол пока недоступны. @endif</p>
    @else<p class="meta">Дистанционная запись требует разрешения платформы для частной практики.</p>@endif
@endif
<button>Сохранить настройку</button></form></section>
<section class="panel"><h2>Мои пациенты</h2><p class="meta">Только явные активные прикрепления к вашему профилю в частной практике.</p>
<form method="GET" action="{{ route('registration.private.index') }}" class="scope-form"><input name="q" aria-label="Поиск по ФИО" placeholder="Поиск по ФИО" maxlength="100" value="{{ $q }}"><button>Найти</button></form>
<div class="workspace-scroll"><table class="workspace-table"><thead><tr><th>ФИО</th><th>Дата рождения</th></tr></thead><tbody>
@forelse($patients as $patient)<tr><td><a href="{{ route('registration.clinical.patients.show',['clinic'=>0,'patient'=>$patient->id]) }}">{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</a></td><td>{{ $patient->birth_at ? \Illuminate\Support\Carbon::parse($patient->birth_at)->format('d.m.Y') : '—' }}</td></tr>
@empty<tr><td colspan="2">Нет прикреплённых пациентов.</td></tr>@endforelse</tbody></table></div>{{ $patients->links() }}</section>
@if(config('private_telemedicine.protocol_enabled'))<section class="panel"><h2>Дистанционные протоколы</h2><p><a href="{{ route('registration.private.protocol.index') }}">История подготовленных сеансов →</a></p><p class="meta">Пилот: запись исхода врачом, без официального подписания.</p></section>@endif
<section class="panel"><h2>Предстоящие приёмы</h2><div class="workspace-scroll"><table class="workspace-table"><thead><tr><th>Дата и время</th><th>Пациент</th></tr></thead><tbody>
@forelse($appointments as $appointment)
@php($date = \App\Support\ClinicAppointmentTime::displayDate($appointment,$timezone))
<tr><td>{{ $date?->format('d.m.Y H:i') ?? 'Не определено' }}<br><span class="meta">{{ $appointment->appointment_format==='telemedicine' ? 'Дистанционная запись (пилот)' : 'Очный приём' }}</span></td><td>{{ trim($appointment->surname.' '.$appointment->name.' '.$appointment->patronym) }}@if((config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) && $appointment->private_online_booking && $appointment->appointment_format==='telemedicine')<br><a href="{{ route('registration.private.video.show',$appointment->id) }}">Видеосвязь / статус →</a>@endif</td></tr>
@empty<tr><td colspan="2">Нет предстоящих приёмов.</td></tr>@endforelse</tbody></table></div>{{ $appointments->links() }}</section>
<p class="notice">Пациент прикрепляется при самостоятельной записи. Откройте его имя для протоколов собственных очных приёмов. @if(config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) Видеосвязь доступна только в техническом пилоте. @if(config('private_telemedicine.protocol_enabled')) Доступен отдельный пилотный протокол. @else Дистанционный протокол не подключён. @endif @else Дистанционные записи в пилотном режиме не открывают видеосеанс и не дают доступа к дистанционному протоколу. @endif</p>
<footer><a href="{{ route('registration.status') }}">Статус регистрации</a> · <a href="{{ route('actions.logout') }}">Выйти</a></footer>
</main></body></html>
