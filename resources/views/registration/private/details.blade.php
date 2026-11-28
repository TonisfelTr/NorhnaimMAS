@php($details = \App\Services\PublicRegistrationService::privateFields($application))
<p class="meta">Для самостоятельной медицинской деятельности заполните реквизиты ИП, лицензии и адрес приёма. До подтверждения платформой доступ к врачебным функциям закрыт.</p>
<form method="POST" action="{{ route('registration.private.details') }}" autocomplete="off">@csrf
    <label>ИНН ИП<input name="inn" maxlength="12" inputmode="numeric" required value="{{ $details['inn'] ?? '' }}"></label>
    <label>ОГРНИП<input name="ogrn" maxlength="15" inputmode="numeric" required value="{{ $details['ogrn'] ?? '' }}"></label>
    <label>Номер медицинской лицензии<input name="license_number" maxlength="100" required value="{{ $details['license_number'] ?? '' }}"></label>
    <label>Дата окончания лицензии (оставьте пустым только при отсутствии срока)<input type="date" name="license_valid_until" value="{{ $details['license_valid_until'] ?? '' }}"></label>
    <label>Адрес медицинской деятельности<input name="practice_address" maxlength="500" required value="{{ $details['practice_address'] ?? '' }}"></label>
    <label>Часовой пояс места приёма<select name="practice_timezone" required>
        <option value="">Выберите часовой пояс</option>
        @foreach(\DateTimeZone::listIdentifiers() as $zone)<option value="{{ $zone }}" @selected(($details['practice_timezone'] ?? '') === $zone)>{{ $zone }}</option>@endforeach
    </select></label>
    <button>Сохранить и отправить на проверку</button>
</form>
