<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Заявки на регистрацию — Норхнейм</title>@include('registration.styles')</head><body><main class="shell">
<div class="brand">НОРХНЕЙМ / УПРАВЛЕНИЕ ДОСТУПОМ</div><h1>Заявки на регистрацию</h1>
<p class="meta">Лаборант получает доступ к назначенной лаборатории. Врач клиники после двух подтверждений получает профиль и ограниченный кабинет. Частный врач получает отдельный кабинет после проверки квалификации, ИП и медицинской лицензии. Регистратор после подтверждения получает доступ к записи пациентов только в своей клинике.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@if($platform && config('registration_registry.enabled') && \App\Services\RegistrationRegistryReview::canAdmin(auth()->user()))
<section class="panel"><h2>Официальные реестры</h2><p><a href="{{ route('registration.review.registry.index') }}">Проверка клиник и врачей →</a></p></section>
@endif
@if($platform && \App\Services\PrivateTelemedicinePermissions::canAdmin(auth()->user()))
<section class="panel"><h2>Частная телемедицина</h2><p><a href="{{ route('registration.review.private-telemedicine.index') }}">Управление разрешениями частных врачей →</a></p></section>
@endif
@if($platform && \App\Services\PatientIdentityReviewGrantManagement::canManage(auth()->user()))
<section class="panel"><h2>Полномочия проверки личности</h2><p class="meta">Назначение и отзыв прав сотрудников без доступа к медицинским картам.</p><p><a href="{{ route('registration.identity-review-permissions.index') }}">Управление полномочиями →</a></p></section>
@endif
@if(!$platform && $managedClinics->isNotEmpty() && \App\Services\DoctorClinicMembershipService::enabled())
<section class="panel"><h2>Дополнительные места работы</h2><a href="{{ route('registration.memberships.review') }}">Рассмотреть заявки врачей →</a></section>
@endif
@if($platform && \App\Services\OrganizationSiteRegistration::enabled())
<section class="panel"><h2>Новые площадки организаций</h2><a href="{{ route('registration.sites.review') }}">Рассмотреть заявки на площадки →</a></section>
@endif
@if($platform && $awaitingClinics->isNotEmpty())
    <section class="panel"><h2>Ожидают решения клиник</h2><p class="meta">Если у клиники нет активного администратора, назначьте его в системе управления доступом. Это не выдаёт право подтверждать заявки от чужой клиники.</p>
    @foreach($awaitingClinics as $clinic)<p>{{ $clinic->name }} (ID {{ $clinic->id }}): {{ $clinic->total }}</p>@endforeach
    </section>
@endif
@if(!$platform && config('patient_attachments.enabled') === true && app(\App\Services\PatientClinicAttachmentRequests::class)->canReviewPortal(auth()->user()))
<section class="panel">
    <h2>Заявки на прикрепление</h2>
    <p class="meta">Рассмотрите заявки пациентов на прикрепление и выбор лечащего врача в вашей клинике. Медицинские документы в этом разделе недоступны.</p>
    <a class="btn" href="{{ route('registration.attachments.index') }}">Открыть заявки на прикрепление</a>
