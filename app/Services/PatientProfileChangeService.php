<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientClinic;
use App\Models\PatientIdentityDocument;
use App\Models\PatientProfileChangeRequest;
use App\Models\PatientProfileEvent;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class PatientProfileChangeService
{
    private const PATIENT_LABELS = [
        'surname' => 'Фамилия',
        'name' => 'Имя',
        'patronym' => 'Отчество',
        'birth_at' => 'Дата рождения',
        'gender' => 'Пол',
        'phone' => 'Телефон',
        'email' => 'Контактный email',
        'birth_place' => 'Место рождения',
        'address_registration' => 'Адрес регистрации',
        'address_residence' => 'Адрес проживания',
        'snils' => 'СНИЛС',
        'oms' => 'Полис ОМС',
        'insurance_company' => 'Страховая компания',
    ];

    private const DOCUMENT_LABELS = [
        'document_type' => 'Тип документа',
        'document_series' => 'Серия документа',
        'document_number' => 'Номер документа',
        'document_issued_by' => 'Кем выдан документ',
        'document_issued_at' => 'Дата выдачи документа',
        'document_department_code' => 'Код подразделения',
    ];

    public function submit(User $user, Patient $patient, array $data): PatientProfileChangeRequest
    {
        return DB::transaction(function () use ($user, $patient, $data): PatientProfileChangeRequest {
            // Match the identity-linking lock order: account, then medical card.
            $account = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            abort_unless(PatientLinkingService::canUseIdentity($account), 403);

            $cards = Patient::query()->without('doctor')
                ->where('user_id', $account->id)->orderBy('id')->limit(2)
                ->lockForUpdate()->get();
            abort_unless($cards->count() === 1 && (int) $cards->first()->id === (int) $patient->id, 403);
            $lockedPatient = $cards->first();

            $clinicId = filter_var($data['review_clinic_id'] ?? null, FILTER_VALIDATE_INT);
            $target = $data['review_target'] ?? null;
            if (!$clinicId || $clinicId <= 0 || !in_array($target, [
                PatientProfileChangeRequest::TARGET_DOCTOR,
                PatientProfileChangeRequest::TARGET_ADMINISTRATION,
            ], true)) {
                throw ValidationException::withMessages(['review_route' => 'Укажите действующую клинику и адресата запроса.']);
            }
            // Submitting a request never confers staff access. Recheck the live
            // affiliation again when a scoped review workflow is implemented.
            $clinic = Clinic::query()->whereKey($clinicId)->whereNull('deleted_at')
                ->where('registration_status', 'active')->first();
            if (!$clinic) {
                throw ValidationException::withMessages(['review_route' => 'Выбранная клиника недоступна.']);
            }

            $reviewMembership = PatientClinic::query()
                ->where('patient_id', (int) $lockedPatient->id)
                ->where('clinic_id', $clinicId)
                ->where('is_active', true)
                ->whereNull('detached_at')
                ->lockForUpdate()
                ->first();

            if (!$reviewMembership) {
                throw ValidationException::withMessages([
                    'review_route' => 'Выбранная клиника не связана с медицинской картой пациента.',
                ]);
            }

            $reviewDoctorId = null;

            if (
                $data['review_target'] === PatientProfileChangeRequest::TARGET_DOCTOR
            ) {
                if (!$reviewMembership->doctor_id) {
                    throw ValidationException::withMessages([
                        'review_route' => 'В выбранной клинике лечащий врач не назначен. Направьте запрос администрации клиники.',
                    ]);
                }

                $reviewDoctorId = (int) $reviewMembership->doctor_id;
                $date = now(ClinicAppointmentTime::timezone($clinic))->toDateString();
                $activeDoctor = Doctor::query()->whereKey($reviewDoctorId)->exists()
                    && DB::table('clinic_doctors as cd')
                    ->where('cd.clinic_id', $clinicId)->where('cd.doctor_id', $reviewDoctorId)
                    ->where('cd.status', 'active')
                    ->where(fn ($q) => $q->whereNull('cd.started_at')->orWhereDate('cd.started_at', '<=', $date))
                    ->where(fn ($q) => $q->whereNull('cd.ended_at')->orWhereDate('cd.ended_at', '>=', $date))
                    ->exists();
                if (!$activeDoctor || $reviewDoctorId <= 0) {
                    throw ValidationException::withMessages(['review_route' => 'Лечащий врач больше не работает в выбранной клинике.']);
                }
            }

            $pendingExists = PatientProfileChangeRequest::query()
                ->where('patient_id', $lockedPatient->id)
                ->where('status', PatientProfileChangeRequest::STATUS_PENDING)
                ->exists();

            if ($pendingExists) {
                throw ValidationException::withMessages([
                    'request' => 'У вас уже есть запрос, который ожидает рассмотрения.',
                ]);
            }

            $payload = [
                'patient' => array_intersect_key(
                    $data,
                    array_flip(array_keys(self::PATIENT_LABELS))
                ),
                'document' => [],
            ];

            // An omitted field is not a request to erase an existing document.
            foreach ([
                'document_type' => 'document_type', 'document_series' => 'series',
                'document_number' => 'number', 'document_issued_by' => 'issued_by',
                'document_issued_at' => 'issued_at', 'document_department_code' => 'department_code',
            ] as $input => $field) {
                if (array_key_exists($input, $data)) {
                    $payload['document'][$field] = $data[$input];
                }
            }
            $changedFields = $this->changedFields($lockedPatient, $payload);

            if ($changedFields === []) {
                throw ValidationException::withMessages([
                    'request' => 'Вы не указали изменений. Проверьте данные перед отправкой.',
                ]);
            }

            // Store an encrypted baseline, not additional plaintext identity data.
            $payload['_scoped_review'] = [
                'attachment' => app(PatientIdentityReviewAccess::class)->attachmentSnapshot($lockedPatient, $clinicId),
                'baseline' => $this->snapshotHash($lockedPatient),
            ];

            $changeRequest = PatientProfileChangeRequest::query()->create([
                'patient_id' => $lockedPatient->id,
                'user_id' => $account->id,
                'review_target' => $target,
                'review_clinic_id' => (int) $reviewMembership->clinic_id,
                'review_doctor_id' => $reviewDoctorId,
                'status' => PatientProfileChangeRequest::STATUS_PENDING,
                'payload' => $payload,
                'changed_fields' => $changedFields,
                'reason' => trim((string) $data['reason']),
            ]);

            $this->recordEvent(
                $lockedPatient,
                $account,
                'profile_change_requested',
                'Отправлен запрос на изменение подтверждённых данных',
                $changedFields,
                [
                    'request_id' => $changeRequest->id,
                    'review_clinic_id' => (int) $reviewMembership->clinic_id,
                    'review_doctor_id' => $reviewDoctorId,
                ]
            );

            return $changeRequest;
        });
    }

    /** Legacy global/doctor review entry points are closed until scoped review is available. */
    public function approve(
        PatientProfileChangeRequest $request,
        User $actor,
        ?string $reviewNote = null
    ): void {
        abort(403);
    }

    public function reject(
        PatientProfileChangeRequest $request,
        User $actor,
        string $reviewNote
    ): void {
        abort(403);
    }

    /** Initial pilot: only non-identifier contact fields may be approved here. */
    private const SCOPED_CONTACT_RULES = [
        'phone' => ['nullable', 'string', 'max:50'],
        'address_registration' => ['nullable', 'string', 'max:2000'],
        'address_residence' => ['nullable', 'string', 'max:2000'],
    ];

    public function withdrawProfileRequest(User $actor, int $requestId): void
    {
        DB::transaction(function () use ($actor, $requestId): void {
            abort_unless(config('patient_identity_review.enabled') === true, 404);
            $owner = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            abort_unless(PatientLinkingService::canUseIdentity($owner), 403);
            $cards = Patient::query()->without('doctor')->where('user_id', $owner->id)
                ->orderBy('id')->limit(2)->lockForUpdate()->get();
            abort_unless($cards->count() === 1, 404);
            $patient = $cards->first();
            $request = PatientProfileChangeRequest::query()->whereKey($requestId)
                ->where('patient_id', $patient->id)->where('user_id', $owner->id)->lockForUpdate()->firstOrFail();
            abort_unless($request->isPending(), 409);
            abort_unless(Schema::hasTable('patient_profile_events'), 503);
            $request->forceFill(['status' => PatientProfileChangeRequest::STATUS_REJECTED,
                'reviewed_by_user_id' => null, 'reviewed_by_role' => null,
                'reviewed_at' => now(), 'review_note' => 'Отозвана пациентом.'])->save();
            $this->recordEvent($patient, $owner, 'profile_change_withdrawn',
                'Пациент отозвал запрос на изменение данных', [], ['request_id' => $request->id]);
        }, 3);
    }

    /** No unscoped list, no full payload and no identifiers from stale attachments. */
    public function pendingScoped(User $actor, int $clinicId, string $target): array
    {
        return DB::transaction(function () use ($actor, $clinicId, $target): array {
            $context = app(PatientIdentityReviewAccess::class)->context($actor, $clinicId, $target);
            $ids = PatientProfileChangeRequest::query()->where('status', PatientProfileChangeRequest::STATUS_PENDING)
                ->where('review_clinic_id', $clinicId)->where('review_target', $target)
                ->where('user_id', '<>', $context['user']->id)
                ->when($target === 'doctor', fn ($q) => $q->where('review_doctor_id', $context['doctorId']))
                ->whereExists(function ($q) use ($clinicId, $target, $context): void {
                    $q->selectRaw('1')->from('patient_clinics as pc')
                        ->whereColumn('pc.patient_id', 'patient_profile_change_requests.patient_id')
                        ->where('pc.clinic_id', $clinicId)->where('pc.is_active', true)->whereNull('pc.detached_at');
                    if ($target === 'doctor') $q->where('pc.doctor_id', $context['doctorId']);
                })->orderByDesc('id')->limit(30)->pluck('id');
            $rows = [];
            foreach ($ids as $id) {
                try {
                    $preview = $this->previewScoped($actor, $clinicId, $target, (int) $id);
                    $rows[] = array_intersect_key($preview, array_flip(['id', 'patient_name', 'can_approve']));
                } catch (HttpExceptionInterface $error) {
                    if (!in_array($error->getStatusCode(), [403, 404, 409], true)) throw $error;
                } catch (ModelNotFoundException) {
                    // A concurrently removed row must not appear in the list.
                }
            }
            return $rows;
        }, 3);
    }

    public function previewScoped(User $actor, int $clinicId, string $target, int $requestId): array
    {
        return DB::transaction(function () use ($actor, $clinicId, $target, $requestId): array {
            [$context, $patient, $request] = $this->scopedContext($actor, $clinicId, $target, $requestId);
            return $this->scopedPreview($context, $patient, $request);
        }, 3);
    }

    public function decideScoped(
        User $actor, int $clinicId, string $target, int $requestId,
        string $version, string $decision, bool $checked, string $note
    ): void {
        DB::transaction(function () use ($actor, $clinicId, $target, $requestId, $version, $decision, $checked, $note): void {
            [$context, $patient, $request] = $this->scopedContext($actor, $clinicId, $target, $requestId);
            $preview = $this->scopedPreview($context, $patient, $request);
            abort_unless(hash_equals($preview['version'], $version), 409, 'Данные изменились. Откройте заявку заново.');
            abort_unless($checked && in_array($decision, ['approve', 'reject'], true), 422);
            $note = trim($note);
            abort_unless(mb_strlen($note) <= 2000 && ($decision !== 'reject' || mb_strlen($note) >= 5), 422);
            if ($decision === 'approve') {
                abort_unless($preview['can_approve'], 409, 'Нужна новая заявка или отдельная проверка идентификаторов.');
                $values = [];
                foreach ($preview['changes'] as $field => $change) $values[$field] = $change['proposed'];
                Validator::make($values, array_intersect_key(self::SCOPED_CONTACT_RULES, $values))->validate();
                $patient->forceFill($values)->save();
            }
            // The audit must be durable; never silently skip the event in this workflow.
            abort_unless(Schema::hasTable('patient_profile_events'), 503);
            $reviewer = $context['user'];
            $request->forceFill([
                'status' => $decision === 'approve' ? PatientProfileChangeRequest::STATUS_APPROVED : PatientProfileChangeRequest::STATUS_REJECTED,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_by_role' => $target,
                'reviewed_at' => now(), 'review_note' => $note,
            ])->save();
            $this->recordEvent($patient, $reviewer,
                $decision === 'approve' ? 'profile_change_approved' : 'profile_change_rejected',
                $decision === 'approve' ? 'Изменения данных подтверждены клиникой' : 'Запрос отклонён клиникой',
                $decision === 'approve' ? array_keys($preview['changes']) : [],
                ['request_id' => $request->id, 'review_clinic_id' => $clinicId, 'review_target' => $target]);
        }, 3);
    }

    private function scopedContext(User $actor, int $clinicId, string $target, int $requestId): array
    {
        $access = app(PatientIdentityReviewAccess::class);
        $context = $access->context($actor, $clinicId, $target);
        $query = PatientProfileChangeRequest::query()->whereKey($requestId)
            ->where('review_clinic_id', $clinicId)->where('review_target', $target)
            ->when($target === 'doctor', fn ($q) => $q->where('review_doctor_id', $context['doctorId']));
        $candidate = (clone $query)->first(['id', 'patient_id', 'user_id']);
        abort_unless($candidate, 404);
        abort_if((int) $candidate->user_id === (int) $context['user']->id, 403);
        $owner = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
        abort_unless(PatientLinkingService::canUseIdentity($owner), 404);
        $cards = Patient::query()->without('doctor')->where('user_id', $owner->id)->orderBy('id')->limit(2)->lockForUpdate()->get();
        abort_unless($cards->count() === 1 && (int) $cards->first()->id === (int) $candidate->patient_id, 404);
        $patient = $cards->first();
        $request = $query->where('patient_id', $patient->id)->where('user_id', $owner->id)->lockForUpdate()->first();
        abort_unless($request, 404);
        abort_unless($request->isPending(), 409);
        $payload = (array) $request->payload;
        $access->assertAttachment($context, $patient, $payload['_scoped_review']['attachment'] ?? null);
        return [$context, $patient, $request];
    }

    private function scopedPreview(array $context, Patient $patient, PatientProfileChangeRequest $request): array
    {
        $payload = (array) $request->payload;
        $fields = (array) $request->changed_fields;
        $proposed = (array) ($payload['patient'] ?? []);
        $currentHash = $this->snapshotHash($patient);
        $baseline = $payload['_scoped_review']['baseline'] ?? null;
        $changes = [];
        foreach ($fields as $field) {
            if (!isset(self::SCOPED_CONTACT_RULES[$field]) || !array_key_exists($field, $proposed)) continue;
            $changes[$field] = ['current' => $patient->getRawOriginal($field), 'proposed' => $proposed[$field]];
        }
        $canApprove = is_string($baseline) && hash_equals($baseline, $currentHash)
            && $fields !== [] && count($fields) === count($changes)
            && $this->changedFields($patient, $payload) === $fields;
        // Do not return the full decrypted request or the medical card to a reviewer.
        return [
            'id' => (int) $request->id,
            'patient_id' => (int) $patient->id,
            'patient_name' => trim(implode(' ', array_filter([$patient->surname, $patient->name, $patient->patronym]))),
            'changed_fields' => $fields, 'changes' => $changes,
            'can_approve' => $canApprove,
            'version' => hash('sha256', serialize([
                (int) $context['user']->id, (int) $context['clinic']->id, $context['target'],
                $context['grantId'], (int) $request->id, $request->getRawOriginal('payload'),
                $request->getRawOriginal('updated_at'), $currentHash, $fields, $request->status,
            ])),
        ];
    }

    private function snapshotHash(Patient $patient): string
    {
        return hash('sha256', serialize($this->currentSnapshot($patient)));
    }

    private function changedFields(Patient $patient, array $payload): array
    {
        $current = $this->currentSnapshot($patient);
        $proposedPatient = (array) ($payload['patient'] ?? []);
        $proposedDocument = (array) ($payload['document'] ?? []);
        $changed = [];

        foreach (self::PATIENT_LABELS as $field => $label) {
            if (! array_key_exists($field, $proposedPatient)) {
                continue;
            }

            if (
                $this->normalize($field, $current['patient'][$field] ?? null)
                !== $this->normalize($field, $proposedPatient[$field] ?? null)
            ) {
                $changed[] = $field;
            }
        }

        $documentMap = [
            'document_type' => 'document_type',
            'document_series' => 'series',
            'document_number' => 'number',
            'document_issued_by' => 'issued_by',
            'document_issued_at' => 'issued_at',
            'document_department_code' => 'department_code',
        ];

        foreach ($documentMap as $field => $documentField) {
            if (!array_key_exists($documentField, $proposedDocument)) {
                continue;
            }
            if (
                $this->normalize($field, $current['document'][$documentField] ?? null)
                !== $this->normalize($field, $proposedDocument[$documentField] ?? null)
            ) {
                $changed[] = $field;
            }
        }

        return array_values(array_unique($changed));
    }

    private function currentSnapshot(Patient $patient): array
    {
        $document = $patient->primaryIdentityDocument()->first();

        if (! $document) {
            $legacyNumber = $patient->getRawOriginal('number');
            $legacySeries = $patient->getRawOriginal('serial');

            if ($legacyNumber || $legacySeries) {
                return [
                    'patient' => $this->patientValues($patient),
                    'document' => [
                        'document_type' => PatientIdentityDocument::TYPE_PASSPORT_RF,
                        'series' => $legacySeries,
                        'number' => $legacyNumber,
                        'issued_by' => $patient->getRawOriginal('issued_by'),
                        'issued_at' => $patient->getRawOriginal('issued_at'),
                        'department_code' => $patient->getRawOriginal('department_code'),
                    ],
                ];
            }
        }

        return [
            'patient' => $this->patientValues($patient),
            'document' => [
                'document_type' => $document?->document_type,
                'series' => $document?->series,
                'number' => $document?->number,
                'issued_by' => $document?->issued_by,
                'issued_at' => $document?->issued_at?->format('Y-m-d'),
                'department_code' => $document?->department_code,
            ],
        ];
    }

    private function patientValues(Patient $patient): array
    {
        $values = [];

        foreach (array_keys(self::PATIENT_LABELS) as $field) {
            $values[$field] = $patient->getRawOriginal($field);
        }

        return $values;
    }

    private function normalize(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = trim((string) $value);

        if (in_array($field, ['birth_at', 'document_issued_at'], true)) {
            return substr($value, 0, 10);
        }

        if ($field === 'email') {
            return mb_strtolower($value);
        }

        if ($field === 'gender') {
            return strtoupper($value);
        }

        if ($field === 'snils') {
            return preg_replace('/\D+/', '', $value);
        }

        if (in_array($field, ['oms', 'document_series', 'document_number'], true)) {
            return strtoupper(preg_replace('/[^0-9A-Z]/i', '', $value));
        }

        return $value;
    }

    private function recordEvent(
        Patient $patient,
        User $actor,
        string $eventType,
        string $title,
        array $fields,
        array $meta = []
    ): void {
        if (! Schema::hasTable('patient_profile_events')) {
            return;
        }

        $labels = [];

        foreach ($fields as $field) {
            $labels[] = self::PATIENT_LABELS[$field]
                ?? self::DOCUMENT_LABELS[$field]
                ?? $field;
        }

        PatientProfileEvent::query()->create([
            'patient_id' => $patient->id,
            'actor_user_id' => $actor->id,
            'event_type' => $eventType,
            'title' => $title,
            'changes' => $labels
                ? ['Изменённые поля' => ['old' => '—', 'new' => implode(', ', $labels)]]
                : null,
            'meta' => $meta,
            'occurred_at' => now(),
        ]);
    }
}
