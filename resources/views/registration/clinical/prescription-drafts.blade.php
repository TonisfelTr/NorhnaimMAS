<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Черновики рецептов — Норхнейм</title>@include('registration.styles')
<style>label{display:block;margin-top:12px}input:not([type=checkbox]){width:100%;padding:8px;border:1px solid #c7d3d1;border-radius:7px;font:inherit}.draft-row{border-top:1px solid #dbe3e2;padding:14px 0}dd{white-space:pre-wrap}</style></head>
<body><main class="shell"><div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Черновики рецептов</h1>
@php($args=['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id])
<p><a href="{{ route('registration.clinical.orders.index',$args) }}">← Назначения и направления</a> · <a href="{{ route('registration.clinical.encounters.edit',$args) }}">Протокол приёма</a></p>
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2><p class="meta">Приём № {{ $record->id }}</p>@if($reviewEnabled)<p>Дата рождения: {{ $patient->getRawOriginal('birth_at') ? $patient->birth_at : 'Не указана' }} · Врач: {{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</p>@endif<p class="notice"><strong>Черновик. Не является рецептом.</strong> Не предназначен для предъявления в аптеке. Официальный бланк и подпись формируются вне системы. Доступен учёт фактически выданных бумажных рецептов при включённом модуле. Доступный контрольный лист — не рецептурный бланк.</p></section>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->drafts->any())<div class="error">@foreach($errors->drafts->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if($paperIssueEnabled && count($paperIssues))
<section class="panel"><h2>Учтённые бумажные рецепты приёма</h2><p class="meta">Записи врача о факте выдачи, не копии рецептов.</p>
@foreach($paperIssues as $assignmentId=>$issueId)<p><a href="{{ route('registration.clinical.prescription-drafts.paper-issue.show',$args+['assignment'=>$assignmentId]) }}">Запись о выдаче № {{ $issueId }}</a></p>@endforeach
</section>@endif
<section class="panel"><h2>Активные назначения этого приёма</h2><p class="meta">Доза, форма и схема берутся из сохранённого назначения и здесь не изменяются. Укажите общее количество единиц и явно назовите единицу. Проверка дозировки, взаимодействий, противопоказаний и возможности выписки остаётся обязанностью врача.</p>
@forelse($assignments as $item)
@php($draft=$drafts->get($item->id))
<div class="draft-row"><h3>{{ $item->drug_name_snapshot }} @if($item->generic_name_snapshot) ({{ $item->generic_name_snapshot }}) @endif</h3>
<dl><dt>Форма</dt><dd>{{ $item->drug_form }}</dd><dt>Доза</dt><dd>{{ $item->dosage }} {{ $item->dosage_unit }}</dd><dt>Схема</dt><dd>{{ $item->schedule }}</dd><dt>Инструкции врача</dt><dd>{{ $item->doctor_instructions }}</dd></dl>
@if($draft)<p class="meta">{{ $draft->withdrawn_at ? 'Черновик отозван' : 'Черновик сохранён' }}</p>@endif
@if($paperIssues->has($item->id))
<p class="notice">Бумажный рецепт учтён. Черновик закрыт для изменений.</p>
@else
<form method="POST" action="{{ route('registration.clinical.prescription-drafts.store',$args+['assignment'=>$item->id]) }}">@csrf
<label for="quantity-{{ $item->id }}">Общее количество</label><input id="quantity-{{ $item->id }}" name="quantity" type="number" min="1" max="10000" required value="{{ $draft && !$draft->withdrawn_at ? $draft->quantity : '' }}">
<label for="unit-{{ $item->id }}">Единица количества (не единица дозы)</label><input id="unit-{{ $item->id }}" name="quantity_unit" maxlength="80" required value="{{ $draft && !$draft->withdrawn_at ? $draft->quantity_unit : '' }}">
<label><input type="checkbox" name="reviewed_safety" value="1" required> Проверил назначение, клиническую безопасность и количество.</label><div class="actions"><button type="submit">Сохранить черновик</button></div></form>
@if($draft && !$draft->withdrawn_at)<form method="POST" action="{{ route('registration.clinical.prescription-drafts.withdraw',$args+['assignment'=>$item->id]) }}" class="actions">@csrf @method('DELETE')<button class="reject" type="submit">Отозвать черновик</button></form>@endif
@if($reviewEnabled && isset($confirmations[$item->id]))
@php($confirmation=$confirmations[$item->id])
<div class="panel" style="margin-top:16px">
<h3>Подтверждение сохранённого содержимого</h3>
<p class="meta">Это внутреннее подтверждение проверки текста, а не электронная подпись, выписка или разрешение на лечение. При изменении черновика, назначения, протокола или связанных сведений потребуется новая проверка. Проверьте актуальную инструкцию, противопоказания, взаимодействия и ограничения самостоятельно.</p>
<dl>
<dt>Текущее название в справочнике</dt><dd>{{ $item->catalog_name }} ({{ $item->catalog_generic_name }})</dd>
<dt>Количество по сохранённому черновику</dt><dd>{{ $draft->quantity }} {{ $draft->quantity_unit }}</dd>
<dt>Период назначения</dt><dd>{{ $item->starts_on }} — {{ $item->ends_on ?? 'не указан' }}</dd>
<dt>Показания (текст врача)</dt><dd>{{ $item->indication_text }}</dd>
<dt>Противопоказания (текст врача)</dt><dd>{{ $item->contraindications_text }}</dd>
<dt>Побочные эффекты</dt><dd>{{ $item->side_effects_text ?? 'Не указаны' }}</dd>
<dt>Пропуск дозы</dt><dd>{{ $item->missed_dose_instructions ?? 'Не указано' }}</dd>
<dt>Действия при передозировке</dt><dd>{{ $item->overdose_actions }}</dd>
<dt>Тревожные признаки</dt><dd>{{ $item->warning_signs ?? 'Не указаны' }}</dd>
</dl>
@if($confirmation['confirmed_at'])
<p class="notice"><strong>Содержимое подтверждено</strong> · {{ \Illuminate\Support\Carbon::parse($confirmation['confirmed_at'])->setTimezone($timezone)->format('d.m.Y H:i P') }}. Не является рецептом.</p>
@if(config('registered_clinical.prescription_print_preview_enabled') === true)
<form method="POST" action="{{ route('registration.clinical.prescription-drafts.print-preview',$args+['assignment'=>$item->id]) }}">@csrf
<input type="hidden" name="snapshot_token" value="{{ $confirmation['token'] }}">
<div class="actions"><button type="submit">Контрольный лист для печати</button></div>
</form>
<p class="meta">При открытии текущая редакция, доступ и лицензия проверяются заново. Лист только для внутренней сверки; не является рецептом.</p>
@endif
@else
<p class="notice">Требуется подтверждение текущей версии.</p>
<form method="POST" action="{{ route('registration.clinical.prescription-drafts.confirm',$args+['assignment'=>$item->id]) }}">@csrf
<input type="hidden" name="snapshot_token" value="{{ $confirmation['token'] }}">
<label><input type="checkbox" name="reviewed_content" value="1" required> Сверил сохранённые сведения, назначение, количество и актуальный протокол. Самостоятельно проверил клинические ограничения.</label>
<label><input type="checkbox" name="acknowledge_not_issued" value="1" required> Понимаю, что подтверждение не выписывает рецепт и не даёт права предъявлять его в аптеке.</label>
<div class="actions"><button type="submit">Подтвердить содержимое черновика</button></div>
</form>
@endif
</div>
@endif
@endif
</div>
@empty<p>Нет активных назначений с подходящим происхождением и действующей записью в справочнике.</p>@endforelse
{{ $assignments->links() }}</section>
<section class="panel"><h2>Справочник показаний</h2><p class="meta">Это не персонализированный подбор и не проверка безопасности. Показываются только записи справочника с отметкой «показан в России» для точного кода диагноза протокола. Сведения справочника требуют проверки по актуальной инструкции. Возраст, анализы, сопутствующие состояния и взаимодействия не оценивались. Препараты, помеченные strict, исключены; это не подтверждает отсутствие иных ограничений.</p>
@if($reference['code'])<p>Код диагноза: <strong>{{ $reference['code'] }}</strong></p>@else<p>В протоколе нет однозначного кода из справочника.</p>@endif
@if($reference['truncated'])<p class="meta">Показаны первые 12 позиций по алфавиту. Список не является исчерпывающим.</p>@endif
@if(config('registered_clinical.reference_ai_enabled') === true && $reference['items'])
<form method="POST" action="{{ route('registration.clinical.prescription-drafts.reference-ai',$args) }}">@csrf<button type="submit">Справочная группировка локальной моделью</button></form><p class="meta">Модели передаются только код диагноза и позиции справочника, без идентификаторов пациента и содержания медкарты. Ответ не заполняет назначения.</p>
@endif
@if($aiAttempted)
@if($aiIds===null)<p class="notice">ИИ недоступен или ответ не прошёл проверку. Ниже — исходный справочный список.</p>
@elseif(count($aiIds)===0)<p class="notice">Модель не выделила позиции для просмотра.</p>
@else<p class="notice">Модель выделила позиции для дополнительного просмотра. Это не рекомендации к назначению.</p>@endif
@endif
@forelse($reference['items'] as $drug)<div class="draft-row"><strong>{{ $drug['name'] }}</strong> · {{ $drug['latin_name'] }} @if($aiIds!==null && in_array($drug['id'],$aiIds,true))<span class="meta">· выделено моделью</span>@endif</div>@empty<p>Нет подходящих записей справочника.</p>@endforelse
</section></main></body></html>
