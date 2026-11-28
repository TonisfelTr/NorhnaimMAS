<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Регистрация клиники — Норхнейм</title>
@include('registration.styles')
<style>.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.form-grid label{display:block;font-size:14px}.form-grid input,.form-grid select{display:block;width:100%;margin-top:5px;padding:9px;border:1px solid #c7d3d1;border-radius:7px;font:inherit;background:#fff}.wide{grid-column:1/-1}.form-grid textarea{margin-top:5px}.form-grid small{display:block;color:#617271}@media(max-width:620px){.form-grid{grid-template-columns:1fr}}</style>
</head><body><main class="shell"><div class="brand">НОРХНЕЙМ / РЕГИСТРАЦИЯ</div><h1>Регистрация клиники</h1>
<p class="meta">Заполните сведения о юридическом лице или ИП, лицензии и первой площадке. После проверки управление клиникой будет осуществляться в существующих настройках панели врача.</p>
@if($errors->any())<div class="error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<form method="POST" action="{{ route('organizations.store') }}" enctype="multipart/form-data">@csrf
<section class="panel"><h2>Регистрационные сведения</h2><div class="form-grid">
<label class="wide">Организационно-правовая форма<select name="organization_type" required><option value="legal_entity" @selected(old('organization_type','legal_entity')==='legal_entity')>Юридическое лицо</option><option value="individual_entrepreneur" @selected(old('organization_type')==='individual_entrepreneur')>Индивидуальный предприниматель</option></select></label>
<label class="wide">Полное наименование *<input name="name" required maxlength="500" value="{{ old('name') }}"></label>
<label class="wide">Краткое наименование<input name="short_name" maxlength="255" value="{{ old('short_name') }}"></label>
<label>ИНН *<input name="inn" required inputmode="numeric" maxlength="12" value="{{ old('inn') }}"></label>
<label>ОГРН / ОГРНИП *<input name="ogrn" required inputmode="numeric" maxlength="15" value="{{ old('ogrn') }}"></label>
<label>КПП<input name="kpp" inputmode="numeric" maxlength="9" value="{{ old('kpp') }}"></label>
<label class="wide">Юридический адрес *<textarea name="legal_address" required maxlength="2000">{{ old('legal_address') }}</textarea></label>
<label>Контактный телефон<input name="contact_phone" type="tel" maxlength="50" value="{{ old('contact_phone') }}"></label>
<label>Контактный email<input name="contact_email" type="email" maxlength="255" value="{{ old('contact_email') }}"></label></div></section>
<section class="panel"><h2>Медицинская лицензия</h2><div class="form-grid">
<label>Номер лицензии *<input name="license_number" required maxlength="100" value="{{ old('license_number') }}"></label>
<label>Реестровый номер<input name="license_registry_number" maxlength="100" value="{{ old('license_registry_number') }}"></label>
<label class="wide">Орган, выдавший лицензию *<input name="license_issuer" required maxlength="1000" value="{{ old('license_issuer') }}"></label>
<label>Дата выдачи *<input name="license_issued_at" type="date" required value="{{ old('license_issued_at') }}"></label>
<label>Срок действия (если ограничен)<input name="license_valid_until" type="date" value="{{ old('license_valid_until') }}"></label>
<label class="wide">Адрес по лицензии<textarea name="activity_address" maxlength="2000">{{ old('activity_address') }}</textarea><small>Если совпадает с адресом клиники, можно не заполнять.</small></label>
<label class="wide">Виды медицинской деятельности *<textarea name="activity_types" required maxlength="5000" placeholder="По одному виду деятельности на строку">{{ old('activity_types') }}</textarea></label>
<label class="wide">Документ лицензии *<input name="license_document" type="file" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><small>PDF, JPG или PNG, до 10 МБ. После ошибки файл выбирается повторно.</small></label></div></section>
<section class="panel"><h2>Первая клиника</h2><div class="form-grid">
<label class="wide">Название клиники *<input name="clinic_name" required maxlength="255" value="{{ old('clinic_name') }}"></label>
<label>Город<input name="clinic_city" maxlength="255" value="{{ old('clinic_city') }}"></label>
<label>Телефон клиники<input name="clinic_phone" type="tel" maxlength="50" value="{{ old('clinic_phone') }}"></label>
<label class="wide">Адрес клиники *<textarea name="clinic_address" required maxlength="2000">{{ old('clinic_address') }}</textarea></label>
<label class="wide">Описание<textarea name="clinic_description" maxlength="2000">{{ old('clinic_description') }}</textarea></label></div></section>
<div class="actions"><button type="submit">Отправить на проверку</button><a class="btn" href="{{ route('main.index') }}">На главную</a></div></form>
<footer><a href="{{ route('actions.logout') }}">Выйти из аккаунта</a></footer></main></body></html>
