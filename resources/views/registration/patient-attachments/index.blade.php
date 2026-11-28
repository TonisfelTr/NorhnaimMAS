@extends('layouts.patient')
@section('title', 'Мои клиники и врачи')
@section('assets')
    <link rel="stylesheet" href="{{ asset('css/patient-attachments.css') }}?v=1">
@endsection
@section('content')
<div class="nh-ap">
    <header class="nh-ap-header">
        <div><div class="nh-ap-eyebrow">Моё лечение</div><h1>Мои клиники и врачи</h1>
        <p>Управляйте прикреплениями, выбирайте лечащего врача и отслеживайте решения клиник.</p></div>
        <a class="nh-ap-btn nh-ap-secondary" href="{{ route('patients.calendar') }}">Записаться на приём</a>
    </header>
    @include('registration.patient-attachments.messages')
    @if(!$hasPatient)
        <section class="nh-ap-card"><h2>Необходимо подтвердить медицинскую карту</h2>
            <p>Для управления прикреплениями к аккаунту должна быть привязана одна подтверждённая карточка пациента.</p>
            <a class="nh-ap-btn" href="{{ route('patients.profile.index') }}">Мой профиль</a>
        </section>
    @else
        <section class="nh-ap-card" aria-labelledby="my-links">
            <h2 id="my-links">Мои прикрепления</h2>
            @forelse($links as $link)
                <div class="nh-ap-item">
                    <div class="nh-ap-grow"><strong>{{ $link->clinic_name }}</strong>
                        @if($link->is_primary && $link->is_active)<span class="nh-ap-muted"> · Основная клиника</span>@endif
                        <p>{{ $link->address }}</p>
                        <p>Лечащий врач: {{ $link->doctor_id ? trim($link->doctor_surname.' '.$link->doctor_name.' '.$link->doctor_patronym) : 'Не назначен' }}</p>
                    </div>
                    <div class="nh-ap-actions">
                        <span class="nh-ap-status {{ $link->is_active ? 'nh-ap-ok' : '' }}">{{ $link->is_active ? 'Прикреплён' : 'Откреплён' }}</span>
                        @if($link->clinic_type === 'outpatient' && !$link->clinic_deleted_at && $link->clinic_registration_status === 'active')
                            <a class="nh-ap-btn nh-ap-secondary" href="{{ route('patients.attachments.index', ['clinic_id'=>$link->clinic_id]) }}#choose-doctor">{{ $link->is_active ? 'Выбрать врача' : 'Прикрепиться снова' }}</a>
                        @endif
                        @if($detachmentEnabled && $link->is_active && $link->clinic_type === 'outpatient')
                            <a class="nh-ap-btn nh-ap-danger" href="{{ route('patients.attachments.preview', $link->clinic_id) }}">Открепиться</a>
                        @endif
                    </div>
                </div>
            @empty
                <p class="nh-ap-muted">Прикреплений к клиникам пока нет.</p>
            @endforelse
            @if($privateLinks->isNotEmpty())
                <h3 class="nh-ap-subtitle">Частная практика</h3>
                @foreach($privateLinks as $link)
                    <div class="nh-ap-item"><div class="nh-ap-grow"><strong>{{ trim($link->doctor_surname.' '.$link->doctor_name.' '.$link->doctor_patronym) }}</strong><p>Частнопрактикующий врач</p></div>
                        <span class="nh-ap-status {{ $link->is_active ? 'nh-ap-ok' : '' }}">{{ $link->is_active ? 'Прикреплён' : 'Откреплён' }}</span></div>
                @endforeach
                <p class="nh-ap-muted">Управление частной практикой остаётся в отдельном разделе.</p>
            @endif
        </section>
        <section class="nh-ap-card">
            <h2>Новая заявка</h2>
            <p>Прикрепление к другой клинике не отменяет ваши действующие прикрепления. Клиника рассмотрит заявку на выбранного врача.</p>
            <form method="GET" action="{{ route('patients.attachments.index') }}" class="nh-ap-search">
                <label for="ap-clinic-search">Название или адрес клиники</label>
                <div class="nh-ap-inline"><input id="ap-clinic-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Найти клинику"><button class="nh-ap-btn" type="submit">Найти</button></div>
            </form>
            <div class="nh-ap-catalogue">
                @forelse($clinics as $clinic)
                    <a class="nh-ap-choice {{ $selectedClinic && (int)$selectedClinic->id === (int)$clinic->id ? 'nh-ap-selected' : '' }}" href="{{ route('patients.attachments.index', ['clinic_id'=>$clinic->id,'q'=>$search]) }}#choose-doctor">
                        <strong>{{ $clinic->name }}</strong><span>{{ $clinic->address }}</span>
                    </a>
                @empty
                    <p class="nh-ap-muted">Клиники не найдены.</p>
                @endforelse
            </div>
            @include('registration.patient-attachments.pagination', ['pager'=>$clinics])
            @if($selectedClinic)
                <div id="choose-doctor" class="nh-ap-section">
                    <h3>Выберите врача: {{ $selectedClinic->name }}</h3>
                    <form method="GET" action="{{ route('patients.attachments.index') }}#choose-doctor" class="nh-ap-search">
                        <input type="hidden" name="clinic_id" value="{{ $selectedClinic->id }}"><input type="hidden" name="q" value="{{ $search }}">
                        <label for="ap-doctor-search">Фамилия, имя или специальность</label>
                        <div class="nh-ap-inline"><input id="ap-doctor-search" name="doctor_q" value="{{ $doctorSearch }}" maxlength="100"><button class="nh-ap-btn nh-ap-secondary" type="submit">Найти врача</button></div>
                    </form>
                    @if($doctors->isNotEmpty())
                        <form method="POST" action="{{ route('patients.attachments.submit') }}" class="nh-ap-form">
                            @csrf
                            <input type="hidden" name="clinic_id" value="{{ $selectedClinic->id }}">
                            <fieldset><legend class="nh-ap-muted">Выбранный лечащий врач</legend>
                                @foreach($doctors as $doctor)
                                    <label class="nh-ap-radio"><input type="radio" name="doctor_id" value="{{ $doctor->id }}" required>
                                        <span><strong>{{ trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym) }}</strong><span class="nh-ap-muted">{{ $doctor->profession }}</span></span>
                                    </label>
                                @endforeach
                            </fieldset>
                            <label class="nh-ap-check"><input type="checkbox" name="accept_attachment" value="1" required><span>Я подтверждаю выбор клиники и врача и направляю заявку на прикрепление. До её подтверждения новые клинические права не предоставляются.</span></label>
                            <button type="submit" class="nh-ap-btn">Отправить заявку</button>
                        </form>
                    @else
                        <p class="nh-ap-muted">На этой странице нет доступных для прикрепления врачей. Уточните поиск или перейдите к следующей странице.</p>
                    @endif
                    @include('registration.patient-attachments.pagination', ['pager'=>$doctors])
                </div>
            @endif
        </section>
        <section class="nh-ap-card"><h2>История заявок</h2>
            @forelse($requests as $row)
                <div class="nh-ap-item"><div class="nh-ap-grow"><strong>{{ $row->clinic_name }}</strong>
                    <p>{{ trim($row->doctor_surname.' '.$row->doctor_name.' '.$row->doctor_patronym) }}</p><small class="nh-ap-muted">Заявка №{{ $row->id }} · {{ $row->created_at }}</small></div>
                    <div class="nh-ap-actions"><span class="nh-ap-status {{ $row->status === 'approved' ? 'nh-ap-ok' : '' }}">{{ $statuses[$row->status] ?? 'Неизвестный статус' }}</span>
                        @if($row->status === 'pending')
                            <form method="POST" action="{{ route('patients.attachments.withdraw', $row->id) }}">@csrf<button class="nh-ap-btn nh-ap-secondary" type="submit">Отозвать</button></form>
                        @endif
                    </div>
                </div>
            @empty
                <p class="nh-ap-muted">Вы пока не отправляли заявки.</p>
            @endforelse
            @include('registration.patient-attachments.pagination', ['pager'=>$requests])
        </section>
    @endif
</div>
@endsection
