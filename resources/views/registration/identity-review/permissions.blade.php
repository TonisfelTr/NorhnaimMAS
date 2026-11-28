<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Полномочия проверки личности — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / УПРАВЛЕНИЕ ДОСТУПОМ</div>
<h1>Полномочия проверки личности</h1>
<p class="meta">Выдача права для конкретного сотрудника, клиники и категории проверки. Медицинские карты, заявки пациентов и их документы здесь недоступны.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">Проверьте заполнение формы.</div>@endif
<section class="panel"><h2>Проверить полномочие</h2>
<form method="GET" action="{{ route('registration.identity-review-permissions.index') }}">
<label>ID сотрудника <input type="number" min="1" name="subject_id" required value="{{ $scope['subject_id'] ?? '' }}"></label>
<label>ID клиники <input type="number" min="1" name="clinic_id" required value="{{ $scope['clinic_id'] ?? '' }}"></label>
<label>Категория <select name="target"><option value="administration" @selected(($scope['target'] ?? '') === 'administration')>Администрация клиники</option><option value="doctor" @selected(($scope['target'] ?? '') === 'doctor')>Лечащий врач</option></select></label>
<button>Проверить</button></form></section>
@if($scope)
<section class="panel"><h2>Сотрудник №{{ $scope['subject_id'] }} · клиника №{{ $scope['clinic_id'] }}</h2>
<p>Назначение: {{ $scope['active'] ? 'Выдано' : 'Не выдано' }}. Текущие условия допуска: {{ $scope['eligible'] ? 'Выполнены' : 'Не выполнены' }}.</p>
@if($scope['last_event'])<p class="meta">Последнее решение №{{ $scope['version'] }} · сотрудник №{{ $scope['last_event']['actor_id'] }} · {{ $scope['last_event']['occurred_at'] }}</p>@endif
@if($scope['active'] || $scope['eligible'])
<form method="POST" action="{{ route('registration.identity-review-permissions.decide') }}">@csrf
@foreach(['subject_id','clinic_id','target','version'] as $key)<input type="hidden" name="{{ $key }}" value="{{ $scope[$key] }}">@endforeach
<input type="hidden" name="action" value="{{ $scope['active'] ? 'revoke' : 'grant' }}">
@if($scope['active'])
<label>Основание <select name="reason"><option value="withdrawal">Отзыв назначения</option><option value="staff_changed">Изменение полномочий сотрудника</option><option value="security">Безопасность</option></select></label>
@else
<input type="hidden" name="reason" value="appointment"><p class="meta">Назначайте право только сотруднику, официально уполномоченному проверять оригиналы документов.</p>
@endif
<label><input type="checkbox" name="checked" value="1" required> Подтверждаю основание решения и выбранную область полномочий.</label>
<button>{{ $scope['active'] ? 'Отозвать полномочие' : 'Назначить полномочие' }}</button>
</form>@endif
</section>@endif
<footer><a href="{{ route('registration.review.index') }}">К заявкам регистрации</a></footer>
</main></body></html>
