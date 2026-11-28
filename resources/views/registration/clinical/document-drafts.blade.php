<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Черновики документов — Норхнейм</title>@include('registration.styles')
<style>.draft-text{width:100%;min-height:420px;white-space:pre-wrap;overflow-wrap:anywhere}.source-text{white-space:pre-wrap;overflow-wrap:anywhere}.draft-options label{display:block;margin:10px 0}.draft-nav a{display:inline-block;margin:0 12px 8px 0}.draft-nav [aria-current]{font-weight:700}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Черновики медицинских документов</h1>
@php($args=['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id])
@if($legacyPreview ?? false)
<p><a href="{{ route('doctors.patients.medical_card',['patient'=>$patient->id,'tab'=>'visits','visit_open'=>$record->id]) }}">← К протоколу приёма</a></p>
<p class="meta">Режим существующего кабинета: черновик собственного приёма без обращения к ИИ.</p>
@else
<p><a href="{{ route('registration.clinical.encounters.edit',$args) }}">← К протоколу приёма</a></p>
@endif
<div class="notice"><strong>Черновик, не подписан.</strong> Не является выданным медицинским документом. Сведения относятся только к одному сохранённому приёму; полная медицинская карта, другие приёмы, назначения и результаты анализов не включаются. Не заменяет проверку врачом и оформление обязательных реквизитов.</div>
<section class="panel"><nav class="draft-nav" aria-label="Вид черновика">@foreach($kinds as $kind=>$title)<a href="{{ ($legacyPreview ?? false) ? route('registration.legacy-document-drafts.index',['patient'=>$patient->id,'record'=>$record->id,'kind'=>$kind]) : route('registration.clinical.document-drafts.index',$args+['kind'=>$kind]) }}" @if($draft['kind']===$kind) aria-current="page" @endif>{{ $title }}</a>@endforeach</nav>
<h2>{{ $kinds[$draft['kind']] }}</h2><p class="meta">Текст сформирован из сохранённых полей протокола, без новых клинических выводов. Для ручной проверки и копирования врачом.</p><textarea class="draft-text" readonly aria-label="Текст неподписанного черновика">{{ $text }}</textarea></section>
@if($aiAttempted)<section class="panel"><h2>Фрагменты для дополнительной проверки</h2><p class="meta">Не являются новым заключением, рекомендацией или полным резюме. Полный черновик выше не изменён.</p>
@if($highlights === null)<p>Модель недоступна или вернула непроверяемый ответ. Используйте полный исходный текст.</p>@else @foreach($highlights as $fragment)<h3>{{ $fragment['label'] }}</h3><div class="source-text">{{ $fragment['text'] }}</div>@endforeach @endif</section>@endif
@if(!($legacyPreview ?? false) && config('registered_clinical.document_drafts_ai_enabled') === true && $selectable !== [])
<section class="panel"><h2>Локальный ИИ: выделение исходных фрагментов</h2><p>Модели передаются только выбранные ниже разделы. Свободный медицинский текст может содержать персональные данные, даже если ФИО и идентификаторы не добавляются отдельно. Используйте только проверенный локальный сервер без облачных моделей, внешних прокси и передачи медицинского текста сторонним сервисам.</p>
<form method="POST" action="{{ route('registration.clinical.document-drafts.ai',$args) }}" class="draft-options">@csrf
<input type="hidden" name="kind" value="{{ $draft['kind'] }}"><input type="hidden" name="snapshot_token" value="{{ $snapshotToken }}">
@foreach($selectable as $key=>$section)<label><input type="checkbox" name="selected[]" value="{{ $key }}"> {{ $section['label'] }}</label><details><summary>Посмотреть передаваемый текст</summary><div class="source-text">{{ $section['text'] }}</div></details>@endforeach
<label><input type="checkbox" name="review_confirmed" value="1" required> Я проверил выбранные разделы и разрешаю их обработку на проверенном локальном сервере.</label><button type="submit">Предложить фрагменты для проверки</button></form><p class="meta">ИИ выбирает только идентификаторы полных исходных абзацев. Новые медицинские формулировки, диагнозы и назначения не генерируются. Ответ не сохраняется в карте.</p></section>@endif
</main></body></html>
