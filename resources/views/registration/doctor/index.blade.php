<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Кабинет врача — Норхнейм</title>@include('registration.styles')
<style>.scope-form{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.scope-form select,.scope-form input{padding:8px;border:1px solid #c7d3d1;border-radius:7px;font:inherit;max-width:100%;min-width:120px}.workspace-table{width:100%;border-collapse:collapse;font-size:14px}.workspace-table th,.workspace-table td{text-align:left;border-bottom:1px solid #e4eaea;padding:9px 6px;vertical-align:top}.workspace-scroll{overflow-x:auto}.profile-name{font-size:18px;font-weight:600}.workspace-table th{color:#617271;font-weight:600}.workspace-sub{display:block;color:#617271;font-size:12px}</style>
</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / КАБИНЕТ ВРАЧА</div><h1>Рабочее место врача</h1>
@if(\Illuminate\Support\Facades\Schema::hasTable('balance_topups') && \App\Billing\BalanceAccess::allows(auth()->user()))<p><a class="btn" href="{{ route('balance.index') }}">Баланс и платежи</a></p>@endif

@if(\App\Services\DoctorClinicMembershipService::enabled())<p><a class="btn" href="{{ route('registration.memberships.index') }}">Дополнительные места работы</a></p>@endif
<section class="panel">
    <div class="profile-name">{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</div>
    <p>{{ $doctor->profession }}</p>
    <p class="meta">Аккредитация проверена вручную · действует до {{ $doctor->accreditation_valid_until?->format('d.m.Y') }}</p>
    <form method="GET" action="{{ route('registration.doctor.index') }}" class="scope-form">
        <label for="clinic_id">Место работы</label>
        <select id="clinic_id" name="clinic_id" required>
            @foreach($clinics as $option)<option value="{{ $option->id }}" @selected((int)$option->id === (int)$clinic->id)>{{ $option->name }}</option>@endforeach
        </select><button>Переключить</button>
    </form>
</section>
<section class="panel"><h2>Мои пациенты</h2>
<p class="meta">Только действующие прикрепления к вам в выбранной клинике.</p>
<form method="GET" action="{{ route('registration.doctor.index') }}" class="scope-form">
    <input type="hidden" name="clinic_id" value="{{ $clinic->id }}">
    <input name="q" aria-label="Поиск по ФИО" placeholder="Поиск по ФИО" maxlength="100" value="{{ $q }}"><button>Найти</button>
</form>
<div class="workspace-scroll"><table class="workspace-table"><thead><tr><th>ФИО</th><th>Дата рождения</th></tr></thead><tbody>
@forelse($patients as $patient)<tr><td><a href="{{ route('registration.clinical.patients.show',['clinic'=>$clinic->id,'patient'=>$patient->id]) }}">{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</a></td><td>{{ $patient->birth_at ? \Illuminate\Support\Carbon::parse($patient->birth_at)->format('d.m.Y') : '—' }}</td></tr>
@empty<tr><td colspan="2">Нет прикреплённых пациентов.</td></tr>@endforelse
</tbody></table></div>{{ $patients->links() }}</section>
<section class="panel"><h2>Предстоящие приёмы</h2><p class="meta">Часовой пояс клиники: {{ $timezone }}. Показаны только ваши записи.</p>
<div class="workspace-scroll"><table class="workspace-table"><thead><tr><th>Дата и время</th><th>Пациент</th></tr></thead><tbody>
@forelse($appointments as $appointment)
    @php($date = \App\Support\ClinicAppointmentTime::displayDate($appointment, $timezone))
    <tr><td>{{ $date?->format('d.m.Y H:i') ?? 'Не определено' }}@if(!\App\Support\ClinicAppointmentTime::startInstant($appointment))<small class="workspace-sub">Часовой пояс исходной записи не подтверждён</small>@endif</td><td>{{ trim($appointment->surname.' '.$appointment->name.' '.$appointment->patronym) }}</td></tr>
@empty<tr><td colspan="2">Нет предстоящих приёмов.</td></tr>@endforelse
</tbody></table></div>{{ $appointments->links() }}</section>
<p class="notice">Откройте пациента, чтобы заполнить протокол собственного очного приёма. Требуется действующая лицензия клиники. Полная медкарта, назначения и телемедицина пока закрыты.</p>
<footer><a href="{{ route('registration.status') }}">Статус регистрации</a> · <a href="{{ route('actions.logout') }}">Выйти</a></footer>
</main></body></html>
