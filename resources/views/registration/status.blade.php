<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Статус регистрации — Норхнейм</title>
@include('registration.styles')</head><body><main class="shell">
    <div class="brand">НОРХНЕЙМ / ЛИЧНЫЙ КАБИНЕТ</div>
    <h1>Статус регистрации</h1>
    @if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
    @if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @php
        $labels = \App\Services\PublicRegistrationService::TYPES;
        $states = [
            'pending'=>'Подтвердите электронную почту','draft'=>'Заполните сведения о медицинской организации',
            'manual_review'=>'Ожидается проверка платформой','awaiting_clinic'=>'Ожидается подтверждение клиники',
            'clinic_confirmed'=>'Клиника подтвердила заявку. Ожидается активация профессионального кабинета.',
            'professional_confirmed'=>'Профессиональная проверка пройдена. Ожидается активация кабинета.',
            'approved'=>'Регистрация подтверждена','rejected'=>'Регистрация отклонена',
        ];
    @endphp
    <section class="panel"><p class="meta">Заявка №{{ $application->id }} · {{ $application->submitted_at?->format('d.m.Y H:i') }}</p>
        <h2>{{ $labels[$application->request_type] ?? $application->request_type }}</h2>
        <p>{{ $states[$application->status] ?? 'Заявка находится на рассмотрении' }}</p>
        @if($application->status === 'rejected' && $application->review_comment)<p>{{ $application->review_comment }}</p>@endif
        @if(!auth()->user()->hasVerifiedEmail())
            <p class="meta">Письмо направляется на {{ auth()->user()->email }}. Откройте ссылку, войдя в этот аккаунт.</p>
            <form method="POST" action="{{ route('registration.resend') }}">@csrf<button>Отправить письмо повторно</button></form>
        @elseif($application->request_type === 'clinic' && $application->status === 'draft')
            <a class="btn" href="{{ route('organizations.create') }}">Заполнить сведения о клинике и лицензии</a>
        @elseif($application->request_type === 'clinic' && $application->clinic_id && $application->status === 'approved')
            @if(!empty($clinicSettingsId))
                <a class="btn" href="{{ route('doctors.settings.index', ['clinic_id' => $clinicSettingsId]) }}">Настройки клиники</a>
                <a class="btn" href="{{ route('registration.review.index') }}">Заявки сотрудников</a>
                @if(\App\Services\OrganizationSiteRegistration::enabled())<a class="btn" href="{{ route('registration.sites.index') }}">Дополнительные площадки</a>@endif
            @endif
            @if(config('patient_attachments.enabled') === true && app(\App\Services\PatientClinicAttachmentRequests::class)->canReviewPortal(auth()->user()))
                <a class="btn" href="{{ route('registration.attachments.index') }}">Заявки на прикрепление</a>
            @endif
        @elseif($application->request_type === 'private_doctor' && in_array($application->status,['manual_review','professional_confirmed'],true))
            @include('registration.private.details')
        @elseif($application->status === 'approved' && $application->request_type === 'private_doctor')
            <a class="btn" href="{{ route('registration.private.index') }}">Перейти в кабинет частного врача</a>
            <p class="meta">Профиль, рабочие часы, прикреплённые пациенты и предстоящие записи. Онлайн-запись доступна после включения в кабинете. Клинические функции подключаются отдельно.</p>
        @elseif($application->status === 'approved' && $application->request_type === 'doctor')
            <a class="btn" href="{{ route('registration.doctor.index') }}">Перейти в кабинет врача</a>
            <p class="meta">Доступны профиль, прикреплённые пациенты и предстоящие записи. Остальные клинические функции подключаются отдельно.</p>
        @elseif($application->status === 'approved' && $application->request_type === 'registrar')
            <a class="btn" href="{{ route('registration.registrar.index') }}">Перейти в кабинет регистратора</a>
            <p class="meta">Расписание и запись прикреплённых пациентов в пределах действующих полномочий.</p>
        @elseif($application->status === 'approved' && $application->request_type === 'laborant')
            <a class="btn" href="{{ route('registration.laboratory.index') }}">Перейти в лабораторный кабинет</a>
        @elseif($application->status === 'approved' && $application->request_type === 'patient')
            <a class="btn" href="{{ route('patients.dashboard') }}">Перейти в кабинет пациента</a>
            <p class="meta">Привязка к медицинской карте выполняется отдельно после подтверждения личности.</p>
        @endif
        @if($application->status === 'approved' && in_array($application->request_type, ['doctor', 'private_doctor'], true) && !empty($clinicSettingsId))
            <a class="btn" href="{{ route('doctors.settings.index', ['clinic_id' => $clinicSettingsId]) }}">Настройки клиники</a>
        @endif
        @if($application->status === 'approved' && in_array($application->request_type,['doctor','private_doctor'],true) && \App\Services\DoctorClinicMembershipService::enabled())
            <a class="btn" href="{{ route('registration.memberships.index') }}">Дополнительные места работы</a>
        @endif
        @if(config('patient_identity_review.enabled') === true && app(\App\Services\PatientIdentityReviewAccess::class)->canOpenPortal(auth()->user()))
            <a class="btn" href="{{ route('registration.identity-review.index') }}">Проверка личности пациентов</a>
        @endif
    </section>
    <footer><a href="{{ route('actions.logout') }}">Выйти из аккаунта</a></footer>
</main></body></html>
