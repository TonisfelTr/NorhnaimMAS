<link rel="stylesheet" href="{{ asset('assets/css/nh-access-plans-v2.css') }}">
<section class="nh-section nh-access-v2" id="nh-plans" aria-labelledby="nh-access-title">
    <div class="nh-shell nh-access-v2__shell">
        <div class="nh-access-v2__head">
            <div>
                <div class="nh-access-v2__kicker">Доступ к платформе</div>
                <h2 id="nh-access-title">Одна система.<br>Разные форматы работы.</h2>
            </div>
            <p>Личный кабинет пациента, самостоятельная практика врача или работа медицинской команды — выберите подходящий формат.</p>
        </div>
        @if($catalogReady)
            <div class="nh-access-v2__switch" role="tablist" aria-label="Для кого нужен доступ" hidden>
                <button type="button" role="tab" id="nh-access-tab-patient" aria-controls="nh-access-patient" aria-selected="true" data-nh-access-tab="patient">
                    <i class="bi bi-person" aria-hidden="true"></i> Для пациентов
                </button>
                <button type="button" role="tab" id="nh-access-tab-professional" aria-controls="nh-access-professional" aria-selected="false" tabindex="-1" data-nh-access-tab="professional">
                    <i class="bi bi-hospital" aria-hidden="true"></i> Для врачей и клиник
                </button>
            </div>
            <div id="nh-access-patient" role="tabpanel" aria-labelledby="nh-access-tab-patient" data-nh-access-panel="patient">
                <div class="nh-access-v2__intro"><h3>Забота о своём здоровье</h3><p>Базовый доступ к своим данным — бесплатно. Дополнительные сервисы самонаблюдения и мобильные инструменты — в расширенных форматах.</p></div>
                <div class="nh-access-v2__grid nh-access-v2__grid--patients">
                    @forelse($plans->get('patient', collect()) as $plan)
                        @include('main.partials.access-plan-card-v2', ['plan' => $plan])
                    @empty
                        <p class="nh-access-v2__empty">Тарифы для пациентов уточняются. <a href="{{ route('main.feedback') }}">Связаться с нами</a></p>
                    @endforelse
                </div>
                <p class="nh-access-v2__note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Подписка не включает стоимость медицинских консультаций, исследований и лекарств. Доступ к собственным медицинским данным не зависит от приобретения платного тарифа.</span></p>
            </div>
            <div id="nh-access-professional" role="tabpanel" aria-labelledby="nh-access-tab-professional" data-nh-access-panel="professional">
                <div class="nh-access-v2__intro"><h3>Инструменты для клинической работы</h3><p>Для самостоятельной практики и медицинских организаций. Возможности предоставляются с учётом полномочий, квалификации и необходимых разрешений.</p></div>
                <div class="nh-access-v2__grid nh-access-v2__grid--professional">
                    @forelse($plans->get('professional', collect()) as $plan)
                        @include('main.partials.access-plan-card-v2', ['plan' => $plan])
                    @empty
                        <p class="nh-access-v2__empty">Профессиональные тарифы уточняются. <a href="{{ route('main.feedback') }}">Связаться с нами</a></p>
                    @endforelse
                </div>
                <p class="nh-access-v2__note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Подключение медицинских организаций и специалистов требует проверки документов платформой. Стоимость и состав доступа для клиник согласовываются индивидуально.</span></p>
            </div>
        @else
            <p class="nh-access-v2__empty">Каталог тарифов обновляется. <a href="{{ route('main.feedback') }}">Связаться с нами</a></p>
        @endif
        <div class="nh-access-v2__disclosure"><span><i class="bi bi-clock-history" aria-hidden="true"></i> <strong>Проект тарифов</strong> — цены предварительные, платные подписки пока не подключаются. Пометка «В планах» обозначает функции, которые ещё предстоит реализовать.</span><a href="{{ route('main.feedback') }}">Задать вопрос <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a></div>
    </div>
</section>
<script src="{{ asset('assets/js/nh-access-plans-v2.js') }}" defer></script>
