<article class="nh-access-v2__card{{ $plan->is_featured ? ' nh-access-v2__card--soft' : '' }}" data-nh-plan-code="{{ $plan->code }}">
    <div class="nh-access-v2__identity">
        <span class="nh-access-v2__symbol"><i class="bi {{ $plan->icon() }}" aria-hidden="true"></i></span>
        <div class="nh-access-v2__identity-text"><span class="nh-access-v2__overline">{{ $plan->eyebrow }}</span><h4>{{ $plan->name }}</h4></div>
    </div>
    <p class="nh-access-v2__description">{{ $plan->description }}</p>
    <div class="nh-access-v2__price">
        @if($plan->price_rub > 0 && $plan->is_starting_price)<span class="nh-access-v2__from">от</span>@endif
        <strong>{{ $plan->displayPrice() }}</strong><span>{{ $plan->price_rub === 0 ? 'бесплатно' : '/ месяц' }}</span>
    </div>
    <div class="nh-access-v2__rule"></div>
    <h5>Возможности формата</h5>
    <ul class="nh-access-v2__features">
        @foreach($plan->features ?? [] as $feature)
            @if(is_array($feature) && isset($feature['label']) && is_string($feature['label']))
                <li class="{{ ($feature['status'] ?? 'planned') !== 'included' ? 'nh-access-v2__planned' : '' }}">
                    <span>{{ $feature['label'] }}</span>
                    @if(($feature['status'] ?? 'planned') !== 'included')<span class="nh-access-v2__planned-label">В планах</span>@endif
                </li>
            @endif
        @endforeach
    </ul>
    <div class="nh-access-v2__action">
        @if(filled($plan->note))<p class="nh-access-v2__card-note">{{ $plan->note }}</p>@endif
        @php
            $buttonClass = 'nh-access-v2__button'.($plan->is_featured ? ' nh-access-v2__button--solid' : '');
            $type = $plan->account_type;
            $freePatient = $type === \App\Models\AccessPlan::TYPE_PATIENT && $plan->price_rub === 0;
        @endphp
        @if($freePatient && !is_authed())
            <a class="{{ $buttonClass }}" href="{{ route('main.feedback') }}" data-nh-register="patient">Создать аккаунт <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        @elseif($freePatient && auth()->user() && auth()->user()->hasRole('patients'))
            <a class="{{ $buttonClass }}" href="{{ route('patients.dashboard') }}">Открыть личный кабинет <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        @elseif($freePatient)
            <a class="{{ $buttonClass }}" href="{{ route('main.clinics') }}">Найти врача <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        @elseif(!is_authed() && in_array($type, [\App\Models\AccessPlan::TYPE_PRIVATE_DOCTOR, \App\Models\AccessPlan::TYPE_CLINIC], true))
            <a class="{{ $buttonClass }}" href="{{ route('main.feedback') }}" data-nh-register="{{ $type }}">{{ $type === \App\Models\AccessPlan::TYPE_CLINIC ? 'Зарегистрировать клинику' : 'Зарегистрировать практику' }} <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        @else
            <a class="{{ $buttonClass }}" href="{{ route('main.feedback') }}">Узнать о подключении <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        @endif
    </div>
</article>
