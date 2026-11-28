<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Контрольный лист — не рецепт</title>
<style>
@page{size:A4;margin:14mm}*{box-sizing:border-box}body{margin:0;background:#edf1f0;color:#172724;font:15px/1.45 Arial,sans-serif}.sheet{max-width:820px;margin:20px auto;padding:30px;background:#fff;border:1px solid #ccd6d4}.tools{max-width:820px;margin:16px auto;display:flex;flex-wrap:wrap;gap:12px;align-items:center;padding:0 12px}.tools button{background:#244f48;color:white;padding:10px 18px;border:0;border-radius:6px;font:inherit;cursor:pointer}.tools a{color:#244f48}.notice{border:2px solid #851d1d;color:#851d1d;font-weight:bold;padding:10px;text-align:center}.muted{color:#475a56;font-size:13px}h1{font-size:24px;margin:12px 0}h2{font-size:17px;margin:18px 0 8px;border-bottom:1px solid #c5cfcd;padding-bottom:6px}dl{display:grid;grid-template-columns:34% 1fr;gap:7px 12px;margin:0}dt{color:#42544f}dd{margin:0;white-space:pre-wrap;overflow-wrap:anywhere}ul{margin:8px 0;padding-left:22px}.section{break-inside:auto}.foot{font-size:13px;margin-top:18px}.warn{border-left:3px solid #851d1d;padding-left:10px}li{margin-bottom:4px}@media(max-width:600px){.sheet{margin:0;padding:16px}dl{grid-template-columns:1fr;gap:2px}dd{margin-bottom:8px}}@media print{body{background:#fff;color:#000;font-size:11pt}.tools{display:none!important}.sheet{margin:0;border:0;padding:0;max-width:none}.notice{color:#000;border-color:#000}h2{break-after:avoid}dt{break-after:avoid}dd,li{break-inside:avoid}a{color:inherit}.muted{color:#333}}
</style></head><body>
<div class="tools"><a href="{{ route('registration.clinical.prescription-drafts.index',$args) }}">← К актуальным черновикам</a><button type="button" onclick="window.print()">Печать контрольного листа</button></div>
<main class="sheet">
<div class="notice">НЕ РЕЦЕПТ. НЕ ДЛЯ ПРЕДЪЯВЛЕНИЯ В АПТЕКЕ.</div>
<h1>Контрольный лист назначения</h1>
<p class="muted">Внутренняя сверка перед оформлением документа · лист № {{ $previewId }} · редакция {{ $sheet['revision'] }}. Подтверждение не является электронной подписью или фактом выдачи.</p>
<p class="muted">Сформирован: {{ $sheet['generated_at'] }} · Подтверждение назначения: {{ $sheet['confirmed_at'] }}. При изменении исходных данных сформируйте новый лист.</p>
<section class="section"><h2>Пациент и врач</h2><dl>
<dt>Пациент</dt><dd>{{ $sheet['patient_name'] ?: 'Не указано' }}</dd>
<dt>Дата рождения</dt><dd>{{ $sheet['birth_date'] ?: 'Не указана' }}</dd>
<dt>Врач</dt><dd>{{ $sheet['doctor_name'] ?: 'Не указан' }}</dd>
<dt>Рабочий контекст</dt><dd>{{ $sheet['context_label'] }}</dd>
<dt>Номер приёма</dt><dd>{{ $sheet['record_id'] }}</dd>
<dt>Номер подтверждения</dt><dd>{{ $sheet['review_id'] }}</dd>
</dl></section>
<section class="section"><h2>Сохранённое назначение</h2><dl>
<dt>Препарат</dt><dd>{{ $sheet['drug_name'] ?: 'Не указан' }}</dd>
<dt>МНН из назначения</dt><dd>{{ $sheet['generic_name'] ?: 'Не указано' }}</dd>
<dt>Текущая запись справочника</dt><dd>{{ $sheet['catalog_name'] }} · {{ $sheet['catalog_generic_name'] }}</dd>
<dt>Лекарственная форма</dt><dd>{{ $sheet['drug_form'] }}</dd>
<dt>Доза по назначению</dt><dd>{{ $sheet['dosage'] }} {{ $sheet['dosage_unit'] ?: '[единица дозы не указана]' }}</dd>
<dt>Общее количество</dt><dd>{{ $sheet['quantity'] }} {{ $sheet['quantity_unit'] }}</dd>
<dt>Схема приёма</dt><dd>{{ $sheet['schedule'] }}</dd>
<dt>Инструкция врача</dt><dd>{{ $sheet['doctor_instructions'] }}</dd>
<dt>Период назначения</dt><dd>{{ $sheet['starts_on'] }} — {{ $sheet['ends_on'] ?: 'не указан' }}</dd>
</dl></section>
<section class="section"><h2>Текущие регистрационные реквизиты</h2>
<p class="muted">Реквизиты из действующего рабочего контекста на момент формирования. Не входят в прежнее подтверждение содержимого назначения. Сверить отдельно с официальными сведениями.</p>
<dl>
@foreach(['organization_name'=>'Организация / ИП','clinic_name'=>'Подразделение','clinic_address'=>'Адрес подразделения','legal_address'=>'Юридический адрес','activity_address'=>'Адрес места деятельности по записи о лицензии','contact_phone'=>'Контактный телефон','license_number'=>'Номер лицензии','issuer'=>'Выдавший орган','issued_at'=>'Дата выдачи','valid_until'=>'Срок действия'] as $key=>$label)
@if(!in_array($key,['clinic_name','clinic_address'],true) || $sheet['clinic_id']!==0)
<dt>{{ $label }}</dt><dd>{{ trim((string)($sheet['identity'][$key] ?? '')) !== '' ? $sheet['identity'][$key] : 'Не указано' }}</dd>
@endif
@endforeach
</dl></section>
<section class="section"><h2>Перед оформлением официального рецепта</h2>
@if(count($sheet['missing']))<div class="warn"><strong>Не заполнены или не подтверждены в исходных полях:</strong><ul>@foreach($sheet['missing'] as $field)<li>{{ $field }}</li>@endforeach</ul></div>
@else<p>Основные отображаемые поля заполнены; это не проверка полноты или законности рецепта.</p>@endif
<ul><li>Сверить категорию отпуска и допустимую форму бланка по действующим официальным сведениям. Признак strict=false недостаточен.</li><li>Проверить сведения об организации, лицензии, специальности и полномочиях врача.</li><li>Уточнить лекарственную форму, содержание действующего вещества в единице отпуска, единицы и количество, способ применения и срок действия рецепта. Доза назначения и сила лекарственной формы не взаимозаменяемы.</li><li>Самостоятельно проверить показания, противопоказания, взаимодействия, ограничения и актуальность клинических данных.</li><li>Оформить на надлежащем бланке и подписать в установленном порядке вне этого листа.</li></ul>
</section><p class="foot notice">КОНТРОЛЬНЫЙ ЛИСТ. НЕ ЯВЛЯЕТСЯ РЕЦЕПТОМ.</p>
</main>
@if($paper !== null)
<section class="sheet tools" style="display:block">
<h2>Учёт уже выданного бумажного рецепта</h2>
<p>Заполните сведения для подготовки бумажного бланка или учёта уже выданного рецепта. Факт выдачи подтверждайте только после личной подписи, заверения печатью и передачи пациенту. Это не электронная подпись.</p>
@if($paper['existing'])
<a href="{{ route('registration.clinical.prescription-drafts.paper-issue.show',$args+['assignment'=>$sheet['assignment_id']]) }}">Открыть запись о выдаче № {{ $paper['existing'] }}</a>
@elseif(count($paper['missing']))
<p>Учёт недоступен: @foreach($paper['missing'] as $field) {{ $field }}; @endforeach</p>
@else
<form method="POST" action="{{ route('registration.clinical.prescription-drafts.paper-issue.store',$args+['assignment'=>$sheet['assignment_id']]) }}">@csrf
<input type="hidden" name="snapshot_token" value="{{ $paper['review_token'] }}"><input type="hidden" name="paper_token" value="{{ $paper['token'] }}">
<p><label>Форма бумажного рецепта <select name="form" required><option value="">Выберите</option><option value="107-1/у">107-1/у</option></select></label></p>
<p><label>Дата выдачи <input name="issued_on" type="date" required min="{{ $paper['day'] }}" max="{{ $paper['day'] }}" value="{{ $paper['day'] }}"></label> · <label>Срок действия <select name="validity_days" required><option value="">Выберите</option><option value="60">60 дней</option></select></label></p>
<p><label>Дозировка лекарственной формы для бумажного рецепта (не доза приёма)<br><input name="dispensing_strength" maxlength="200" required style="width:100%"></label></p>
<p><label>Способ применения на бумажном рецепте<br><textarea name="paper_use" maxlength="1500" required rows="3" style="width:100%"></textarea></label></p>
<p><label>Реквизиты официального источника, по которому проверены форма и категория отпуска<br><input name="official_reference" maxlength="300" required style="width:100%"></label></p>
<p><label><input type="checkbox" name="confirmed_ordinary_form" value="1" required> Лично сверил актуальные официальные сведения для этого препарата и формы выпуска. Это обычный рецепт 107-1/у для взрослого на 60 дней, без ПКУ, наркотических/психотропных средств, требующих специальных бланков, льготного отпуска и решения врачебной комиссии.</label></p>
<p><label><input type="checkbox" name="confirmed_identity_and_content" value="1" required> Сверил данные, реквизиты, полномочия, клинические ограничения, форму, дозировку, количество, способ применения и содержание с подтверждённым назначением; перед выдачей сверю окончательный бланк.</label></p>
@if($paper['prepare_enabled'])
<p><label>Код ОКУД (если проверен) <input name="okud" inputmode="numeric" maxlength="7"></label> · <label>Код ОКПО (если проверен) <input name="okpo" inputmode="numeric" maxlength="10"></label></p>
<p>Если рецепт ещё не оформлен, заполните сведения выше и подготовьте бланк. Последнее подтверждение факта выдачи для этого действия не требуется.</p>
<button type="submit" formnovalidate formaction="{{ route('registration.clinical.prescription-drafts.paper-form',$args+['assignment'=>$sheet['assignment_id']]) }}">Подготовить бланк 107-1/у</button>
<hr>
@endif
<p><label><input type="checkbox" name="confirmed_signed_and_handed_over" value="1" required> Я лично оформил, подписал, заверил печатью и выдал этот бумажный рецепт сегодня. Вношу запись о факте выдачи.</label></p>
<button type="submit">Учесть выданный рецепт</button>
</form>
@endif
</section>@endif
</body></html>
