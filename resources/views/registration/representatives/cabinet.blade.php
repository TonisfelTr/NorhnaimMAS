@extends('registration.identity-review.layout')
@section('title','Кабинет ребёнка')
@section('content')
<div class="row"><h1>Кабинет ребёнка</h1><a class="btn secondary" href="{{ route('patients.representatives.index') }}">К моим подтверждениям</a></div>
<section class="panel"><h2>{{ $summary['child_name'] }}</h2>
<div class="grid"><div><strong>Дата рождения</strong><p>{{ $summary['birth_at'] }}</p></div><div><strong>Клиника</strong><p>{{ $summary['clinic_name'] }}</p></div></div>
<p class="muted">Подтверждение №{{ $summary['account_id'] }} · Действует не позднее {{ $summary['valid_until'] }} при сохранении условий проверки.</p>
<p class="alert">Это ограниченный кабинет представителя. Медицинская карта, диагнозы, анализы, посещения, рецепты и запись на приём пока недоступны. Собственный кабинет пациента не переключается. Открытие страницы зарегистрировано в журнале доступа.</p>
<form method="POST" action="{{ route('patients.representatives.cabinet') }}">@csrf<input type="hidden" name="account_id" value="{{ $summary['account_id'] }}"><div class="actions"><button class="secondary">Проверить и обновить сведения</button></div></form>
</section>
@endsection
