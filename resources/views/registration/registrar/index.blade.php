<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Регистратура — Норхнейм</title>
@include('registration.styles')
<style>
.shell{max-width:1120px}.toolbar,.fields,.search-results{display:flex;gap:12px;flex-wrap:wrap;align-items:end}.fields>label,.toolbar>label{display:flex;flex-direction:column;gap:4px;flex:1;min-width:150px}.fields input,.fields select,.toolbar input,.toolbar select{font:inherit;color:inherit;padding:9px;border:1px solid #c7d3d1;border-radius:7px;background:white;max-width:100%;min-width:0}.title-row{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.table-wrap{overflow-x:auto}.registry-table{width:100%;border-collapse:collapse;text-align:left}.registry-table td,.registry-table th{padding:10px 8px;border-bottom:1px solid #e1e9e8;vertical-align:middle}.registry-table th{font-size:13px;color:#617271}.patient-choice{border:1px solid #dbe3e2;border-radius:8px;padding:9px 12px;text-decoration:none}.slot-row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.slot-row label{padding:8px 10px;border:1px solid #c7d3d1;border-radius:7px}.slot-row label:has(input:checked){background:#e1eeea;border-color:#426e64}button:disabled{opacity:.5;cursor:not-allowed}.table-wrap form{margin:0}.actions{margin-top:15px}
</style></head><body><main class="shell">
    <div class="brand">НОРХНЕЙМ / РЕГИСТРАТУРА</div>
    <div class="title-row"><h1>Рабочее место регистратора</h1><a href="{{ route('registration.status') }}">Мой аккаунт</a></div>
    @if(session('success'))<p class="notice" role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<div class="error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <section class="panel">
        <form method="GET" action="{{ route('registration.registrar.index') }}" class="toolbar">
            <label>Клиника<select name="clinic_id" required>@foreach($clinics as $item)<option value="{{ $item->id }}" @selected((int)$item->id===$clinicId)>{{ $item->name }}</option>@endforeach</select></label>
            <label>Дата<input type="date" name="date" value="{{ $date }}" required></label>
            <button>Показать</button>
        </form>
        <p class="meta">Часовой пояс клиники: {{ $zone }}. Данные доступны только в выбранной клинике.</p>
    </section>
    <section class="panel">
        <h2>Записать пациента</h2>
        @if($clinic->clinic_type!==\App\Models\Clinic::TYPE_OUTPATIENT)<p class="notice">Создание и отмена амбулаторных записей доступны только для амбулаторных клиник.</p>@endif
        <p class="meta">Найдите пациента с действующим прикреплением к клинике. Новую медкарту или прикрепление здесь создать нельзя.</p>
        <form method="GET" action="{{ route('registration.registrar.index') }}" class="toolbar">
            <input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="date" value="{{ $date }}">
            <label>Поиск по ФИО<input name="q" value="{{ $q }}" placeholder="Не менее двух символов" minlength="2" maxlength="100" required></label><button>Найти</button>
        </form>
        @if(mb_strlen($q)>=2)
            <p class="meta">Результаты поиска (до 20)</p><div class="search-results">
            @forelse($patients as $item)
                <a class="patient-choice" href="{{ route('registration.registrar.index',['clinic_id'=>$clinicId,'date'=>$date,'q'=>$q,'patient_id'=>$item->id]) }}">
                    {{ trim($item->surname.' '.$item->name.' '.$item->patronym) }}<br><span class="meta">{{ $item->getRawOriginal('birth_at') ?: 'Дата рождения не указана' }}</span>
                </a>
            @empty<p>Пациенты не найдены.</p>@endforelse</div>
        @endif
        @if($patient)
            <p><strong>Пациент:</strong> {{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</p>
            <form method="GET" action="{{ route('registration.registrar.index') }}" class="fields">
                <input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="patient_id" value="{{ $patient->id }}"><input type="hidden" name="q" value="{{ $q }}">
                <label>Врач<select name="doctor_id" required><option value="">Выберите врача</option>@foreach($doctors as $doctor)<option value="{{ $doctor->id }}" @selected((int)$doctor->id===$doctorId)>{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }} · {{ $doctor->profession }}</option>@endforeach</select></label>
                <label>Дата<input type="date" name="date" value="{{ $date }}" min="{{ now($zone)->toDateString() }}" max="{{ now($zone)->addDays(90)->toDateString() }}" required></label>
                <button>Свободное время</button>
            </form>
            @if($day)
                @if(count($day['slots'])>0)
                    <form method="POST" action="{{ route('registration.registrar.store') }}" style="margin-top:18px">
                        @csrf<input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="patient_id" value="{{ $patient->id }}"><input type="hidden" name="doctor_id" value="{{ $doctorId }}">
                        <p class="meta">Свободные интервалы · {{ $duration }} мин · очный приём</p>
                        <div class="slot-row">@foreach($day['slots'] as $clock)<label><input type="radio" name="appointment_datetime" value="{{ $date.'T'.$clock }}" required> {{ $clock }}</label>@endforeach</div>
                        <div class="actions"><button>Записать пациента</button></div>
                    </form>
                @else<p class="notice">{{ $day['message'] ?? 'Нет свободных интервалов.' }}</p>@endif
            @endif
        @endif
    </section>
    <section class="panel">
        <div class="title-row"><h2>Записи на {{ $date }}</h2><span class="meta">{{ $appointments->total() }} записей</span></div>
        <div class="table-wrap"><table class="registry-table"><thead><tr><th>Время</th><th>Пациент</th><th>Врач</th><th>Формат / статус</th><th>Действие</th></tr></thead><tbody>
        @forelse($appointments as $record)
            @php
                $start=\App\Support\ClinicAppointmentTime::startInstant($record);
                $canCancel=$clinic->clinic_type===\App\Models\Clinic::TYPE_OUTPATIENT && $start && $start->getTimestamp()>now()->timestamp && !$record->appointment && $record->appointment_format==='in_person';
            @endphp
            <tr><td>{{ $start ? $start->setTimezone(new \DateTimeZone($zone))->format('H:i') : 'Уточнить время' }}</td>
                <td>{{ trim($record->patient_surname.' '.$record->patient_name.' '.$record->patient_patronym) }}</td>
                <td>{{ trim($record->doctor_surname.' '.$record->doctor_name.' '.$record->doctor_patronym) }}</td>
                <td>{{ $record->appointment_format==='telemedicine' ? 'Телемедицина' : 'Очный' }} · {{ $record->appointment ? 'Завершён' : 'Запланирован' }}</td>
                <td>@if($canCancel)<form method="POST" action="{{ route('registration.registrar.cancel',$record->id) }}" onsubmit="return confirm('Отменить эту запись на приём?')">@csrf @method('DELETE')<input type="hidden" name="clinic_id" value="{{ $clinicId }}"><button class="reject">Отменить</button></form>@else<span class="meta">—</span>@endif</td>
            </tr>
        @empty<tr><td colspan="5">Нет доступных записей на эту дату.</td></tr>@endforelse
        </tbody></table></div>
        <div class="actions">@if($appointments->previousPageUrl())<a href="{{ $appointments->previousPageUrl() }}">← Назад</a>@endif @if($appointments->nextPageUrl())<a href="{{ $appointments->nextPageUrl() }}">Далее →</a>@endif</div>
    </section>
    <footer><a href="{{ route('actions.logout') }}">Выйти из аккаунта</a></footer>
</main></body></html>
