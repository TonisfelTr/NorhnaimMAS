<link rel="stylesheet" href="{{ asset('assets/css/nh-access-plans-v1.css') }}">
<section class="nh-section nh-access-v1" id="nh-plans" aria-labelledby="nh-access-title">
    <div class="nh-shell nh-access-v1__shell">
        <div class="nh-access-v1__head">
            <div>
                <div class="nh-access-v1__kicker">Доступ к платформе</div>
                <h2 id="nh-access-title">Одна система.<br>Разные форматы работы.</h2>
            </div>
            <p>Личный кабинет пациента, самостоятельная практика врача или работа медицинской команды — выберите подходящий формат.</p>
        </div>
        <div class="nh-access-v1__switch" role="tablist" aria-label="Для кого нужен доступ" hidden>
            <button type="button" role="tab" id="nh-access-tab-patient" aria-controls="nh-access-patient" aria-selected="true" data-nh-access-tab="patient">
                <i class="bi bi-person" aria-hidden="true"></i> Для пациентов
            </button>
            <button type="button" role="tab" id="nh-access-tab-professional" aria-controls="nh-access-professional" aria-selected="false" tabindex="-1" data-nh-access-tab="professional">
                <i class="bi bi-hospital" aria-hidden="true"></i> Для врачей и клиник
            </button>
        </div>
        <div id="nh-access-patient" role="tabpanel" aria-labelledby="nh-access-tab-patient" data-nh-access-panel="patient">
            <div class="nh-access-v1__intro"><h3>Забота о своём здоровье</h3><p>Основные возможности кабинета — бесплатно. Дополнительные инструменты для личного наблюдения — по подписке.</p></div>
            <div class="nh-access-v1__grid">
                <article class="nh-access-v1__card">
                    <div class="nh-access-v1__identity"><span class="nh-access-v1__symbol"><i class="bi bi-person-check" aria-hidden="true"></i></span><div><span class="nh-access-v1__overline">Основной доступ</span><h4>Базовый</h4></div></div>
                    <p class="nh-access-v1__description">Для знакомства с системой и доступа к собственным медицинским данным после регистрации.</p>
                    <div class="nh-access-v1__price"><strong>0 ₽</strong><span>бесплатно</span></div>
                    <div class="nh-access-v1__rule"></div>
                    <h5>Что входит</h5>
                    <ul class="nh-access-v1__features">
                        <li>Поиск врачей и клиник, запись на приём</li>
                        <li>Личный кабинет, история обращений и назначения</li>
                        <li>Доступ к своим результатам обследований и документам</li>
                        <li>Уведомления о событиях в кабинете</li>
                        <li>Открытые справочники, статьи и блог сообщества</li>
                    </ul>
                    <div class="nh-access-v1__action">
                        @if(!is_authed())
                            <a class="nh-access-v1__button" href="{{ route('main.feedback') }}" data-nh-register="patient">Создать аккаунт <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @elseif(auth()->user() && auth()->user()->hasRole('patients'))
                            <a class="nh-access-v1__button" href="{{ route('patients.dashboard') }}">Открыть личный кабинет <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @else
                            <a class="nh-access-v1__button" href="{{ route('main.clinics') }}">Найти врача <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @endif
                    </div>
                </article>
                <article class="nh-access-v1__card nh-access-v1__card--soft">
                    <div class="nh-access-v1__identity"><span class="nh-access-v1__symbol"><i class="bi bi-heart-pulse" aria-hidden="true"></i></span><div><span class="nh-access-v1__overline">Дополнительные сервисы</span><h4>Пациент плюс</h4></div></div>
                    <p class="nh-access-v1__description">Для тех, кто хочет регулярно наблюдать за самочувствием и лучше готовиться к визитам.</p>
                    <div class="nh-access-v1__price"><strong>490 ₽</strong><span>/ месяц</span></div>
                    <div class="nh-access-v1__rule"></div>
                    <h5>Планируемые возможности</h5>
                    <ul class="nh-access-v1__features">
                        <li>Все возможности базового доступа</li>
                        <li>Личный дневник самочувствия и настроения</li>
                        <li>Расширенные графики и отчёты для самонаблюдения</li>
                        <li>Настраиваемые напоминания о визитах и приёме лекарств</li>
                        <li>Личные заметки и подготовка вопросов к врачу</li>
                    </ul>
                    <div class="nh-access-v1__action">
                        <a class="nh-access-v1__button nh-access-v1__button--solid" href="{{ route('main.feedback') }}">Узнать о подключении <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                    </div>
                </article>
            </div>
            <p class="nh-access-v1__note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Подписка не включает стоимость медицинских консультаций, исследований и лекарств. Базовый доступ к собственным медицинским данным предусмотрен без платной подписки.</span></p>
        </div>
        <div id="nh-access-professional" role="tabpanel" aria-labelledby="nh-access-tab-professional" data-nh-access-panel="professional">
            <div class="nh-access-v1__intro"><h3>Инструменты для клинической работы</h3><p>Для самостоятельной практики и медицинских организаций. Возможности предоставляются с учётом полномочий, квалификации и необходимых разрешений.</p></div>
            <div class="nh-access-v1__grid">
                <article class="nh-access-v1__card">
                    <div class="nh-access-v1__identity"><span class="nh-access-v1__symbol"><i class="bi bi-person-badge" aria-hidden="true"></i></span><div><span class="nh-access-v1__overline">Индивидуальная практика</span><h4>Частный врач</h4></div></div>
                    <p class="nh-access-v1__description">Самостоятельное рабочее пространство специалиста без обязательного подключения к клинике.</p>
                    <div class="nh-access-v1__price"><strong>900 ₽</strong><span>/ месяц</span></div>
                    <div class="nh-access-v1__rule"></div>
                    <h5>Возможности формата</h5>
                    <ul class="nh-access-v1__features">
                        <li>Персональный кабинет и профиль в каталоге</li>
                        <li>Собственное расписание и онлайн-запись</li>
                        <li>Организация самостоятельного приёма пациентов</li>
                        <li>Видеоконсультации и протоколы при наличии разрешений</li>
                        <li>Профессиональные справочники и публикации</li>
                    </ul>
                    <div class="nh-access-v1__action">
                        @if(!is_authed())
                            <a class="nh-access-v1__button" href="{{ route('main.feedback') }}" data-nh-register="private_doctor">Зарегистрировать практику <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @else
                            <a class="nh-access-v1__button" href="{{ route('main.feedback') }}">Обсудить подключение <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @endif
                    </div>
                </article>
                <article class="nh-access-v1__card nh-access-v1__card--soft">
                    <div class="nh-access-v1__identity"><span class="nh-access-v1__symbol"><i class="bi bi-hospital" aria-hidden="true"></i></span><div><span class="nh-access-v1__overline">Медицинская организация</span><h4>Клиника</h4></div></div>
                    <p class="nh-access-v1__description">Для медицинских центров, больниц и команд, которым нужно единое пространство для совместной работы.</p>
                    <div class="nh-access-v1__price"><span class="nh-access-v1__from">от</span><strong>3 500 ₽</strong><span>/ месяц</span></div>
                    <div class="nh-access-v1__rule"></div>
                    <h5>Возможности формата</h5>
                    <ul class="nh-access-v1__features">
                        <li>Профиль организации, филиалы и сведения для каталога</li>
                        <li>Подключение врачей, регистраторов и лаборантов</li>
                        <li>Управление сотрудниками и правами доступа администратором клиники</li>
                        <li>Регистратура, расписание и запись пациентов</li>
                        <li>Работа с медкартами, назначениями и результатами в рамках своей организации</li>
                    </ul>
                    <div class="nh-access-v1__action">
                        @if(!is_authed())
                            <a class="nh-access-v1__button nh-access-v1__button--solid" href="{{ route('main.feedback') }}" data-nh-register="clinic">Зарегистрировать клинику <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @else
                            <a class="nh-access-v1__button nh-access-v1__button--solid" href="{{ route('main.feedback') }}">Обсудить подключение <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        @endif
                    </div>
                </article>
            </div>
            <p class="nh-access-v1__note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Стоимость для клиники уточняется с учётом числа рабочих мест и конфигурации. Доступ специалиста и организации требует проверки документов платформой.</span></p>
        </div>
        <div class="nh-access-v1__disclosure"><span><i class="bi bi-clock-history" aria-hidden="true"></i> <strong>Проект тарифов</strong> — цены предварительные, подключение платных подписок пока не запущено.</span><a href="{{ route('main.feedback') }}">Задать вопрос <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a></div>
    </div>
</section>
<script src="{{ asset('assets/js/nh-access-plans-v1.js') }}" defer></script>