</section>
@endif
@if(!$platform && config('patient_identity_review.enabled') === true && app(\App\Services\PatientIdentityReviewAccess::class)->canOpenPortal(auth()->user()))
<section class="panel"><h2>Проверка личности пациентов</h2><p class="meta">Локальная проверка заявок и контактных данных только в пределах действующих полномочий.</p><a class="btn" href="{{ route('registration.identity-review.index') }}">Открыть проверку</a></section>
@endif
@if($managedClinics->isNotEmpty())
<section class="panel"><h2>Добавить лабораторию</h2>
<form method="POST" action="{{ route('registration.review.laboratories.store') }}">@csrf
<label>Клиника <select name="clinic_id" required>@foreach($managedClinics as $clinic)<option value="{{ $clinic->id }}">{{ $clinic->name }}</option>@endforeach</select></label>
<label>Название <input name="name" maxlength="255" required></label><button>Создать</button>
</form></section>
@endif
@foreach($applications as $application)
    @php($data = $fields[$application->id])
    <section class="panel">
        <p class="meta">Заявка №{{ $application->id }} · {{ $application->submitted_at?->format('d.m.Y H:i') }}</p>
        <h2>{{ trim(implode(' ', array_filter([$data['surname'] ?? '',$data['name'] ?? '',$data['patronym'] ?? '']))) }}</h2>
        <dl>
            <dt>Тип регистрации</dt><dd>{{ \App\Services\PublicRegistrationService::TYPES[$application->request_type] ?? $application->request_type }}</dd>
            <dt>Клиника</dt><dd>{{ $application->clinic?->name ?? 'Частная практика' }}</dd>
            <dt>Специальность</dt><dd>{{ $data['profession'] ?? '—' }}</dd>
            <dt>Email</dt><dd>{{ $application->user?->email }}</dd>
            <dt>Телефон</dt><dd>{{ $data['phone'] ?? '—' }}</dd>
            @if($application->request_type === 'laborant')<dt>Лаборатория</dt><dd>{{ $application->payload['laboratory_id'] ?? 'Будет определена клиникой' }}</dd>@endif
            @if($platform && (in_array($application->status,['manual_review','professional_confirmed'],true) || $platformRechecks[$application->id]))
                @foreach(['birth_at'=>'Дата рождения','snils'=>'СНИЛС','accreditation_number'=>'Номер аккредитации','accreditation_valid_until'=>'Действует до','inn'=>'ИНН','ogrn'=>'ОГРНИП','license_number'=>'Медицинская лицензия','practice_address'=>'Адрес медицинской деятельности','practice_timezone'=>'Часовой пояс','license_valid_until'=>'Срок лицензии (если установлен)'] as $key=>$label)
                    <dt>{{ $label }}</dt><dd>{{ $data[$key] ?? '—' }}</dd>
                @endforeach
            @endif
        </dl>
        @if(in_array($application->request_type,['doctor','private_doctor'],true))
            @if($platform && config('registration_registry.enabled') && \App\Services\RegistrationRegistryReview::canAdmin(auth()->user()) && (int)$application->user_id !== (int)auth()->id())
                <p><a href="{{ route('registration.review.registry.show',['application',$application->id]) }}">Открыть проверки этой заявки →</a></p>
            @endif
            @if(config('registration_registry.approval_required'))
                <p class="meta">До подтверждения необходимы актуальные ручные проверки официальных источников администратором платформы. Если сведения устарели, обратитесь к администрации платформы.</p>
            @endif
        @endif
        <form method="POST" action="{{ route('registration.review.decide',$application->id) }}">@csrf
            @if(config('registration_registry.approval_required') && in_array($application->request_type,['doctor','private_doctor'],true))
                <input type="hidden" name="registry_decision_version" value="{{ \App\Services\RegistrationReviewService::registryDecisionVersion($application) }}">
            @endif
            @if($application->request_type === 'laborant')
                <label>Назначить лабораторию
                    <select name="laboratory_id">
                        <option value="">{{ $application->status === 'clinic_confirmed' ? 'Выберите лабораторию для активации' : 'Подтвердить без активации' }}</option>
                        @foreach(($laboratories->get($application->clinic_id) ?? collect()) as $lab)
                        <option value="{{ $lab->id }}" @selected((int)($application->payload['laboratory_id'] ?? 0) === (int)$lab->id)>{{ $lab->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if($application->request_type === 'private_doctor')<input type="hidden" name="review_version" value="{{ \App\Services\PrivatePracticeRegistration::reviewVersion($application) }}"><p class="meta">Перед подтверждением сверяйте личность врача, ИП, действующую лицензию, разрешённые виды медицинской деятельности и адрес. Проверка выполняется вручную; реквизиты сами по себе не подтверждают право на практику.</p>@endif
            <label><input type="checkbox" name="checked" value="1"> Я проверил необходимые сведения и подтверждающие документы заявителя</label>
            <label for="comment-{{ $application->id }}" class="meta">Комментарий (обязателен при отклонении)</label>
            <textarea id="comment-{{ $application->id }}" name="comment" maxlength="1000" placeholder="Не указывайте медицинские данные и идентификаторы документов."></textarea>
            @if($platformRechecks[$application->id])<p class="meta">Повторная проверка квалификации не активирует врача: требуется новое решение сотрудника выбранной клиники.</p><div class="actions"><button name="decision" value="reconfirm_platform">Повторно подтвердить квалификацию</button></div>@endif
            @if(!$platformRechecks[$application->id] || $clinicDecisions[$application->id])
            <div class="actions"><button name="decision" value="confirm">{{ $application->request_type === 'registrar' ? 'Подтвердить и активировать регистратора' : 'Подтвердить сведения' }}</button>@if($application->status !== 'clinic_confirmed')<button class="reject" name="decision" value="reject">Отклонить</button>@endif</div>
            @endif
        </form>
    </section>
@endforeach
@if($applications->isEmpty())<section class="panel">Нет заявок, ожидающих вашего решения.</section>@endif
{{ $applications->links() }}
<footer><a href="{{ route('main.index') }}">На главную</a></footer>
</main></body></html>
