<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Лабораторный кабинет</title>@include('registration.styles')</head>
<body><main class="shell"><div class="brand">НОРХНЕЙМ / ЛАБОРАТОРИЯ</div><h1>Лабораторные исследования</h1>
<p class="meta">{{ $laboratories->implode(', ') }}</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<section class="panel"><form method="GET" action="{{ route('registration.laboratory.index') }}">
<label>Поиск <input type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="ФИО или № исследования"></label>
<label>Статус <select name="status"><option value="">Все</option>@foreach(['ordered'=>'Назначено','processing'=>'В работе','ready'=>'Готово'] as $k=>$v)<option value="{{ $k }}" @selected(request('status')===$k)>{{ $v }}</option>@endforeach</select></label><button>Найти</button>
</form></section>
@forelse($items as $item)
<section class="panel"><p class="meta">№ {{ $item->id }} · {{ $laboratories[$item->laboratory_id] ?? '' }}</p>
<h2>{{ trim(implode(' ',[$item->patient?->surname,$item->patient?->name,$item->patient?->patronym])) }}</h2>
<p>{{ ['ordered'=>'Назначено','processing'=>'В работе','ready'=>'Готово'][$item->status] ?? $item->status }} · {{ $item->sample_type }}</p>
<a class="btn" href="{{ route('registration.laboratory.edit',$item->id) }}">{{ $item->status==='ready'?'Просмотреть':'Открыть исследование' }}</a></section>
@empty<section class="panel">В назначенных вам лабораториях пока нет исследований.</section>@endforelse
{{ $items->links() }}<footer><a href="{{ route('registration.status') }}">Статус регистрации</a> · <a href="{{ route('actions.logout') }}">Выйти</a></footer></main></body></html>
