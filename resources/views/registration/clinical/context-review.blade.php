<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Клинический контекст — Норхнейм</title>@include('registration.styles')
<style>.evidence-table{width:100%;border-collapse:collapse;overflow-wrap:anywhere}.evidence-table td,.evidence-table th{text-align:left;padding:8px;border-bottom:1px solid #dbe3e2}.evidence-scroll{overflow:auto}</style></head>
<body><main class="shell"><div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Клинический контекст приёма</h1>
@php($args=['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id])
<p><a href="{{ route('registration.clinical.encounters.edit',$args) }}">← Протокол приёма</a></p>
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2><p>Приём № {{ $record->id }}</p><p>Диагноз протокола: {{ $snapshot['diagnosis_code'] ?: 'Не указан' }} {{ $snapshot['diagnosis_title'] }}</p>
<p class="notice"><strong>Клинические данные неполны.</strong> Отображаются только собственные записи с подтверждённым происхождением и связью с состоявшимся приёмом в выбранном контексте. Пустой список не означает отсутствия заболеваний, аллергий, лекарств или противопоказаний. Сведения не оцениваются автоматически и не являются назначением.</p></section>
<section class="panel"><h2>Активные состояния</h2>
@forelse($snapshot['conditions'] as $item)<p>{{ $item['name'] }} · {{ $item['started_at'] ?: 'Дата начала не указана' }}</p>@empty<p class="meta">Нет доступных подтверждённых записей.</p>@endforelse
@if($snapshot['truncated']['conditions'])<p class="notice">Показаны только 50 записей; список неполный.</p>@endif</section>
<section class="panel"><h2>Действующие назначения</h2>
@forelse($snapshot['medications'] as $item)<p><strong>{{ $item['drug_name_snapshot'] }}</strong> — {{ $item['dosage'] }} {{ $item['dosage_unit'] }}; {{ $item['schedule'] }} ({{ $item['starts_on'] }} — {{ $item['ends_on'] ?: 'не указано' }})</p>@empty<p class="meta">Нет доступных подтверждённых записей.</p>@endforelse
@if($snapshot['truncated']['medications'])<p class="notice">Показаны только 50 записей; список неполный.</p>@endif</section>
<section class="panel"><h2>Готовые лабораторные результаты</h2><p class="meta">Значения показаны без автоматической клинической интерпретации и без расчёта референсных интервалов.</p>
<div class="evidence-scroll"><table class="evidence-table"><thead><tr><th>Дата</th><th>Материал</th><th>Показатель</th><th>Значение</th></tr></thead><tbody>
@forelse($snapshot['labs'] as $item)<tr><td>{{ $item['research_date'] }}</td><td>{{ $item['sample_type'] }}</td><td>{{ $item['name'] }}</td><td>{{ $item['value'] }} {{ $item['unit'] }}</td></tr>@empty<tr><td colspan="4">Нет доступных подтверждённых результатов.</td></tr>@endforelse</tbody></table></div>
@if($snapshot['truncated']['labs'])<p class="notice">Показаны только 50 результатов; список неполный.</p>@endif</section>
@if($medicationReference !== null)
<section class="panel"><h2>Проверка выбранного препарата</h2>
<p class="notice">Не является подбором лечения, оценкой его безопасности или рецептом. Список содержит позиции справочника по точному коду диагноза; сверяйте актуальную инструкцию. Препарат выбирает врач. Отсутствие совпадений не означает отсутствия противопоказаний или взаимодействий.</p>
@if($medicationReference['truncated'])<p class="meta">Показаны первые 12 позиций справочника по алфавиту, а не по клинической пригодности.</p>@endif
@if(count($medicationReference['items']) > 0)
<form method="POST" action="{{ route('registration.clinical.context-review.medication',$args) }}">@csrf
<label for="review-drug">Препарат из справочника</label>
<select id="review-drug" name="drug_id" required><option value="">Выберите препарат</option>
@foreach($medicationReference['items'] as $drug)<option value="{{ $drug['id'] }}" @selected(($medicationAssessment['drug']['id'] ?? null)===$drug['id'])>{{ $drug['name'] }} ({{ $drug['latin_name'] }})</option>@endforeach</select>
<button type="submit">Проверить по доступным сведениям</button>
@if(config('registered_clinical.medication_review_ai_enabled') === true)
<label><input type="checkbox" name="medication_review_confirmed" value="1"> Разрешаю локальной модели получить только логические признаки наличия записей и совпадений (без названий препаратов, диагнозов, идентификаторов, результатов и текста).</label>
<button type="submit" formaction="{{ route('registration.clinical.context-review.medication-ai',$args) }}">Проверить и упорядочить чек-лист с ИИ</button>
@endif</form>
@else<p class="meta">Нет доступных позиций по точному коду диагноза. Это не означает отсутствия вариантов лечения.</p>@endif
@if($medicationAssessment !== null)
<h3>{{ $medicationAssessment['drug']['name'] }} — результаты сверки</h3>
@if($medicationAssessment['truncated'])<p class="notice">Часть данных не отображена из-за ограничения объёма; необходимо проверить полный источник.</p>@endif
<h4>Совпадения с правилами справочника</h4>
@if(!$medicationAssessment['has_warning_rules'])<p class="notice">Для препарата нет активных предупреждающих правил в таблице drug_conditions_rules. Это пробел справочника.</p>@endif
@forelse($medicationAssessment['rules'] as $rule)
<p><strong>{{ $rule['name'] }}</strong> — {{ ['contraindicated'=>'Противопоказание','avoid'=>'Избегать','caution'=>'Осторожность','monitor'=>'Мониторинг'][$rule['rule_type']] ?? $rule['rule_type'] }}. Уровень из справочника: {{ $rule['risk_level'] ?: 'не указан' }}. Источник: {{ $rule['source'] ?: 'не указан' }}. {{ $rule['comment'] }}</p>
@empty<p class="meta">Совпадений с доступными состояниями не найдено. Безопасность не установлена.</p>@endforelse
<h4>Противопоказания из справочника</h4>
@forelse($medicationAssessment['contraindications'] as $contra)<p><strong>{{ $contra['name'] }}</strong> — {{ (string)$contra['type']==='1'?'Абсолютное':((string)$contra['type']==='2'?'Относительное':'Тип не определён') }}. @if($contra['name_match'])<strong>Совпадение названия с доступным состоянием; требует проверки.</strong> @endif{{ $contra['description'] }}</p>
@empty<p class="notice">Сведения о противопоказаниях в справочнике не найдены.</p>@endforelse
<h4>Повтор действующего назначения</h4>
@forelse($medicationAssessment['same_drug'] as $item)<p><strong>Совпадение идентификатора препарата:</strong> {{ $item['drug_name_snapshot'] }} — {{ $item['dosage'] }} {{ $item['dosage_unit'] }}; {{ $item['schedule'] }}.</p>
@empty<p class="meta">Совпадение идентификатора в доступных действующих назначениях не найдено.</p>@endforelse
@if($medicationAssessment['flags']['unidentified_active_medication'])<p class="notice">Есть активные назначения без идентификатора справочника; совпадения по ним не проверены.</p>@endif
<p class="notice">Возрастные ограничения, аллергии, беременность, лактация, дозы, функции органов и лекарственные взаимодействия автоматически не оцениваются. Обязательно проверьте их отдельно.</p>
@endif</section>
@endif
<section class="panel"><h2>Чек-лист врача</h2><p class="meta">Все пункты обязательны для рассмотрения. Локальная модель может изменить только порядок, не результат проверки.</p>
@if($aiAttempted)<p class="notice">{{ $aiAccepted ? 'Порядок списка изменён локальной моделью. Все пункты сохранены.' : 'Ответ модели недоступен, отклонён или контекст изменился. Показан исходный список.' }}</p>@endif
<ol>@foreach($order as $id)<li>{{ $checks[$id] }}</li>@endforeach</ol>
@if(config('registered_clinical.context_review_ai_enabled') === true)
<form method="POST" action="{{ route('registration.clinical.context-review.ai',$args) }}">@csrf
<label><input type="checkbox" name="review_confirmed" value="1" required> Разрешаю передать локальной модели только признаки наличия разделов (без идентификаторов, текста, диагнозов и значений).</label>
<button type="submit">Упорядочить чек-лист локальной моделью</button></form>
@endif</section></main></body></html>
