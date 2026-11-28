<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title>Протокол приёма — печатная копия</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef2f2; color: #202729; font: 14px/1.5 system-ui, sans-serif; }
        .toolbar { max-width: 210mm; margin: 18px auto; padding: 0 16px; display: flex; gap: 14px; align-items: center; flex-wrap: wrap; }
        button { padding: 9px 16px; background: #264943; color: white; border: 0; border-radius: 6px; font: inherit; cursor: pointer; }
        .paper { max-width: 210mm; margin: 0 auto 24px; padding: 15mm; background: white; border: 1px solid #dbe3e2; }
        .heading { border-bottom: 2px solid #264943; padding-bottom: 12px; margin-bottom: 16px; }
        h1 { font-size: 23px; margin: 4px 0; line-height: 1.25; }
        h2 { font-size: 15px; margin: 0 0 4px; break-after: avoid; page-break-after: avoid; }
        p { margin: 4px 0; }
        .muted { color: #53605f; font-size: 12px; }
        .notice { border: 1px solid #b9c6c4; padding: 8px 10px; margin: 14px 0; }
        dl { display: grid; grid-template-columns: minmax(110px, 34%) 1fr; gap: 4px 12px; margin: 12px 0; }
        dt { font-weight: 600; }
        dd { margin: 0; overflow-wrap: anywhere; }
        section { margin: 14px 0; }
        .medical-text { white-space: pre-wrap; overflow-wrap: anywhere; orphans: 3; widows: 3; }
        footer { border-top: 1px solid #b9c6c4; margin-top: 20px; padding-top: 8px; }
        @media (max-width: 600px) { .paper { padding: 18px; } dl { grid-template-columns: 1fr; } dd { margin-bottom: 6px; } }
        @page { size: A4; margin: 15mm; }
        @media print {
            body { background: white; color: black; font-size: 11pt; }
            .toolbar { display: none; }
            .paper { max-width: none; margin: 0; padding: 0; border: 0; }
            .heading, dl { break-inside: avoid; }
        }
    </style>
</head>
<body>
@php
    $patientName = trim(implode(' ', array_filter([$patient->surname, $patient->name, $patient->patronym], static fn ($part) => filled($part))));
    $birthDate = filled($patient->getRawOriginal('birth_at')) ? $patient->birth_at : '—';
    $visitTypeLabel = match ($encounter->visit_type) {
        'initial' => 'Первичный',
        'repeat' => 'Повторный',
        default => 'Не указан',
    };
    $sections = [
        'patient_condition' => 'Состояние пациента',
        'disability_group' => 'Группа инвалидности',
        'disability_details' => 'Сведения об инвалидности',
        'complaints' => 'Жалобы',
        'disease_history' => 'Анамнез заболевания',
        'life_history' => 'Анамнез жизни',
        'social_history' => 'Социальный анамнез',
        'mental_status' => 'Психический статус',
        'diagnosis_code' => 'Код диагноза',
        'diagnosis_title' => 'Диагноз',
        'conclusion' => 'Заключение',
        'recommendations' => 'Рекомендации',
        'service_code' => 'Код услуги',
        'service_name' => 'Наименование услуги',
    ];
@endphp
<div class="toolbar">
    <button type="button" onclick="window.print()">Распечатать</button>
    <span class="muted">Для PDF выберите «Сохранить в PDF» в диалоге печати браузера.</span>
</div>
<main class="paper">
    <header class="heading">
        <p class="muted">НОРХНЕЙМ / МЕДИЦИНСКАЯ КАРТА</p>
        <h1>Протокол приёма</h1>
        <p>{{ $clinic?->name ?? 'Клиника не указана' }}</p>
        <p class="muted">Запись № {{ $record->getKey() }} · Протокол № {{ $encounter->getKey() }}</p>
    </header>
    <p class="notice"><strong>Неподписанная печатная копия.</strong> Представление сохранённой записи, без электронной подписи. Не подтверждает выдачу нового медицинского документа.</p>
    <dl>
        <dt>Пациент</dt><dd>{{ $patientName !== '' ? $patientName : 'Не указан' }}</dd>
        <dt>Дата рождения</dt><dd>{{ $birthDate }}</dd>
        <dt>Назначенное время</dt><dd>{{ $appointmentAt }}</dd>
        <dt>Формат приёма</dt><dd>{{ $appointmentFormatLabel }}</dd>
        <dt>Вид приёма</dt><dd>{{ $visitTypeLabel }}</dd>
        <dt>Врач по записи</dt><dd>{{ $doctorName }}</dd>
        <dt>Явка</dt><dd>Пациент присутствовал</dd>
        <dt>Результат</dt><dd>Консультация состоялась</dd>
    </dl>
    @foreach($sections as $field => $label)
        @if(filled($encounter->getAttribute($field)))
            <section>
                <h2>{{ $label }}</h2>
                <div class="medical-text">{{ $encounter->getAttribute($field) }}</div>
            </section>
        @endif
    @endforeach
    <footer class="muted">Клиническое содержание взято из сохранённого протокола. ФИО и название клиники отображаются по текущим справочным данным, а не по подписанному историческому снимку.</footer>
</main>
</body>
</html>
