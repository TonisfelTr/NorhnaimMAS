<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Проверка реестров — Норхнейм</title>@include('registration.styles')</head>
<body><main class="shell">
<div class="brand">НОРХНЕЙМ / УПРАВЛЕНИЕ ДОСТУПОМ</div>
<h1>Проверка регистрационных сведений</h1>
<p><a href="{{ route('registration.review.index') }}">← Заявки на регистрацию</a></p>
<p class="notice">Раздел фиксирует результаты проверки. Он не активирует аккаунты, не подтверждает лицензию автоматически и не подключён напрямую к государственным реестрам.</p>
@if(session('success'))<p class="notice">{{ session('success') }}</p>@endif
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@if(!isset($subject))
@if(config('registration_registry.monitoring_enabled'))
<p><a class="btn" href="{{ route('registration.review.registry.monitoring') }}">Контроль действующих врачей и организаций</a></p>
@endif
<section class="panel"><h2>Врачи и частная практика</h2>
@forelse($applications as $item)
<p><a href="{{ route('registration.review.registry.show',['application',$item->id]) }}">Заявка №{{ $item->id }} — {{ $item->request_type === 'private_doctor' ? 'Частный врач' : 'Врач клиники' }}</a></p>
@empty<p>Нет заявок на проверке.</p>@endforelse
{{ $applications->appends(request()->except('applications_page'))->links() }}</section>
<section class="panel"><h2>Медицинские организации</h2>
@forelse($organizations as $item)
<p><a href="{{ route('registration.review.registry.show',['organization',$item->id]) }}">№{{ $item->id }} — {{ $item->name }}</a></p>
@empty<p>Нет организаций на проверке.</p>@endforelse
{{ $organizations->appends(request()->except('organizations_page'))->links() }}</section>
@else
<p><a href="{{ route('registration.review.registry.index') }}">← Все проверки</a></p>
<section class="panel"><h2>{{ $subject['type'] === 'organization' ? 'Организация' : 'Заявка врача' }} №{{ $subject['id'] }}</h2>
<dl>@foreach(['name'=>'Имя / наименование','surname'=>'Фамилия','patronym'=>'Отчество','birth_at'=>'Дата рождения','profession'=>'Специальность','organization_type'=>'Тип организации','inn'=>'ИНН','ogrn'=>'ОГРН / ОГРНИП','kpp'=>'КПП','legal_address'=>'Юридический адрес','accreditation_number'=>'Номер аккредитации','accreditation_valid_until'=>'Срок аккредитации','license_number'=>'Номер лицензии','license_valid_until'=>'Срок лицензии','practice_address'=>'Адрес практики'] as $field=>$label)
@if(array_key_exists($field,$subject['display']))<dt>{{ $label }}</dt><dd>{{ $subject['display'][$field] ?? '—' }}</dd>@endif
@endforeach</dl>
@foreach($subject['licenses'] as $license)<p>Лицензия: {{ $license->license_number }} · реестровый номер: {{ $license->registry_number ?? '—' }} · орган: {{ $license->issuer ?? '—' }} · выдана: {{ $license->issued_at ?? '—' }} · до: {{ $license->valid_until ?? '—' }}</p>@endforeach
@foreach($subject['places'] as $place)<p>Место деятельности (лицензия ID {{ $place->medical_organization_license_id }}): {{ $place->activity_address }}<br>Виды деятельности: {{ $place->activity_types }}</p>@endforeach
</section>
<section class="panel"><h2>Официальные источники</h2>
@foreach($subject['sources'] as $source)
@php($item = \App\Services\RegistrationRegistryReview::SOURCES[$source])
<p><a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer">{{ $item['label'] }}</a></p>
@endforeach
<p class="meta">Для ФРМР требуется разрешённый доступ работодателя либо выписка. Для ФРДО проверяется конкретный документ об образовании; его реквизиты необходимо запросить отдельно. Не копируйте СНИЛС и медицинские данные в комментарии.</p></section>
@if($subject['editable'])
<section class="panel"><h2>Готовность к одобрению</h2>
<p class="meta">{{ config('registration_registry.approval_required') ? 'Обязательная проверка включена.' : 'Обязательная проверка выключена: список информационный.' }} Ручные подтверждения действуют для текущих реквизитов в течение {{ \App\Services\RegistrationRegistryReview::APPROVAL_MAX_AGE_DAYS }} дней. Сверка XML или архива не заменяет ручную проверку.</p>
@foreach($approvalChecklist as $source=>$check)
<p><strong>{{ \App\Services\RegistrationRegistryReview::SOURCES[$source]['label'] }}</strong><br>{{ $check['ready'] ? 'Ручная проверка актуальна (№'.$check['check_id'].')' : $check['reason'] }}</p>
@endforeach
<p class="meta">Этот список не присваивает статус действующей лицензии или аккредитации и не отменяет отдельное решение администратора.</p>
@if(config('registration_registry.approval_required') && $subject['request_type'] === 'doctor' && in_array($subject['status'],['awaiting_clinic','clinic_confirmed'],true))
<form method="POST" action="{{ route('registration.review.decide',$subject['id']) }}">@csrf
<input type="hidden" name="decision" value="reconfirm_platform">
<input type="hidden" name="registry_decision_version" value="{{ $subject['decision_version'] }}">
<label><input type="checkbox" name="checked" value="1" required> Повторно проверил квалификацию врача и текущие реквизиты заявки.</label>
<button>Повторно подтвердить платформой</button>
<p class="meta">Используйте при изменении реквизитов или если прежнее решение было принято до включения обязательной проверки. После решения потребуется подтверждение клиники.</p></form>
@endif
</section>
@if(in_array('fns',$subject['sources'],true))
@if(config('registration_registry.archive_enabled'))
<section class="panel"><h2>Сверка с серверным архивом ФНС</h2>
<p>Проверяется один заранее размещённый администратором инфраструктуры ZIP соответствующего реестра. Поиск не обращается к ФНС и не подтверждает подлинность, полноту архива, статус деятельности или медицинскую лицензию. Отсутствие совпадения не означает отсутствия в государственном реестре.</p>
<form method="POST" action="{{ route('registration.review.registry.archive',[$subject['type'],$subject['id']]) }}">@csrf
<input type="hidden" name="fingerprint" value="{{ $subject['fingerprint'] }}">
<button>Сверить с серверным архивом</button></form></section>
@endif
<section class="panel"><h2>Сопоставление ИНН и ОГРН по XML ФНС</h2>
<p>Загрузите распакованный интеграционный файл EGRUL/EGRIP с официального ресурса ФНС (до 2 МБ). Сопоставление выполняется локально. Оно не проверяет подпись, статус деятельности, имя владельца, адрес или лицензию. Отсутствие записи в файле не означает отсутствия в реестре.</p>
<p><a href="https://www.nalog.gov.ru/rn77/service/egrip2/" target="_blank" rel="noopener noreferrer">Официальный интеграционный сервис ФНС</a></p>
<form method="POST" enctype="multipart/form-data" action="{{ route('registration.review.registry.xml',[$subject['type'],$subject['id']]) }}">@csrf
<input type="hidden" name="fingerprint" value="{{ $subject['fingerprint'] }}">
<label>XML <input type="file" name="xml" accept=".xml,text/xml,application/xml" required></label><button>Сопоставить реквизиты</button></form></section>
@endif
<section class="panel"><h2>Результат ручной проверки</h2>
<form method="POST" action="{{ route('registration.review.registry.manual',[$subject['type'],$subject['id']]) }}">@csrf
<input type="hidden" name="fingerprint" value="{{ $subject['fingerprint'] }}">
<label>Источник <select name="source" required>@foreach($subject['sources'] as $source)<option value="{{ $source }}">{{ \App\Services\RegistrationRegistryReview::SOURCES[$source]['label'] }}</option>@endforeach</select></label>
<label>Результат <select name="result" required><option value="manual_review">Нужна дополнительная проверка</option>@foreach(\App\Services\RegistrationRegistryReview::MANUAL_RESULTS as $result)@if($result !== 'manual_review')<option value="{{ $result }}">{{ \App\Services\RegistrationRegistryReview::LABELS[$result] }}</option>@endif @endforeach</select></label>
<label>Основание проверки <input type="text" name="reference" maxlength="200" placeholder="Дата и номер выписки / ссылка на акт проверки" required></label>
<label><input type="checkbox" name="checked" value="1"> Лично сверил источник, личность/реквизиты, актуальность и область действия проверяемого документа.</label>
<button>Записать результат</button></form></section>
@else<p class="meta">Заявка уже рассмотрена: журнал доступен только для просмотра.</p>@endif
<section class="panel"><h2>Журнал проверок</h2>
@forelse($history as $event)
<div><strong>{{ \App\Services\RegistrationRegistryReview::SOURCES[$event->source]['label'] ?? $event->source }}</strong> · {{ $event->checked_at }} · администратор №{{ $event->reviewer_user_id }}</div>
<p>{{ \App\Services\RegistrationRegistryReview::LABELS[$event->result] ?? $event->result }}<br>{{ match($event->method) { 'operator_xml' => 'Локальное сравнение загруженного XML, подлинность не проверена', 'server_archive' => 'Сверка одного серверного ZIP, подлинность и полнота не проверены', 'manual' => 'Ручная проверка', default => 'Неизвестный способ проверки' } }}<br>{{ $event->current ? 'Реквизиты заявки не изменились (это не подтверждение актуальности источника)' : 'Реквизиты изменились — результат исторический' }}</p>
@if($event->reference)<p>Основание: {{ $event->reference }}</p>@endif
@if($event->document_hash)<p class="meta">Дата выгрузки: {{ $event->export_date }} · дата сведений: {{ $event->record_date ?? '—' }}<br>SHA-256 {{ $event->method === 'server_archive' ? 'архива' : 'файла' }}: {{ $event->document_hash }}</p>@endif<hr>
@empty<p>Проверок пока нет.</p>@endforelse
{{ $history->links() }}</section>
@endif
</main></body></html>
