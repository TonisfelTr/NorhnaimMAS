<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Исследование № {{ $item->id }}</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / ЛАБОРАТОРИЯ</div><h1>Исследование № {{ $item->id }}</h1>
<section class="panel"><h2>{{ trim(implode(' ',[$item->patient?->surname,$item->patient?->name,$item->patient?->patronym])) }}</h2><p>{{ $item->sample_type }}</p>
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
@php($editable = in_array($item->status,['ordered','processing'],true))
<form method="POST" action="{{ route('registration.laboratory.update',$item->id) }}">@csrf @method('PUT')
@foreach($ids as $id)<p><label>{{ $params->get($id)?->name ?? ('Показатель № '.$id) }} · {{ $params->get($id)?->unit ?? '' }}<br><input style="width:100%;padding:8px" name="results[{{ $id }}]" value="{{ $values[$id] ?? '' }}" maxlength="255" @disabled(!$editable)></label></p>@endforeach
@if($editable && $ids->isNotEmpty())<div class="actions"><button name="action" value="draft">Сохранить черновик</button><button name="action" value="ready">Передать врачу</button></div>@endif
</form></section><footer><a href="{{ route('registration.laboratory.index') }}">К исследованиям</a></footer></main></body></html>
