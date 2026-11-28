<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Результаты исследования — Норхнейм</title>@include('registration.styles')<style>table{width:100%;text-align:left;border-collapse:collapse}td,th{padding:9px;border-bottom:1px solid #dbe3e2;overflow-wrap:anywhere}.scroll{overflow-x:auto}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Результаты лабораторного исследования</h1>
<p><a href="{{ route('registration.clinical.card',['clinic'=>$clinicId,'patient'=>$patient->id,'tab'=>'laboratory']) }}">← К исследованиям</a></p>
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2><p>Исследование № {{ $item->id }} · {{ $item->sample_type }}</p><p>Дата исследования: {{ $item->research_date ?? 'Не указана' }}</p>
<div class="scroll"><table><thead><tr><th>Показатель</th><th>Результат</th><th>Единицы</th></tr></thead><tbody>
@forelse($rows as $row)<tr><td>{{ $row->name ?? ('Показатель № '.$row->lab_parameter_id) }}</td><td>{{ $row->value }}</td><td>{{ $row->unit ?? '—' }}</td></tr>@empty<tr><td colspan="3">Нет доступных результатов.</td></tr>@endforelse
</tbody></table></div>{{ $rows->links() }}<p class="meta">Исходные значения, без автоматической интерпретации. Референсные интервалы пока не подключены.</p></section>
</main></body></html>
