<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Медицинская карта — Норхнейм</title>@include('registration.styles')
<style>.tabs{display:flex;flex-wrap:wrap;gap:7px;margin:12px 0}.tabs a{border:1px solid #c7d3d1;border-radius:8px;padding:7px 11px;text-decoration:none}.tabs a[aria-current=page]{background:#223e3e;color:white;border-color:#223e3e}.record{border-top:1px solid #dbe3e2;padding:15px 0}.record:first-of-type{border-top:0}.content{white-space:pre-wrap;overflow-wrap:anywhere}.record summary{cursor:pointer;font-weight:600}.section-name{font-weight:600;margin:10px 0 4px}details{margin:6px 0}.record p{margin:5px 0}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Медицинская карта</h1>
<p><a href="{{ route('registration.clinical.patients.show',['clinic'=>$clinicId,'patient'=>$patient->id]) }}">← К приёмам пациента</a></p>
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2><p>Дата рождения: {{ $patient->birth_at ?: '—' }}</p><p class="meta">Рабочий контекст: {{ $label }}. Только собственные записи с подтверждённой принадлежностью. Данные других клиник и специалистов не включены.</p></section>
<nav class="tabs" aria-label="Разделы медицинской карты">
@foreach($tabs as $key=>$title)
<a href="{{ route('registration.clinical.card',['clinic'=>$clinicId,'patient'=>$patient->id,'tab'=>$key]) }}" @if($tab===$key) aria-current="page" @endif>{{ $title }}</a>
@endforeach
</nav>
<section class="panel"><h2>{{ $tabs[$tab] }}</h2><p class="meta">Просмотр. Всего доступных записей: {{ $rows->total() }}. Старые записи с неустановленным контекстом не отображаются.</p>
@forelse($rows as $row)
<article class="record"><p class="meta">Дата записи: {{ $row->created_at ? \Illuminate\Support\Carbon::parse($row->created_at)->format('d.m.Y') : 'Дата не указана' }}</p>
@switch($tab)
@case('encounters')
    <h2>{{ $row->diagnosis_code }} {{ $row->diagnosis_title ?: 'Протокол приёма' }}</h2>
    @php($visit=(new \App\Models\RegistryRecord())->setRawAttributes(['for_datetime'=>$row->for_datetime,'appointment_starts_at_utc'=>$row->appointment_starts_at_utc],true))
    @php($visitDate=\App\Support\ClinicAppointmentTime::displayDate($visit,$timezone))
    <p class="meta">Время приёма: {{ $visitDate?->format('d.m.Y H:i') ?? 'Не определено' }} · {{ $timezone }}</p>
    <p class="meta">Статус консультации: {{ ['completed'=>'Состоялась','not_started'=>'Не начата','in_progress'=>'В процессе','not_held'=>'Не состоялась'][$row->consultation_status] ?? $row->consultation_status }}</p>
    @foreach(['complaints'=>'Жалобы','disease_history'=>'Анамнез заболевания','life_history'=>'Анамнез жизни','social_history'=>'Социальный анамнез','mental_status'=>'Психический статус','conclusion'=>'Заключение','recommendations'=>'Рекомендации'] as $field=>$fieldLabel)
        @if(filled($row->{$field}))<div class="section-name">{{ $fieldLabel }}</div><div class="content">{{ $row->{$field} }}</div>@endif
    @endforeach
    <p><a href="{{ route('registration.clinical.encounters.edit',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$row->registry_record_id]) }}">К протоколу приёма</a></p>
@break
@case('diagnoses')<h2>{{ $row->code }} — {{ $row->title }}</h2>@break
@case('anamneses')
@case('epicrises')
    <h2>{{ $row->title ?? 'Эпикриз' }}</h2><p>{{ $row->code }} {{ $row->diagnosis_title }}</p><div class="content">{{ trim(strip_tags(html_entity_decode((string)$row->text,ENT_QUOTES|ENT_HTML5,'UTF-8'))) }}</div>
@break
@case('assignments')
    <h2>{{ $row->drug_name_snapshot }}</h2><p>{{ $row->generic_name_snapshot }}</p>
    <dl><dt>Статус</dt><dd>{{ ['active'=>'Активно','completed'=>'Завершено','cancelled'=>'Отменено'][$row->status] ?? $row->status }}</dd><dt>Период</dt><dd>{{ $row->starts_on }} — {{ $row->ends_on ?? 'не указан' }}</dd><dt>Дозировка</dt><dd>{{ $row->dosage }}</dd><dt>Схема</dt><dd class="content">{{ $row->schedule }}</dd><dt>Указания врача</dt><dd class="content">{{ $row->doctor_instructions }}</dd></dl>
@break
@case('prescriptions')
    <h2>{{ $row->generic_name }} · {{ $row->dosage }}</h2><dl><dt>Выписан</dt><dd>{{ $row->issued_at }}</dd><dt>Форма</dt><dd>{{ $row->drug_form }} · {{ $row->prescription_form }}</dd><dt>Количество</dt><dd>{{ $row->quantity }}</dd><dt>Указания</dt><dd class="content">{{ $row->usage_instructions }}</dd><dt>Срок</dt><dd>{{ $row->validity_period }}</dd></dl>
@break
@case('laboratory')
    <h2>Исследование № {{ $row->id }}</h2><p>Материал: {{ $row->sample_type }} · {{ ['ordered'=>'Назначено','processing'=>'В работе','ready'=>'Готово'][$row->status] ?? $row->status }}</p>
    @if($row->status==='ready')<p><a href="{{ route('registration.clinical.lab-result',['clinic'=>$clinicId,'patient'=>$patient->id,'research'=>$row->id]) }}">Результаты исследования</a></p>@endif
@break
@case('instrumental')
    <h2>{{ $row->name }}</h2><p>{{ $row->study_type }} · {{ $row->body_area }} · {{ \App\Models\InstrumentalResearch::STATUSES[$row->status] ?? $row->status }}</p>
    @if($row->status==='ready')@foreach(['description'=>'Описание','conclusion'=>'Заключение','recommendations'=>'Рекомендации'] as $field=>$fieldLabel)@if(filled($row->{$field}))<div class="section-name">{{ $fieldLabel }}</div><div class="content">{{ $row->{$field} }}</div>@endif @endforeach @endif
@break
@case('documents')<h2>{{ $row->name }}</h2><p class="content">{{ $row->description }}</p><p class="meta">Карточка документа. Загрузка файла пока не подключена.</p>@break
@case('clinical_documents')<h2>{{ $row->type }}</h2><p>{{ $row->issued_at }} · {{ $row->status }}</p><p class="meta">Карточка заключения. Просмотр содержимого пока не подключён.</p>@break
@endswitch
</article>
@empty<p>Нет доступных записей в этом разделе.</p>@endforelse
{{ $rows->links() }}</section>
<p class="meta">Диагнозы в протоколах доступны в разделе «Приёмы». Общий диагноз пациента и записи без однозначного контекста не используются. Создание назначений, направлений и документов — отдельный этап.</p>
</main></body></html>
