<div class="nr-registration" data-registration-fields data-options-url="{{ route('registration.options') }}">
    <aside class="nr-rail" aria-label="Этапы регистрации">
        <div class="nr-rail-inner">
            <p class="nr-rail-kicker">Регистрация</p>
            <h2 class="nr-rail-title">Создание аккаунта</h2>
            <ol class="nr-progress" aria-label="Шаги регистрации" hidden>
                <li data-reg-progress="role"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Тип регистрации</span></li>
                <li data-reg-progress="personal"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Личные данные</span></li>
                <li data-reg-progress="professional"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Квалификация</span></li>
                <li data-reg-progress="practice"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Частная практика</span></li>
                <li data-reg-progress="work"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Место работы</span></li>
                <li data-reg-progress="account"><span class="nr-progress-dot" aria-hidden="true"></span><span class="nr-progress-label">Данные для входа</span></li>
            </ol>
            <p class="nr-mobile-progress" data-reg-counter aria-live="polite" aria-atomic="true"></p>
        </div>
    </aside>
    <div class="nr-content">
        <fieldset class="nr-section nr-role-picker" data-reg-step="role">
            <legend class="nr-step-title" tabindex="-1">Как вы регистрируетесь?</legend>
            <div class="nr-roles">
                @foreach(\App\Services\PublicRegistrationService::TYPES as $value => $label)
                    <label class="nr-role">
                        <input type="radio" name="request_type" value="{{ $value }}" @checked($registrationType === $value) required
                               @error('request_type') aria-invalid="true" aria-describedby="reg-role-error" @enderror>
                        <span class="nr-role-face">
                            <span class="nr-role-icon">@include('registration.role-icon', ['value' => $value])</span>
                            <span class="nr-role-copy">
                                <strong>{{ $label }}</strong>
                                <small>{{ [
                                    'patient' => 'Запись на приём',
                                    'doctor' => 'Работа в команде клиники',
                                    'private_doctor' => 'Самостоятельная практика',
                                    'clinic' => 'Регистрация организации',
                                    'laborant' => 'Лабораторные исследования',
                                    'registrar' => 'Запись и расписание',
                                ][$value] ?? '' }}</small>
                            </span>
                            <span class="nr-selected-mark" aria-hidden="true"></span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('request_type')<small class="nr-error" id="reg-role-error">{{ $message }}</small>@enderror
            <p class="nr-role-note" data-registration-description aria-live="polite"></p>
        </fieldset>

        <fieldset data-reg-step="personal" class="nr-section" data-registration-for="doctor private_doctor clinic laborant registrar"
                  @if($registrationType === 'patient') hidden disabled @endif>
            <legend class="nr-step-title" tabindex="-1">Личные данные</legend>
            <div class="nr-grid">
                @include('registration.modal-input', ['id'=>'reg-surname', 'name'=>'surname', 'label'=>'Фамилия', 'autocomplete'=>'family-name', 'maxLength'=>100])
                @include('registration.modal-input', ['id'=>'reg-name', 'name'=>'name', 'label'=>'Имя', 'autocomplete'=>'given-name', 'maxLength'=>100])
                @include('registration.modal-input', ['id'=>'reg-patronym', 'name'=>'patronym', 'label'=>'Отчество (при наличии)', 'autocomplete'=>'additional-name', 'maxLength'=>100, 'required'=>false])
                @include('registration.modal-input', ['id'=>'reg-phone', 'name'=>'phone', 'label'=>'Телефон', 'type'=>'tel', 'autocomplete'=>'tel', 'maxLength'=>50, 'placeholder'=>'+7'])
            </div>
        </fieldset>

        <fieldset data-reg-step="professional" class="nr-section" data-registration-for="doctor private_doctor laborant"
                  @if(!in_array($registrationType, ['doctor','private_doctor','laborant'], true)) hidden disabled @endif>
            <legend class="nr-step-title" tabindex="-1">Профессиональные данные</legend>
            @include('registration.modal-input', ['id'=>'reg-profession', 'name'=>'profession', 'label'=>'Специальность или должность', 'maxLength'=>255])
            <fieldset class="nr-credentials" data-registration-for="doctor private_doctor"
                      @if(!in_array($registrationType, ['doctor','private_doctor'], true)) hidden disabled @endif>
                <legend class="visually-hidden">Квалификация врача</legend>
                <div class="nr-grid">
                    @include('registration.modal-input', ['id'=>'reg-birth', 'name'=>'birth_at', 'label'=>'Дата рождения', 'type'=>'date', 'max'=>today()->toDateString(), 'autocomplete'=>'bday'])
                    @include('registration.modal-input', ['id'=>'reg-snils', 'name'=>'snils', 'label'=>'СНИЛС', 'mode'=>'numeric', 'placeholder'=>'000-000-000 00', 'maxLength'=>14, 'autocomplete'=>'off'])
                    @include('registration.modal-input', ['id'=>'reg-accreditation', 'name'=>'accreditation_number', 'label'=>'Номер аккредитации', 'maxLength'=>255])
                    @include('registration.modal-input', ['id'=>'reg-valid', 'name'=>'accreditation_valid_until', 'label'=>'Действует до', 'type'=>'date', 'min'=>today()->toDateString()])
                </div>
            </fieldset>
        </fieldset>

        <fieldset data-reg-step="practice" class="nr-section" data-registration-for="private_doctor" @if($registrationType !== 'private_doctor') hidden disabled @endif>
            <legend class="nr-step-title" tabindex="-1">Частная практика</legend>
            <p class="nr-hint">Укажите реквизиты ИП и медицинской лицензии, если они уже есть. Разрешения на медицинскую деятельность проверяются отдельно.</p>
            <div class="nr-grid">
                @include('registration.modal-input', ['id'=>'reg-inn', 'name'=>'inn', 'label'=>'ИНН', 'mode'=>'numeric', 'maxLength'=>12, 'required'=>false])
                @include('registration.modal-input', ['id'=>'reg-ogrn', 'name'=>'ogrn', 'label'=>'ОГРНИП', 'mode'=>'numeric', 'maxLength'=>15, 'required'=>false])
                <div class="nr-span">@include('registration.modal-input', ['id'=>'reg-license', 'name'=>'license_number', 'label'=>'Номер медицинской лицензии', 'maxLength'=>100, 'required'=>false])</div>
            </div>
        </fieldset>

        <fieldset data-reg-step="work" class="nr-section" data-registration-for="doctor laborant registrar"
                  @if(!in_array($registrationType, ['doctor','laborant','registrar'], true)) hidden disabled @endif>
            <legend class="nr-step-title" tabindex="-1">Место работы</legend>
            <div class="nr-stack">
                <div class="nr-field">
                    <label for="reg-clinic">Клиника</label>
                    <select class="form-select" id="reg-clinic" name="clinic_id" data-old="{{ old('clinic_id') }}" required
                            @error('clinic_id') aria-invalid="true" aria-describedby="reg-clinic-error" @enderror>
                        <option value="">Выберите клинику</option>
                    </select>
                    @error('clinic_id')<small id="reg-clinic-error" class="nr-error">{{ $message }}</small>@enderror
                </div>
                <div class="nr-field" data-registration-laboratory @if($registrationType !== 'laborant') hidden @endif>
                    <label for="reg-laboratory">Лаборатория (если известна)</label>
                    <select class="form-select" id="reg-laboratory" name="laboratory_id" data-old="{{ old('laboratory_id') }}"
                            @disabled($registrationType !== 'laborant') @error('laboratory_id') aria-invalid="true" aria-describedby="reg-lab-error" @enderror>
                        <option value="">Определит администратор клиники</option>
                    </select>
                    @error('laboratory_id')<small id="reg-lab-error" class="nr-error">{{ $message }}</small>@enderror
                </div>
            </div>
            <div class="nr-status"><span data-registration-options-message role="status"></span><button class="nr-link" type="button" data-registration-retry hidden>Повторить загрузку</button></div>
        </fieldset>

        <fieldset data-reg-step="account" class="nr-section nr-account">
            <legend class="nr-step-title" tabindex="-1">Данные для входа</legend>
            <div class="nr-grid">
                @include('registration.modal-input', ['id'=>'authorization-register__login', 'name'=>'login', 'label'=>'Имя или логин', 'autocomplete'=>'username', 'maxLength'=>255])
                @include('registration.modal-input', ['id'=>'authorization-register__email', 'name'=>'email', 'label'=>'Электронная почта', 'type'=>'email', 'autocomplete'=>'email', 'placeholder'=>'name@example.ru'])
                @include('registration.modal-input', ['id'=>'authorization-register__password', 'name'=>'password', 'label'=>'Пароль', 'type'=>'password', 'autocomplete'=>'new-password', 'minLength'=>8, 'placeholder'=>'От 8 символов'])
                @include('registration.modal-input', ['id'=>'authorization-register__password-confirmation', 'name'=>'password_confirmation', 'label'=>'Повторите пароль', 'type'=>'password', 'autocomplete'=>'new-password', 'minLength'=>8])
            </div>
            <label class="nr-consent" for="authorization-register__privacy">
                <input type="checkbox" name="accept_privacy" value="1" id="authorization-register__privacy" @checked(old('accept_privacy')) required
                       @error('accept_privacy') aria-invalid="true" aria-describedby="reg-privacy-error" @enderror>
                <span>Я согласен с <a href="{{ route('main.policy') }}" target="_blank" rel="noopener">политикой конфиденциальности</a></span>
            </label>
            @error('accept_privacy')<small class="nr-error" id="reg-privacy-error">{{ $message }}</small>@enderror
        </fieldset>

        <div class="nr-step-actions">
            <button class="nr-back" type="button" data-reg-back hidden><span aria-hidden="true">←</span> Назад</button>
            <button class="nr-primary" type="button" data-reg-next hidden>Продолжить <span aria-hidden="true">→</span></button>
            <button class="nr-primary" type="submit" data-reg-submit>Зарегистрироваться <span aria-hidden="true">→</span></button>
        </div>
        <noscript><p class="nr-hint">Включите JavaScript, чтобы выбрать тип регистрации и заполнить дополнительные поля.</p></noscript>
    </div>
</div>
