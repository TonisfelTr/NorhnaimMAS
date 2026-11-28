@extends('layouts.patient')
@section('title', 'Открепление от клиники')
@section('assets')
    <link rel="stylesheet" href="{{ asset('css/patient-attachments.css') }}?v=1">
@endsection
@section('content')
<div class="nh-ap"><header class="nh-ap-header"><div><div class="nh-ap-eyebrow">Мои клиники и врачи</div><h1>Открепление от клиники</h1><p>{{ $clinic->name }}</p></div><a class="nh-ap-btn nh-ap-secondary" href="{{ route('patients.attachments.index') }}">Вернуться</a></header>
    @include('registration.patient-attachments.messages')
    <section class="nh-ap-card">
        <h2>Что изменится</h2><p>Прикрепление к этой клинике будет прекращено. История медицинской помощи и другие прикрепления сохранятся. Старые приглашения на видеоконсультации в Норхнейм будут отозваны.</p>
        @if($plan['blockers'] !== [])
            <div class="nh-ap-message nh-ap-message-error" role="alert"><strong>Самостоятельное открепление пока невозможно</strong><p>Свяжитесь с клиникой для урегулирования следующих приёмов:</p>
                @foreach($plan['blockers'] as $item)<p>Приём №{{ $item['record_id'] }} — {{ $blockerLabels[$item['reason']] ?? 'Требуется проверка клиникой' }}</p>@endforeach
            </div>
        @else
            <h3>Будущие записи, которые будут отменены</h3>
            @forelse($plan['cancellable'] as $item)
                <div class="nh-ap-item"><strong>{{ $item['label'] }}</strong><span>{{ $item['format'] === 'telemedicine' ? 'Телемедицина' : 'Очный приём' }} · {{ $item['duration_minutes'] }} мин. · №{{ $item['record_id'] }}</span></div>
            @empty
                <p>Будущих записей, подлежащих отмене, нет.</p>
            @endforelse
            <p class="nh-ap-muted">Часовой пояс: {{ $timezone }}</p>
            <form method="POST" action="{{ route('patients.attachments.detach', $clinic->id) }}" class="nh-ap-form">
                @csrf
                <input type="hidden" name="confirmation_token" value="{{ $plan['confirmation_token'] }}">
                <label class="nh-ap-check"><input type="checkbox" name="confirm_detachment" value="1" required><span>Подтверждаю открепление от этой клиники и отмену всех будущих записей, перечисленных выше.</span></label>
                <button type="submit" class="nh-ap-btn nh-ap-danger-solid">Подтвердить открепление</button>
            </form>
        @endif
    </section>
</div>
@endsection
