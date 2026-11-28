<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Протокол приёма — Норхнейм</title>@include('registration.styles')
<style>.clinical-fields label{display:block;margin:12px 0 5px;font-weight:600}.clinical-fields input,.clinical-fields select{width:100%;max-width:100%;font:inherit;padding:9px;border:1px solid #c7d3d1;border-radius:7px}.clinical-fields textarea{min-height:100px}.clinical-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}@media(max-width:600px){.clinical-grid{grid-template-columns:1fr}}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Протокол очного приёма</h1>
<p><a href="{{ route('registration.clinical.patients.show',['clinic'=>$clinicId,'patient'=>$patient->id]) }}">← Приёмы пациента</a></p>
@if(session('visit_notice'))<p class="notice">{{ session('visit_notice') }}</p>@endif
@if($errors->encounter->any())<div class="error">@foreach($errors->encounter->all() as $error)<div>{{ $error }}</div>@endforeach<p>Изменения не сохранены. Исправьте ошибки и повторно заполните изменённые поля.</p></div>@endif
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2>
<p>Дата рождения: {{ $patient->birth_at ?: '—' }} · Приём № {{ $record->id }}</p>
@php($date=\App\Support\ClinicAppointmentTime::displayDate($record,$timezone))
<p>{{ $date?->format('d.m.Y H:i') ?? 'Не определено' }} ({{ $timezone }})</p>
<p class="meta">Автор: {{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</p></section>
@if(!$editable)
@if(!$medicalActionsAllowed)
<p class="notice">Медицинские полномочия приостановлены. Изменение протокола недоступно.</p>
@else
<p class="notice">Заполнение недоступно до назначенного времени приёма или при отсутствии подтверждённого времени.</p>
@endif
@if($encounter)
<section class="panel"><h2>Сохранённый протокол — только чтение</h2>
<p class="meta">Отображаются ранее сохранённые сведения. Новые медицинские действия недоступны.</p>
<dl>
<dt>Явка пациента</dt><dd>{{ ['unknown'=>'Не отмечена','present'=>'Явился','absent'=>'Не явился'][$encounter->attendance_status] ?? '—' }}</dd>
<dt>Консультация</dt><dd>{{ ['not_started'=>'Не начата','in_progress'=>'В процессе','completed'=>'Состоялась','not_held'=>'Не состоялась'][$encounter->consultation_status] ?? '—' }}</dd>
<dt>Тип приёма</dt><dd>{{ ['initial'=>'Первичный','repeat'=>'Повторный'][$encounter->visit_type] ?? '—' }}</dd>
@foreach(['noncompletion_reason'=>'Причина несостоявшейся консультации','patient_condition'=>'Состояние пациента','disability_group'=>'Группа инвалидности','disability_details'=>'Сведения об инвалидности','diagnosis_code'=>'Код диагноза','diagnosis_title'=>'Наименование диагноза','service_code'=>'Код услуги','service_name'=>'Наименование услуги'] as $field=>$fieldLabel)
<dt>{{ $fieldLabel }}</dt><dd style="white-space:pre-wrap">{{ filled($encounter->{$field}) ? $encounter->{$field} : '—' }}</dd>
@endforeach
</dl>
@foreach(['complaints'=>'Жалобы','disease_history'=>'Анамнез заболевания','life_history'=>'Анамнез жизни','social_history'=>'Социальный анамнез','mental_status'=>'Психический статус','conclusion'=>'Заключение','recommendations'=>'Рекомендации'] as $field=>$fieldLabel)
<h2>{{ $fieldLabel }}</h2><p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ filled($encounter->{$field}) ? $encounter->{$field} : '—' }}</p>
@endforeach
</section>
@else
<p class="meta">Протокол ещё не создан.</p>
@endif
@else
<form method="POST" action="{{ route('registration.clinical.encounters.save',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id]) }}" class="clinical-fields">@csrf
<section class="panel"><h2>Явка и результат</h2>
<div class="clinical-grid">
<div><label for="attendance_status">Явка пациента</label><select id="attendance_status" name="attendance_status" required>
@foreach(['unknown'=>'Не отмечена','present'=>'Явился','absent'=>'Не явился'] as $value=>$text)<option value="{{ $value }}" @selected(($encounter?->attendance_status ?? 'unknown')===$value)>{{ $text }}</option>@endforeach</select></div>
<div><label for="consultation_status">Консультация</label><select id="consultation_status" name="consultation_status" required>
@foreach(['not_started'=>'Не начата','in_progress'=>'В процессе','completed'=>'Состоялась','not_held'=>'Не состоялась'] as $value=>$text)<option value="{{ $value }}" @selected(($encounter?->consultation_status ?? 'not_started')===$value)>{{ $text }}</option>@endforeach</select></div></div>
<label for="noncompletion_reason">Причина несостоявшейся консультации</label><textarea id="noncompletion_reason" name="noncompletion_reason" maxlength="1000">{{ $encounter?->noncompletion_reason }}</textarea></section>
<section class="panel"><h2>Клинический протокол</h2><p class="meta">Заполняется только при фактической явке и проведении консультации. Для завершения требуются тип приёма и заключение.</p>
<label for="visit_type">Тип приёма</label><select id="visit_type" name="visit_type"><option value="">Не выбран</option>@foreach(['initial'=>'Первичный','repeat'=>'Повторный'] as $value=>$text)<option value="{{ $value }}" @selected($encounter?->visit_type===$value)>{{ $text }}</option>@endforeach</select>
<div class="clinical-grid">
@foreach(['patient_condition'=>['Состояние пациента',255],'disability_group'=>['Группа инвалидности',50],'disability_details'=>['Сведения об инвалидности',500],'diagnosis_code'=>['Код диагноза',24],'diagnosis_title'=>['Наименование диагноза',255],'service_code'=>['Код услуги',32],'service_name'=>['Наименование услуги',255]] as $field=>$definition)
<div><label for="{{ $field }}">{{ $definition[0] }}</label><input id="{{ $field }}" name="{{ $field }}" maxlength="{{ $definition[1] }}" value="{{ $encounter?->{$field} }}"></div>@endforeach</div>
@foreach(['complaints'=>['Жалобы',8000],'disease_history'=>['Анамнез заболевания',16000],'life_history'=>['Анамнез жизни',16000],'social_history'=>['Социальный анамнез',8000],'mental_status'=>['Психический статус',16000],'conclusion'=>['Заключение',16000],'recommendations'=>['Рекомендации',16000]] as $field=>$definition)
<label for="{{ $field }}">{{ $definition[0] }}</label><textarea id="{{ $field }}" name="{{ $field }}" maxlength="{{ $definition[1] }}">{{ $encounter?->{$field} }}</textarea>@endforeach
<button type="submit">Сохранить протокол</button></section></form>
<p class="meta">Сохранение не является электронной подписью. Изменения фиксируются в существующем журнале медицинских приёмов. Протокол не меняет диагноз в общей медкарте.</p>
@endif
@if(config('registered_clinical.context_review_enabled') === true && $editable && $encounter?->attendance_status==='present' && $encounter?->consultation_status==='completed')
<section class="panel"><h2>Клинический контекст</h2><a class="btn" href="{{ route('registration.clinical.context-review.index',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id]) }}">Проверить доступные медицинские сведения</a></section>
@endif
@if(config('registered_clinical.document_drafts_enabled') === true && $editable && $encounter?->attendance_status==='present' && $encounter?->consultation_status==='completed')
<section class="panel"><h2>Медицинские документы</h2><a class="btn" href="{{ route('registration.clinical.document-drafts.index',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id]) }}">Сформировать черновик по приёму</a></section>
@endif
@if(config('registered_clinical.orders_enabled') === true && $editable && $encounter?->attendance_status==='present' && $encounter?->consultation_status==='completed')
<section class="panel"><h2>Назначения и направления</h2><a class="btn" href="{{ route('registration.clinical.orders.index',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id]) }}">Открыть назначения по приёму</a></section>
@endif
</main></body></html>
