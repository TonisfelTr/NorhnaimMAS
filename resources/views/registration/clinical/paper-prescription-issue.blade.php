<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Запись о выдаче бумажного рецепта</title>@include('registration.styles')<style>dd{white-space:pre-wrap;overflow-wrap:anywhere}@media print{body{display:none!important}}</style></head><body><main class="shell">
<p><a href="{{ route('registration.clinical.prescription-drafts.index',$args) }}">← К черновикам и учтённым рецептам</a></p>
<h1>Запись о выдаче бумажного рецепта № {{ $issueId }}</h1>
<p class="notice">Внутренняя запись врача о факте выдачи. НЕ РЕЦЕПТ. Не является электронной подписью, подтверждением отпуска в аптеке или независимой проверкой факта выдачи.</p>
@php($sheet=$snapshot['sheet'])
@php($paper=$snapshot['paper'])
<section class="panel"><h2>Зафиксированные сведения</h2><dl>
<dt>Врач</dt><dd>{{ $sheet['doctor_name'] }}</dd><dt>Пациент</dt><dd>{{ $sheet['patient_name'] }}</dd><dt>Дата рождения</dt><dd>{{ $sheet['birth_date'] }}</dd>
<dt>Форма</dt><dd>{{ $paper['form'] }}</dd><dt>Дата выдачи по сообщению врача</dt><dd>{{ $paper['issued_on'] }}</dd><dt>Срок действия</dt><dd>{{ $paper['validity_days'] }} дней</dd>
<dt>Препарат</dt><dd>{{ $sheet['drug_name'] }} · {{ $sheet['generic_name'] }}</dd><dt>Форма выпуска</dt><dd>{{ $sheet['drug_form'] }}</dd><dt>Дозировка формы выпуска</dt><dd>{{ $paper['dispensing_strength'] }}</dd>
<dt>Количество</dt><dd>{{ $sheet['quantity'] }} {{ $sheet['quantity_unit'] }}</dd><dt>Способ применения на бланке</dt><dd>{{ $paper['paper_use'] }}</dd>
@if(isset($paper['preparation']))<dt>Подготовка бланка в системе</dt><dd>{{ $paper['preparation']['template'] }} · ОКУД {{ $paper['preparation']['okud'] ?? 'не указан' }} · ОКПО {{ $paper['preparation']['okpo'] ?? 'не указан' }}</dd>@endif
<dt>Источник, указанный врачом</dt><dd>{{ $paper['official_reference'] }}</dd><dt>Подтверждённая редакция</dt><dd>{{ $sheet['revision'] }} · подтверждение № {{ $sheet['review_id'] }}</dd><dt>Время внесения записи</dt><dd>{{ $recordedAt }}</dd>
</dl></section><section class="panel"><h2>Реквизиты на момент учёта</h2><dl>@foreach(['organization_name'=>'Организация / ИП','clinic_name'=>'Подразделение','activity_address'=>'Адрес деятельности','contact_phone'=>'Телефон','license_number'=>'Номер лицензии','issuer'=>'Выдавший орган','issued_at'=>'Дата выдачи лицензии'] as $key=>$label)<dt>{{ $label }}</dt><dd>{{ $sheet['identity'][$key] ?: 'Не указано' }}</dd>@endforeach</dl></section>
<p>Запись неизменяема. Повторная выписка, исправление и аннулирование пока не поддерживаются. Изменение назначения не изменяет этот исторический снимок.</p></main></body></html>