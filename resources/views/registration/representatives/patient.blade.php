@extends('registration.identity-review.layout')
@section('title','Законное представительство')
@section('content')
@if(\App\Services\PatientRepresentativeVerification::exceptionalReviewEnabled())
<p class="muted">При замене паспорта или необходимости рассмотреть служебное ограничение подайте новую заявку с актуальными документами и обратитесь в клинику, которая ранее подтверждала связь. Потребуется очная проверка уполномоченным сотрудником. Старые подтверждения не восстанавливаются.</p>
@endif
<div class="row"><h1>Законное представительство</h1><a class="btn secondary" href="{{ route('patients.identity-review.index') }}">К проверке личности</a></div>
<p class="muted">Подтверждение связи законного представителя с ребёнком. Ваша собственная медицинская карта остаётся неизменной. Медицинские данные и запись ребёнка на приём не открываются автоматически. @if(\App\Services\PatientRepresentativeVerification::cabinetEnabled()) В пилоте можно открыть краткие сведения о ребёнке младше 14 лет без собственного привязанного аккаунта по действующему подтверждению. @endif</p>
<section class="panel">
<h2>Новая заявка</h2>
<p>@if(\App\Services\PatientRepresentativeVerification::parentalPilotEnabled()) Доступна очная проверка родителя, уже внесённого в медицинскую карту ребёнка, по действующему свидетельству о рождении, в котором он указан как родитель. @else Доступна очная проверка матери или отца, уже внесённых в медицинскую карту ребёнка. @endif
@if(\App\Services\PatientRepresentativeVerification::guardianshipEnabled()) Также доступны опекун ребёнка младше 14 лет и попечитель ребёнка от 14 до 17 лет в рамках пилота, если в карте указан действующий документ органа опеки. @else Опекуны и попечители пока не подключены. @endif
Для иных оснований представительства и случаев, когда действующее свидетельство не подтверждает родителя, необходим отдельный порядок проверки.</p>
<form method="GET" action="{{ route('patients.representatives.index') }}">
<label for="clinic-search">Найти клинику</label><input id="clinic-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Название или адрес клиники">
<div class="actions"><button class="secondary">Найти</button></div>
</form>
@if($clinics->isNotEmpty())
<form method="POST" action="{{ route('patients.representatives.submit') }}" autocomplete="off">@csrf
<label for="clinic_id">Клиника очной проверки</label><select id="clinic_id" name="clinic_id" required><option value="">Выберите клинику</option>@foreach($clinics as $clinic)<option value="{{ $clinic->id }}">{{ $clinic->name }} — {{ $clinic->address }}</option>@endforeach</select>
@include('registration.representatives.evidence')
<label><input type="checkbox" name="checked" value="1" required>Подаю заявку от своего имени и готов лично предъявить оригиналы документов и авторизованный кабинет сотруднику клиники.</label>
<div class="actions"><button>Получить код очной проверки</button></div>
</form>
@else<p class="muted">Клиники не найдены. Уточните поиск.</p>@endif
</section>
<section class="panel"><h2>Мои заявки</h2><p class="muted">Номер заявки и статус не подтверждают наличие карты. Код выдаётся только при подаче. Статус ожидания не гарантирует, что код ещё действует: после отзыва подтверждения, изменения документов или прикрепления к клинике может потребоваться новая заявка. Если код не работает или утерян, отзовите заявку и подайте новую.</p>
@forelse($requests as $row)
<div class="item"><div class="row"><strong>Заявка №{{ $row->id }}</strong><span class="status">{{ ['pending'=>'Ожидает очной проверки','expired'=>'Срок кода истёк','approved'=>'Проверка завершена','withdrawn'=>'Отозвана'][$row->display_status] ?? 'Недоступна' }}</span></div>
<div class="muted">Клиника №{{ $row->clinic_id }} · Подана {{ $row->created_at }}</div>
@if(in_array($row->display_status,['pending','expired'],true))
<form method="POST" action="{{ route('patients.representatives.withdraw') }}">@csrf<input type="hidden" name="request_id" value="{{ $row->id }}"><label><input type="checkbox" name="checked" value="1" required>Подтверждаю отзыв этой заявки</label><div class="actions"><button class="danger">Отозвать заявку</button></div></form>
@endif</div>
@empty<p class="muted">Заявок на этой странице нет.</p>@endforelse
<nav class="actions" aria-label="Страницы заявок">@if($requests->previousPageUrl())<a class="btn secondary" href="{{ $requests->previousPageUrl() }}">Предыдущая</a>@endif @if($requests->nextPageUrl())<a class="btn secondary" href="{{ $requests->nextPageUrl() }}">Следующая</a>@endif</nav>
</section>
<section class="panel"><h2>История подтверждений</h2><p class="alert">Это записи очной проверки, а не разрешения на чтение медицинской карты. Срок подтверждения — до 90 дней, но не позднее возрастной границы для выбранного типа представительства и назначенного сотрудником срока повторной проверки.</p>
@forelse($accounts as $row)
<div class="item"><div class="row"><strong>Подтверждение №{{ $row->id }} · заявка №{{ $row->request_id }}</strong><span class="status">{{ ['active'=>'Подтверждено, срок не истёк','expired'=>'Срок подтверждения истёк','revoked'=>'Отозвано'][$row->display_status] ?? 'Недоступно' }}</span></div>
<div class="muted">Клиника №{{ $row->clinic_id }} · Проверено {{ $row->verified_at }} · До {{ $row->valid_until }}</div>
@if($row->display_status === 'revoked')<p class="muted">Если изменились документы, сведения о личности или прикрепление к клинике, нужна новая очная проверка. Если подтверждение отозвано сотрудником, обратитесь в клинику: новая заявка не снимает служебное ограничение.</p>@endif
@if($row->display_status === 'active')
@if(\App\Services\PatientRepresentativeVerification::cabinetEnabled())
<form method="POST" action="{{ route('patients.representatives.cabinet') }}" autocomplete="off">@csrf
<input type="hidden" name="account_id" value="{{ $row->id }}"><div class="actions"><button class="secondary">Открыть кабинет ребёнка</button></div></form>
@endif
<form method="POST" action="{{ route('patients.representatives.revoke') }}">@csrf<input type="hidden" name="account_id" value="{{ $row->id }}"><label><input type="checkbox" name="checked" value="1" required>Подтверждаю отзыв этой связи. Ранее выданные коды для неё перестанут действовать.</label><div class="actions"><button class="danger">Отозвать подтверждение</button></div></form>
@endif</div>
@empty<p class="muted">Подтверждений на этой странице нет.</p>@endforelse
<nav class="actions" aria-label="Страницы подтверждений">@if($accounts->previousPageUrl())<a class="btn secondary" href="{{ $accounts->previousPageUrl() }}">Предыдущая</a>@endif @if($accounts->nextPageUrl())<a class="btn secondary" href="{{ $accounts->nextPageUrl() }}">Следующая</a>@endif</nav>
</section>
@endsection
