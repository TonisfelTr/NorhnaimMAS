<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Площадки организации — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / МЕДИЦИНСКАЯ ОРГАНИЗАЦИЯ</div><h1>Дополнительные площадки</h1>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
<section class="panel"><h2>Заявка на новую амбулаторную площадку</h2><p class="meta">Площадка создаётся только после независимой проверки адреса и видов деятельности по официальным сведениям о лицензии. Укажите точный лицензируемый адрес. Данные и сотрудники действующих клиник не копируются.</p>
@if($licenses->isNotEmpty())<form method="POST" action="{{ route('registration.sites.submit') }}">@csrf
<p><label>Организация и лицензия <select name="license" required><option value="">Выберите</option>@foreach($licenses as $l)<option value="{{ $l->organization_id }}:{{ $l->license_id }}">{{ $l->organization_name }} — {{ $l->license_number }}</option>@endforeach</select></label></p>
<p><label>Название <input name="name" required maxlength="200"></label></p>
<p><label>Город <input name="city" required maxlength="100"></label></p>
<p><label>Адрес медицинской деятельности <input name="address" required maxlength="500" size="45"></label></p>
<p><label>КПП площадки (если есть) <input name="kpp" maxlength="9" pattern="[0-9]{9}"></label></p>
<p><label>Часовой пояс <input name="timezone" required placeholder="Asia/Tomsk" maxlength="100"></label></p>
<label>Виды деятельности (по одному на строку)<textarea name="activity_types" required maxlength="3000"></textarea></label>
<p><label><input type="checkbox" name="checked" value="1" required> Подтверждаю, что адрес и виды деятельности относятся к указанной лицензии. Запрашиваю право администрировать новую площадку.</label></p>
<button>Подать заявку</button></form>@else<p>Нет доступных подтверждённых лицензий.</p>@endif</section>
<section class="panel"><h2>Мои заявки</h2>@forelse($applications as $r)<p><strong>{{ $r->name }}</strong> · {{ $r->organization_name }} · {{ $r->address }} · №{{ $r->id }} · {{ ['pending'=>'На проверке','approved'=>'Одобрена','rejected'=>'Отклонена','withdrawn'=>'Отозвана'][$r->status] ?? 'Недоступна' }} @if($r->clinic_id) · ID площадки {{ $r->clinic_id }} @endif</p>
@if($r->status==='pending')<form method="POST" action="{{ route('registration.sites.withdraw',$r->id) }}">@csrf<button class="reject">Отозвать заявку</button></form>@endif
@empty<p>Заявок пока нет.</p>@endforelse {{ $applications->links() }}</section><footer>@if($generalSettingsClinicId = app(\App\Services\ClinicSettingsEntry::class)->clinicId(auth()->user()))<a href="{{ route('doctors.settings.index', ['clinic_id' => $generalSettingsClinicId]) }}">Настройки клиники</a> · @endif <a href="{{ route('registration.status') }}">Статус регистрации</a></footer></main></body></html>
