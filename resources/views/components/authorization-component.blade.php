@if(!is_authed())
    @php
        $authMode = session('auth_mode', 'login');

        if (session('reset_token')) {
            $authMode = 'reset';
        }

        if (!in_array($authMode, ['login', 'register', 'forgot', 'reset'], true)) {
            $authMode = 'login';
        }
    @endphp

    @include('registration.modal-style')

    <div
        data-nr-mode="{{ $authMode }}"
        class="modal fade authorization-modal"
        id="authorization-block"
        data-bs-backdrop="static"
        data-bs-keyboard="false"
        tabindex="-1"
        aria-labelledby="authorization-block__label"
        aria-hidden="true"
    >
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content overflow-hidden">
                <div class="modal-header nr-header">
                    <div class="nr-brand">
                        <img src="{{ asset('assets/images/home/norhneim-viking-mark.png') }}" width="48" height="48" alt="">
                        <div>
                            <div class="nr-wordmark">Норхнейм</div>
                            <h1 class="modal-title" id="authorization-block__label">Личный кабинет</h1>
                        </div>
                    </div>
                    @if($authMode !== 'reset')
                        <div class="nr-tabs" role="group" aria-label="Авторизация">
                            <button type="button" data-auth-switch="login" aria-pressed="{{ $authMode === 'login' ? 'true' : 'false' }}">Вход</button>
                            <button type="button" data-auth-switch="register" aria-pressed="{{ $authMode === 'register' ? 'true' : 'false' }}">Регистрация</button>
                        </div>
                    @endif
                    <button type="button" class="btn-close nr-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
                </div>

                <div class="modal-body pt-3">
                    @if(session('auth_success'))
                        <div class="alert alert-success">
                            {{ session('auth_success') }}
                        </div>
                    @endif

                    @if($errors->any())
                        <div class="alert alert-danger">
                            <div class="fw-semibold mb-1">Проверьте данные:</div>
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div data-auth-pane="login" @class(['d-none' => $authMode !== 'login'])>
                        <form action="{{ route('actions.login') }}" method="POST">
                            @csrf
                            @recaptcha

                            <div class="mb-3">
                                <label for="authorization-block__email" class="form-label">
                                    Электронная почта
                                </label>
                                <input
                                    class="form-control"
                                    id="authorization-block__email"
                                    type="email"
                                    name="email"
                                    value="{{ old('email') }}"
                                    autocomplete="email"
                                    required
                                >
                            </div>

                            <div class="mb-2">
                                <label for="authorization-block__password" class="form-label">
                                    Пароль
                                </label>
                                <input
                                    class="form-control"
                                    id="authorization-block__password"
                                    type="password"
                                    name="password"
                                    autocomplete="current-password"
                                    required
                                >
                            </div>

                            <div class="authorization-login-tools d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <div class="authorization-remember">
                                    <x-line-check-box
                                        label="Запомнить меня"
                                        name="remember_me"
                                        :checked="(bool) old('remember_me')"
                                    />
                                </div>

                                <button
                                    type="button"
                                    class="btn btn-link p-0 text-decoration-none"
                                    data-auth-switch="forgot"
                                >
                                    Забыли пароль?
                                </button>
                            </div>

                            <div class="d-flex gap-2">
                                <button class="btn btn-dark" type="submit">
                                    Войти
                                </button>

                                <button
                                    class="btn btn-light"
                                    type="button"
                                    data-bs-dismiss="modal"
                                >
                                    Закрыть
                                </button>
                            </div>
                        </form>
                    </div>

                    <div data-auth-pane="register" @class(['d-none' => $authMode !== 'register'])>
                        <form action="{{ route('actions.register') }}" method="POST">
                            @csrf
                            @recaptcha
                            @include('registration.fields', [
                                'registrationType' => in_array(old('request_type'), array_keys(\App\Services\PublicRegistrationService::TYPES), true)
                                    ? old('request_type') : 'patient',
                            ])
                        </form>
                    </div>

                    <div data-auth-pane="forgot" @class(['d-none' => $authMode !== 'forgot'])>
                        <h2 class="h5 mb-2">Восстановление пароля</h2>
                        <p class="text-secondary mb-4">
                            Укажите email. Если он зарегистрирован, мы отправим ссылку для смены пароля.
                        </p>

                        <form action="{{ route('password.email') }}" method="POST">
                            @csrf
                            @recaptcha

                            <div class="mb-4">
                                <label for="authorization-forgot__email" class="form-label">
                                    Электронная почта
                                </label>
                                <input
                                    class="form-control"
                                    id="authorization-forgot__email"
                                    type="email"
                                    name="email"
                                    value="{{ old('email') }}"
                                    autocomplete="email"
                                    required
                                >
                            </div>

                            <div class="d-flex gap-2 flex-wrap">
                                <button class="btn btn-dark" type="submit">
                                    Отправить ссылку
                                </button>

                                <button
                                    class="btn btn-outline-secondary"
                                    type="button"
                                    data-auth-switch="login"
                                >
                                    Вернуться ко входу
                                </button>
                            </div>
                        </form>
                    </div>

                    <div data-auth-pane="reset" @class(['d-none' => $authMode !== 'reset'])>
                        <h2 class="h5 mb-2">Новый пароль</h2>
                        <p class="text-secondary mb-4">
                            Задайте новый пароль для своей учётной записи.
                        </p>

                        <form action="{{ route('password.update') }}" method="POST">
                            @csrf
                            @recaptcha

                            <input
                                type="hidden"
                                name="token"
                                value="{{ session('reset_token', old('token')) }}"
                            >

                            <div class="mb-3">
                                <label for="authorization-reset__email" class="form-label">
                                    Электронная почта
                                </label>
                                <input
                                    class="form-control"
                                    id="authorization-reset__email"
                                    type="email"
                                    name="email"
                                    value="{{ session('reset_email', old('email')) }}"
                                    autocomplete="email"
                                    required
                                >
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <label for="authorization-reset__password" class="form-label">
                                        Новый пароль
                                    </label>
                                    <input
                                        class="form-control"
                                        id="authorization-reset__password"
                                        type="password"
                                        name="password"
                                        autocomplete="new-password"
                                        minlength="8"
                                        required
                                    >
                                </div>

                                <div class="col-md-6">
                                    <label for="authorization-reset__password-confirmation" class="form-label">
                                        Повторите пароль
                                    </label>
                                    <input
                                        class="form-control"
                                        id="authorization-reset__password-confirmation"
                                        type="password"
                                        name="password_confirmation"
                                        autocomplete="new-password"
                                        minlength="8"
                                        required
                                    >
                                </div>
                            </div>

                            <div class="d-flex gap-2 flex-wrap">
                                <button class="btn btn-dark" type="submit">
                                    Сохранить новый пароль
                                </button>

                                <button
                                    class="btn btn-outline-secondary"
                                    type="button"
                                    data-auth-switch="login"
                                >
                                    Вернуться ко входу
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const modalElement = document.getElementById('authorization-block');

            if (!modalElement) {
                return;
            }

            modalElement.addEventListener('show.bs.modal', function () {
                document.body.classList.add('nr-auth-open');
            });
            modalElement.addEventListener('hidden.bs.modal', function () {
                document.body.classList.remove('nr-auth-open');
            });

            const switchButtons = modalElement.querySelectorAll('[data-auth-switch]');
            const panes = modalElement.querySelectorAll('[data-auth-pane]');

            function setAuthMode(mode) {
                modalElement.dataset.nrMode = mode;
                panes.forEach(function (pane) {
                    pane.classList.toggle(
                        'd-none',
                        pane.dataset.authPane !== mode
                    );
                });

                switchButtons.forEach(function (button) {
                    const active = button.dataset.authSwitch === mode;

                    if (button.closest('[role="group"]')) {
                        button.setAttribute('aria-pressed', String(active));
                    }
                });
            }

            switchButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    setAuthMode(this.dataset.authSwitch);
                });
            });

            @include('registration.modal-script')

            setAuthMode(@json($authMode));

            @if(session('open_modal') == 'authorization-block')
                const modal = bootstrap.Modal.getOrCreateInstance(
                    modalElement,
                    {
                        backdrop: 'static',
                        keyboard: false
                    }
                );

                modal.show();
            @endif
        });
    </script>
@endif
