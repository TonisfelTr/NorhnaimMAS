<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>История дистанционных сеансов — Норхнейм</title>@include('registration.styles')</head><body><main class="shell"><div class="brand">НОРХНЕЙМ / ЧАСТНАЯ ПРАКТИКА</div><h1>История дистанционных сеансов</h1><p><a href="{{ route('registration.private.index') }}">← Частная практика</a></p><section class="panel">
<p class="meta">Только ваши подготовленные сеансы с актуальными полномочиями. Недоступные записи скрываются.</p>
@forelse($items as $item)
<p><strong>{{ $item['patientName'] }}</strong><br>{{ \Illuminate\Support\Carbon::createFromTimestamp($item['start'],$item['timezone'])->format('d.m.Y H:i') }} ({{ $item['timezone'] }})<br><a href="{{ route('registration.private.protocol.show',$item['recordId']) }}">{{ $item['saved'] ? 'Просмотреть протокол' : 'Открыть протокол' }}</a></p>
@empty<p>На этой странице нет доступных сеансов.</p>@endforelse
{{ $pagination->links() }}</section></main></body></html>
