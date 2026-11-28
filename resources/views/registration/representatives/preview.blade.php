@extends('registration.identity-review.layout')
@section('title','Проверка оригиналов документов')
@section('content')
<h1>Проверка оригиналов документов</h1>
<section class="panel"><h2>Заявка №{{ $preview['request_id'] }}</h2>
<div class="grid"><div><strong>Ребёнок</strong><p>{{ $preview['child_name'] }}<br>{{ $preview['child_birth_at'] }}</p><p class="muted">Свидетельство: •••• {{ $preview['child_document_suffix'] }}</p></div><div><strong>{{ \App\Services\PatientRepresentativeVerification::RELATIONSHIP_LABELS[$preview['relationship']] }}</strong><p>{{ $preview['parent_name'] }}<br>{{ $preview['parent_birth_at'] }}</p><p class="muted">Паспорт: •••• {{ $preview['parent_document_suffix'] }}</p></div></div>
@if(in_array($preview['relationship'], \App\Services\PatientRepresentativeVerification::GUARDIANSHIP_TYPES, true))
<p class="muted">Документ органа опеки: @if($preview['authority_document_suffix']) •••• {{ $preview['authority_document_suffix'] }} @else номер скрыт @endif</p>
<p class="alert">Проверьте оригинал паспорта, свидетельство о рождении ребёнка и оригинал документа органа опеки: он должен относиться именно к этому ребёнку и предъявителю. Проверьте вид, текущий срок и ограничения полномочий. При сомнениях или отсутствии действующего основания не подтверждайте заявку.</p>
@else
<p class="alert">Сверьте личность предъявителя с оригиналом паспорта и убедитесь, что действующее свидетельство о рождении прямо указывает предъявителя как родителя именно этого ребёнка. Не запрашивайте сведения о происхождении родительской связи; если действующее свидетельство не подтверждает её, не используйте этот порядок. Убедитесь в отсутствии известных ограничений полномочий и в том, что заявитель владеет авторизованным аккаунтом. При сомнениях не подтверждайте заявку.</p>
@endif
</section>
<section class="panel"><h2>Введите реквизиты оригиналов</h2>
<form method="POST" action="{{ route('registration.representatives.approve') }}" autocomplete="off">@csrf
<input type="hidden" name="clinic_id" value="{{ $clinicId }}"><input type="hidden" name="request_id" value="{{ $preview['request_id'] }}"><input type="hidden" name="code" value="{{ $code }}"><input type="hidden" name="version" value="{{ $preview['version'] }}">
@include('registration.representatives.evidence')
@if(in_array($preview['relationship'], \App\Services\PatientRepresentativeVerification::GUARDIANSHIP_TYPES, true))
<label for="authority_review_until">Дата прекращения подтверждения (не включительно)</label><input id="authority_review_until" name="authority_review_until" type="date" required autocomplete="off">
<p class="muted">Укажите дату не позднее окончания полномочий; если документ бессрочный — дату следующей очной проверки. Система дополнительно ограничит срок 90 днями и возрастной границей. С указанной даты подтверждение не действует.</p>
@endif
@if(isset($preview['exception_review']))
<input type="hidden" name="exception_review" value="1">
<section><h3>Дополнительная очная проверка</h3>
@if($preview['exception_review']['renewal_account_id'])
<p>Повторная идентификация по подтверждению №{{ $preview['exception_review']['renewal_account_id'] }}. Старое подтверждение не восстанавливается. Остальные подтверждения аккаунта и ранее выданные коды прекращают действовать.</p>
<div class="grid"><div><label for="previous_passport_series">Прежняя серия паспорта</label><input id="previous_passport_series" name="previous_passport_series" required maxlength="30" autocomplete="off"></div><div><label for="previous_passport_number">Прежний номер паспорта</label><input id="previous_passport_number" name="previous_passport_number" required maxlength="30" autocomplete="off"></div></div>
<label><input type="checkbox" name="renewal_checked" value="1" required>Лично проверены оригинал нового паспорта и официальные сведения о замене прежнего паспорта. Подтверждаю непрерывность личности, неизменность ФИО и даты рождения, владение тем же аккаунтом. При сомнениях не подтверждаю.</label>
@endif
@if($preview['exception_review']['hold_account_id'])
<p>Служебное ограничение по подтверждению №{{ $preview['exception_review']['hold_account_id'] }}: {{ \App\Services\PatientRepresentativeVerification::STAFF_REVOCATION_REASONS[$preview['exception_review']['hold_reason']] }}.</p>
<label><input type="checkbox" name="hold_checked" value="1" required>Проверил основание прежнего отзыва и документы, подтверждающие устранение именно этого основания; проверены действующие полномочия, личность и отсутствие известных ограничений. Подтверждаю снятие только указанного служебного ограничения. При сомнениях не подтверждаю.</label>
@endif
</section>
@endif
<label><input type="checkbox" name="identity_checked" value="1" required>Личность представителя, паспорт и владение аккаунтом проверены лично.</label>
<label><input type="checkbox" name="authority_checked" value="1" required>Оригиналы документов, принадлежность ребёнка и представителя, действующее основание, срок и ограничения полномочий проверены лично; сомнений нет.</label>
<div class="actions"><button>Подтвердить представительство</button><a class="btn secondary" href="{{ route('registration.representatives.index',['clinic_id'=>$clinicId]) }}">Не подтверждать / назад</a></div>
</form></section>
<p class="muted">Подтверждение фиксирует результат очной проверки. Оно не открывает медицинскую историю ребёнка. Возврат без подтверждения не изменяет заявку.</p>
@endsection
