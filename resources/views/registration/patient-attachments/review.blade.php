<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer">
<title>Заявки на прикрепление — Норхнейм</title><link rel="stylesheet" href="{{ asset('css/patient-attachments.css') }}?v=1"></head>
<body class="nh-ap-standalone"><main class="nh-ap">
    <header class="nh-ap-header"><div><div class="nh-ap-eyebrow">Кабинет администратора клиники</div><h1>Заявки на прикрепление</h1><p>Рассматривайте заявки пациентов только в рамках вашей клиники. Медицинские документы в этом разделе недоступны.</p></div><a class="nh-ap-btn nh-ap-secondary" href="{{ route('registration.review.index') }}">К заявкам регистрации</a></header>
    @include('registration.patient-attachments.messages')
    <section class="nh-ap-card"><h2>Клиника</h2>
        @forelse($clinics as $clinic)
            <a class="nh-ap-choice {{ $selectedClinic && (int)$selectedClinic->id === (int)$clinic->id ? 'nh-ap-selected' : '' }}" href="{{ route('registration.attachments.index', ['clinic_id'=>$clinic->id]) }}"><strong>{{ $clinic->name }}</strong><span>{{ $clinic->address }}</span></a>
        @empty
            <p class="nh-ap-muted">У вас нет действующих полномочий в амбулаторных клиниках.</p>
        @endforelse
    </section>
    @if($selectedClinic)
        <section class="nh-ap-card"><h2>{{ $selectedClinic->name }} — заявки</h2>
            @forelse($requests as $row)
                <article class="nh-ap-item"><div class="nh-ap-grow"><small class="nh-ap-muted">Заявка №{{ $row->id }} · {{ $row->created_at }}</small>
                    @if($row->status === 'pending')
                        <h3>{{ trim($row->surname.' '.$row->name.' '.$row->patronym) }}</h3>
                        <p>Дата рождения: {{ $row->birth_at }}</p>
                    @endif
                    <p>Выбранный врач: {{ trim($row->doctor_surname.' '.$row->doctor_name.' '.$row->doctor_patronym) }}</p></div>
                    <div class="nh-ap-actions"><span class="nh-ap-status {{ $row->status === 'approved' ? 'nh-ap-ok' : '' }}">{{ $statuses[$row->status] ?? 'Неизвестный статус' }}</span>
                        @if($row->status === 'pending')
                            <form method="POST" action="{{ route('registration.attachments.approve', $row->id) }}">@csrf<button type="submit" class="nh-ap-btn">Подтвердить</button></form>
                            <form method="POST" action="{{ route('registration.attachments.reject', $row->id) }}">@csrf<button type="submit" class="nh-ap-btn nh-ap-secondary">Отклонить</button></form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="nh-ap-muted">Заявок пока нет.</p>
            @endforelse
            @include('registration.patient-attachments.pagination', ['pager'=>$requests])
        </section>
    @endif
</main></body></html>
