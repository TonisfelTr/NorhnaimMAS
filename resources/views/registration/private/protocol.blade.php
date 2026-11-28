<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Дистанционный протокол — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЧАСТНАЯ ПРАКТИКА</div><h1>Дистанционный протокол (пилот)</h1>
<p><a href="{{ route('registration.private.protocol.index') }}">← История дистанционных сеансов</a></p>
<section class="panel"><h2>{{ $patientName }}</h2><p>Приём: {{ \Illuminate\Support\Carbon::createFromTimestamp($start,$timezone)->format('d.m.Y H:i') }} ({{ $timezone }})</p>
<p class="notice">Технический пилот. Запись исхода не является электронной подписью, подтверждением факта подключения или официальным медицинским документом. Не использовать в реальном лечении до допуска к эксплуатации.</p>
@if($errors->any())<p class="error">{{ $errors->first() }}</p>@endif
@if($saved)
<h2>{{ $saved['outcome']==='completed' ? 'Консультация состоялась (отметка врача)' : 'Консультация не состоялась' }}</h2>
<p>Зафиксировано: {{ \Illuminate\Support\Carbon::parse($saved['recorded_at'])->setTimezone($timezone)->format('d.m.Y H:i') }}.</p>
@foreach(['complaints'=>'Жалобы','consultation_summary'=>'Сведения и результаты консультации','recommendations'=>'Рекомендации врача','noncompletion_reason'=>'Причина несостоявшейся консультации'] as $key=>$label)
@if(filled($saved['fields'][$key] ?? null))<h3>{{ $label }}</h3><p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $saved['fields'][$key] }}</p>@endif
@endforeach
<p>Редактирование зафиксированного протокола недоступно. Новые подключения к сеансу запрещены.</p>
@elseif($canWrite)
<p>Заполните только одну из двух форм. При сохранении исход фиксируется окончательно для этого пилотного сеанса.</p>
<form method="POST" action="{{ route('registration.private.protocol.store',$recordId) }}" autocomplete="off">@csrf
<input type="hidden" name="outcome" value="completed"><h3>Консультация состоялась</h3>
<label>Жалобы<textarea name="complaints" rows="3" maxlength="10000"></textarea></label>
<label>Сведения и результаты консультации<textarea name="consultation_summary" rows="6" maxlength="15000" required></textarea></label>
<label>Рекомендации врача<textarea name="recommendations" rows="4" maxlength="10000"></textarea></label>
<label><input type="checkbox" name="identity_confirmed" value="1" required> Личность пациента проверена мной.</label>
<label><input type="checkbox" name="consent_confirmed" value="1" required> Я проверил наличие необходимых согласий пациента.</label>
<label><input type="checkbox" name="attested" value="1" required> Я лично подтверждаю указанный исход и содержание записи.</label>
<button>Зафиксировать протокол</button></form>
<hr><form method="POST" action="{{ route('registration.private.protocol.store',$recordId) }}" autocomplete="off">@csrf
<input type="hidden" name="outcome" value="not_held"><h3>Консультация не состоялась</h3>
<label>Причина<textarea name="noncompletion_reason" rows="3" maxlength="1000" required></textarea></label>
<label><input type="checkbox" name="attested" value="1" required> Я лично подтверждаю, что консультация не состоялась.</label>
<button>Зафиксировать исход</button></form>
@else<p>Сохранение протокола пока недоступно.</p>@endif
</section></main></body></html>
