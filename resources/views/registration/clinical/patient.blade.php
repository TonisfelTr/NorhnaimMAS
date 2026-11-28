<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Приёмы пациента — Норхнейм</title>@include('registration.styles')
<style>.clinical-table{width:100%;border-collapse:collapse;text-align:left}.clinical-table td,.clinical-table th{padding:10px 6px;border-bottom:1px solid #dbe3e2}.clinical-scroll{overflow-x:auto}</style></head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / {{ $label }}</div><h1>Приёмы пациента</h1>
<p><a href="{{ $clinicId === 0 ? route('registration.private.index') : route('registration.doctor.index',['clinic_id'=>$clinicId]) }}">← К рабочему месту</a></p>
<section class="panel"><h2>{{ trim($patient->surname.' '.$patient->name.' '.$patient->patronym) }}</h2><p>Дата рождения: {{ $patient->birth_at ?: '—' }}</p></section>
<section class="panel"><h2>Мои очные приёмы</h2><p class="meta">Показаны только неотменённые записи к вам в выбранном контексте. Часовой пояс: {{ $timezone }}.</p>
<div class="clinical-scroll"><table class="clinical-table"><thead><tr><th>Дата и время</th><th>Действие</th></tr></thead><tbody>
@forelse($records as $record)
@php($date=\App\Support\ClinicAppointmentTime::displayDate($record,$timezone))
<tr><td>{{ $date?->format('d.m.Y H:i') ?? 'Не определено' }}</td><td>
@if($access->canEdit($record))<a href="{{ route('registration.clinical.encounters.edit',['clinic'=>$clinicId,'patient'=>$patient->id,'record'=>$record->id]) }}">Открыть протокол</a>
@else<span class="meta">Приём ещё не начался или время не подтверждено</span>@endif</td></tr>
@empty<tr><td colspan="2">Нет доступных очных приёмов.</td></tr>@endforelse
</tbody></table></div>{{ $records->links() }}</section>
<section class="panel"><h2>Медицинская карта</h2><p class="meta">Только документы с подтверждённым происхождением из вашего рабочего контекста.</p><a class="btn" href="{{ route('registration.clinical.card',['clinic'=>$clinicId,'patient'=>$patient->id]) }}">Открыть медицинскую карту</a></section>
</main></body></html>
