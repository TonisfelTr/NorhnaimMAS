@extends('doctors.settings')

@section('settings-title', 'Прайс-лист')

@section('assets')
    @parent
    <style>
        .pricelist-page { --pricelist-accent:#078c9b; --pricelist-soft:#e9f8fa; }
        .pricelist-page .settings-container { width:min(1420px,100%); }
        .pricelist-toolbar { display:flex; flex-wrap:wrap; align-items:flex-start; justify-content:space-between; gap:14px; margin-bottom:18px; }
        .pricelist-context { display:inline-flex; align-items:center; gap:7px; padding:7px 11px; border:1px solid #cce8eb; border-radius:999px; background:var(--pricelist-soft); color:#075f6b; font-size:12px; font-weight:800; }
        .pricelist-mode-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
        .pricelist-mode-option { display:flex; gap:12px; align-items:flex-start; padding:15px; border:1px solid #dce5e9; border-radius:14px; background:#fff; cursor:pointer; }
        .pricelist-mode-option:has(input:checked) { border-color:#078c9b; background:#f2fbfc; box-shadow:0 0 0 2px #078c9b18; }
        .pricelist-mode-option input { margin-top:4px; accent-color:#078c9b; }
        .pricelist-mode-option strong { display:block; color:#1f2937; font-size:13px; }
        .pricelist-mode-option small { display:block; margin-top:4px; color:#6b7280; font-size:11px; line-height:1.45; }
        .pricelist-admin-tools { display:flex; flex-wrap:wrap; align-items:end; gap:12px; }
        .pricelist-admin-tools .settings-field { min-width:min(360px,100%); flex:1; }
        .pricelist-table-wrap { overflow-x:auto; }
        .pricelist-table { width:100%; min-width:760px; border-collapse:separate; border-spacing:0; }
        .pricelist-table th { padding:11px 12px; border-bottom:1px solid #e5ebef; color:#64748b; background:#f8fafc; font-size:11px; font-weight:800; text-align:left; white-space:nowrap; }
        .pricelist-table td { padding:9px 8px; border-bottom:1px solid #edf1f4; vertical-align:middle; }
        .pricelist-table tr:last-child td { border-bottom:0; }
        .pricelist-table .settings-control { min-height:40px; }
        .pricelist-table .price-input { text-align:right; font-variant-numeric:tabular-nums; }
        .pricelist-remove { display:inline-grid; width:36px; height:36px; place-items:center; border:1px solid #f1d2d2; border-radius:10px; background:#fff7f7; color:#b42318; cursor:pointer; }
        .pricelist-remove:hover { background:#feecec; }
        .pricelist-readonly-row { display:flex; justify-content:space-between; gap:18px; padding:12px 4px; border-bottom:1px solid #edf1f4; }
        .pricelist-readonly-row:last-child { border-bottom:0; }
        .pricelist-readonly-name { min-width:0; }
        .pricelist-readonly-name strong { display:block; color:#263746; font-size:13px; }
        .pricelist-readonly-name small { color:#7b8794; font-size:11px; }
        .pricelist-readonly-price { flex:none; text-align:right; font-size:13px; font-weight:800; font-variant-numeric:tabular-nums; white-space:nowrap; }
        .pricelist-readonly-price del { margin-right:6px; color:#94a3b8; font-size:11px; font-weight:500; }
        .pricelist-notice { margin-bottom:16px; padding:13px 15px; border:1px solid #d8e9ed; border-radius:13px; background:#f2fafb; color:#42616a; font-size:12px; line-height:1.55; }
        .pricelist-empty { padding:34px 20px; border:1px dashed #cbd5e1; border-radius:15px; background:#f8fafc; color:#64748b; text-align:center; }
        .pricelist-empty strong { display:block; margin-bottom:5px; color:#334155; }
        @media(max-width:720px) { .pricelist-mode-grid { grid-template-columns:1fr; } .pricelist-toolbar { flex-direction:column; } }
    </style>
@endsection

@section('sub-main')
    <main class="settings-page pricelist-page">
        <div class="settings-container">
            <header class="settings-page-header">
                <div>
                    <h1 class="settings-page-title">{{ $pricelistTitle }}</h1>
                    <p class="settings-page-description">
                        @if($isPrivatePractice)
                            Укажите услуги и стоимость приёма в вашей частной практике.
                        @elseif($mode === \App\Models\Clinic::PRICELIST_MODE_COMMON)
                            Единый перечень услуг и цен, который действует для всех врачей клиники.
                        @else
                            Индивидуальный перечень услуг и цен выбранного врача в этой клинике.
                        @endif
                    </p>
                </div>
                <span class="pricelist-context">
                    <i class="bi {{ $isPrivatePractice ? 'bi-person-badge' : 'bi-hospital' }}" aria-hidden="true"></i>
                    {{ $isPrivatePractice ? 'Частная практика' : $clinic->name }}
                </span>
            </header>

            @if(session('success'))
                <div class="settings-info-box mb-3" role="status">
                    <span class="settings-info-box__icon"><i class="bi bi-check2-circle"></i></span>
                    <div>{{ session('success') }}</div>
                </div>
            @endif

            @if($errors->any())
                <div class="alert alert-danger" role="alert">
                    <strong>Не удалось сохранить прайс-лист.</strong>
                    <ul class="mb-0 mt-2">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            @if(!$isPrivatePractice && $canManageAll)
                <section class="settings-panel mb-3">
                    <div class="settings-panel__header">
                        <div class="settings-panel__title-wrap">
                            <h2 class="settings-panel__title">Модель ценообразования</h2>
                            <div class="settings-panel__subtitle">Клиника самостоятельно выбирает, как формируются цены.</div>
                        </div>
                    </div>
                    <div class="settings-panel__body">
                        <form method="POST" action="{{ route('doctors.settings.pricelist.mode', ['clinic_id' => $clinic->id]) }}">
                            @csrf
                            <input type="hidden" name="clinic_id" value="{{ $clinic->id }}">
                            <div class="pricelist-mode-grid">
                                <label class="pricelist-mode-option">
                                    <input type="radio" name="pricelist_mode" value="common" @checked($mode === \App\Models\Clinic::PRICELIST_MODE_COMMON)>
                                    <span>
                                        <strong>Общий прайс клиники</strong>
                                        <small>Клиника задаёт единые цены. Врачи видят прайс, но не редактируют его.</small>
                                    </span>
                                </label>
                                <label class="pricelist-mode-option">
                                    <input type="radio" name="pricelist_mode" value="individual" @checked($mode === \App\Models\Clinic::PRICELIST_MODE_INDIVIDUAL)>
                                    <span>
                                        <strong>Индивидуальные прайсы врачей</strong>
                                        <small>Клиника разрешает врачам создавать личные прайсы. Ссылка появится в боковом меню врача; администратор клиники может редактировать любой прайс.</small>
                                    </span>
                                </label>
                            </div>
                            <div class="settings-actions">
                                <button class="settings-button settings-button--primary" type="submit">
                                    <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Сохранить режим
                                </button>
                            </div>
                        </form>
                    </div>
                </section>
            @endif

            @if(!$isPrivatePractice && $mode === \App\Models\Clinic::PRICELIST_MODE_INDIVIDUAL && $canManageAll)
                <section class="settings-panel mb-3">
                    <div class="settings-panel__body">
                        <form method="GET" action="{{ route('doctors.settings.pricelist') }}" class="pricelist-admin-tools">
                            <input type="hidden" name="clinic_id" value="{{ $clinic->id }}">
                            <div class="settings-field">
                                <label class="settings-label" for="pricelistDoctor">Врач</label>
                                <select class="settings-control" id="pricelistDoctor" name="doctor_id" required>
                                    <option value="">Выберите врача</option>
                                    @foreach($availableDoctors as $availableDoctor)
                                        <option value="{{ $availableDoctor->id }}" @selected((int) ($selectedDoctor?->id ?? 0) === (int) $availableDoctor->id)>
                                            {{ trim($availableDoctor->surname . ' ' . $availableDoctor->name . ' ' . $availableDoctor->patronym) }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <button class="settings-button settings-button--secondary" type="submit">
                                <i class="bi bi-person-lines-fill" aria-hidden="true"></i> Открыть прайс врача
                            </button>
                        </form>
                    </div>
                </section>
            @endif

            @if(!$canEdit)
                <div class="pricelist-notice" role="note">
                    @if($mode === \App\Models\Clinic::PRICELIST_MODE_COMMON)
                        Используется общий прайс клиники. Изменять его может администратор клиники.
                    @else
                        Вы можете редактировать только собственный прайс. Администратор клиники имеет доступ к прайсам всех врачей.
                    @endif
                </div>
            @endif

            @if($mode === \App\Models\Clinic::PRICELIST_MODE_INDIVIDUAL && !$isPrivatePractice && !$selectedDoctor)
                <div class="pricelist-empty">
                    <strong>Нет доступных врачей</strong>
                    В клинике пока нет врачей с действующей связью. Добавьте врача в состав клиники, чтобы создать его прайс.
                </div>
            @else
                <section class="settings-panel">
                    <div class="settings-panel__header">
                        <div class="settings-panel__title-wrap">
                            <h2 class="settings-panel__title">
                                @if($mode === \App\Models\Clinic::PRICELIST_MODE_COMMON)
                                    Услуги и цены клиники
                                @elseif($isPrivatePractice)
                                    Услуги и цены врача
                                @else
                                    Услуги и цены: {{ trim($selectedDoctor->surname . ' ' . $selectedDoctor->name . ' ' . $selectedDoctor->patronym) }}
                                @endif
                            </h2>
                            <div class="settings-panel__subtitle">Цена указывается в рублях. Нулевая цена означает бесплатную услугу.</div>
                        </div>
                        @if($canEdit)
                            <span class="badge bg-light text-dark">Редактирование</span>
                        @else
                            <span class="badge bg-light text-dark">Только просмотр</span>
                        @endif
                    </div>
                    <div class="settings-panel__body">
                        @if($canEdit)
                            <form method="POST" action="{{ route('doctors.settings.pricelist.save', $pricelistNavigationParameters) }}" id="doctorPricelistForm">
                                @csrf
                                @if($clinic)<input type="hidden" name="clinic_id" value="{{ $clinic->id }}">@endif
                                @if($selectedDoctor && $mode === \App\Models\Clinic::PRICELIST_MODE_INDIVIDUAL)
                                    <input type="hidden" name="doctor_id" value="{{ $selectedDoctor->id }}">
                                @endif
                                <div class="pricelist-table-wrap">
                                    <table class="pricelist-table">
                                        <thead>
                                            <tr>
                                                <th style="width:22%">Группа</th>
                                                <th>Наименование услуги</th>
                                                <th style="width:15%">Цена, ₽</th>
                                                <th style="width:17%">Цена со скидкой, ₽</th>
                                                <th style="width:54px"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="pricelistRows">
                                            @forelse($items as $index => $item)
                                                <tr data-pricelist-row>
                                                    <td><input class="settings-control" name="items[{{ $index }}][group]" value="{{ $item->group }}" maxlength="120" placeholder="Например, консультации"></td>
                                                    <td>
                                                        <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item->id }}">
                                                        <input class="settings-control" name="items[{{ $index }}][name]" value="{{ $item->name }}" maxlength="255" required placeholder="Название услуги">
                                                    </td>
                                                    <td><input class="settings-control price-input" type="number" name="items[{{ $index }}][price]" value="{{ $item->price }}" min="0" max="999999999" step="1" required></td>
                                                    <td><input class="settings-control price-input" type="number" name="items[{{ $index }}][discount_price]" value="{{ $item->discount_price }}" min="0" max="999999999" step="1" placeholder="0"></td>
                                                    <td><button class="pricelist-remove" type="button" data-remove-row aria-label="Удалить услугу"><i class="bi bi-trash"></i></button></td>
                                                </tr>
                                            @empty
                                                <tr data-pricelist-row>
                                                    <td><input class="settings-control" name="items[0][group]" maxlength="120" placeholder="Например, консультации"></td>
                                                    <td><input class="settings-control" name="items[0][name]" maxlength="255" required placeholder="Название услуги"></td>
                                                    <td><input class="settings-control price-input" type="number" name="items[0][price]" value="0" min="0" max="999999999" step="1" required></td>
                                                    <td><input class="settings-control price-input" type="number" name="items[0][discount_price]" value="0" min="0" max="999999999" step="1" placeholder="0"></td>
                                                    <td><button class="pricelist-remove" type="button" data-remove-row aria-label="Удалить услугу"><i class="bi bi-trash"></i></button></td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <template id="pricelistRowTemplate">
                                    <tr data-pricelist-row>
                                        <td><input class="settings-control" name="items[__INDEX__][group]" maxlength="120" placeholder="Например, консультации"></td>
                                        <td><input class="settings-control" name="items[__INDEX__][name]" maxlength="255" required placeholder="Название услуги"></td>
                                        <td><input class="settings-control price-input" type="number" name="items[__INDEX__][price]" value="0" min="0" max="999999999" step="1" required></td>
                                        <td><input class="settings-control price-input" type="number" name="items[__INDEX__][discount_price]" value="0" min="0" max="999999999" step="1" placeholder="0"></td>
                                        <td><button class="pricelist-remove" type="button" data-remove-row aria-label="Удалить услугу"><i class="bi bi-trash"></i></button></td>
                                    </tr>
                                </template>
                                <div class="settings-actions" style="justify-content:space-between">
                                    <button class="settings-button settings-button--secondary" type="button" data-add-pricelist-row>
                                        <i class="bi bi-plus-lg" aria-hidden="true"></i> Добавить услугу
                                    </button>
                                    <button class="settings-button settings-button--primary" type="submit">
                                        <i class="bi bi-check2" aria-hidden="true"></i> Сохранить прайс-лист
                                    </button>
                                </div>
                            </form>
                        @else
                            @forelse($items->groupBy('group') as $group => $services)
                                @if($group)<h3 class="h6 mt-3 mb-2">{{ $group }}</h3>@endif
                                @foreach($services as $item)
                                    <div class="pricelist-readonly-row">
                                        <div class="pricelist-readonly-name"><strong>{{ $item->name }}</strong></div>
                                        <div class="pricelist-readonly-price">
                                            @if($item->discount_price > 0 && $item->discount_price < $item->price)
                                                <del>{{ number_format($item->price, 0, ',', ' ') }} ₽</del>
                                                {{ number_format($item->discount_price, 0, ',', ' ') }} ₽
                                            @else
                                                {{ $item->price > 0 ? number_format($item->price, 0, ',', ' ') . ' ₽' : 'Бесплатно' }}
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            @empty
                                <div class="pricelist-empty"><strong>Прайс-лист пока пуст</strong>Услуги и цены ещё не добавлены.</div>
                            @endforelse
                        @endif
                    </div>
                </section>
            @endif
        </div>
    </main>

    @if($canEdit)
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const rows = document.getElementById('pricelistRows');
                const template = document.getElementById('pricelistRowTemplate');
                const addButton = document.querySelector('[data-add-pricelist-row]');
                if (!rows || !template || !addButton) return;

                let nextIndex = {{ $items->count() }};
                addButton.addEventListener('click', function () {
                    const html = template.innerHTML.replaceAll('__INDEX__', String(nextIndex++));
                    rows.insertAdjacentHTML('beforeend', html);
                });

                rows.addEventListener('click', function (event) {
                    const button = event.target.closest('[data-remove-row]');
                    if (!button) return;
                    const row = button.closest('[data-pricelist-row]');
                    if (row) row.remove();
                });
            });
        </script>
    @endif
@endsection
