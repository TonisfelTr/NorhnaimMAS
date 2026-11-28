<?php

namespace App\Services;

use App\Mail\PatientLinkVerificationMail;
use App\Models\Banned;
use App\Models\Clinic;
use App\Models\PatientProfileEvent;
use App\Models\Patient;
use App\Models\PatientLinkRequest;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

class PatientLinkingService
{
    public static function canUseIdentity(?User $actor): bool
    {
        $account = $actor ? User::query()->find($actor->getKey()) : null;
        return $account !== null && self::eligible($account);
    }

    private static function eligible(User $account): bool
    {
        if (!$account->hasVerifiedEmail() || !$account->hasRole('patients')
            || $account->hasRole('admins') || !DevelopmentAuthAccess::allowsAccount($account->email)
            || Banned::isActiveFor($account->id)) {
            return false;
        }
        $application = RegistrationRequest::query()->where('user_id', $account->id)->oldest('id')->first();
        return !$application || ($application->request_type === 'patient' && $application->status === 'approved');
    }

    private function lockedAccount(User $actor): User
    {
        $account = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        abort_unless($account && self::eligible($account), 403);
        return $account;
    }

    public function submit(User $user, array $payload): PatientLinkRequest
    {
        // A new identity submission invalidates any previous in-person challenge.
        unset($payload['_scoped_review']);
        [$linkRequest, $verificationEmail, $code] = DB::transaction(function () use ($user, $payload): array {
            $account = $this->lockedAccount($user);
            if ($account->patient()->exists()) {
                throw ValidationException::withMessages([
                    'identity' => 'К этой учётной записи уже привязана медицинская карта.',
                ]);
            }

            $linkRequest = PatientLinkRequest::query()
                ->where('user_id', $account->id)
                ->whereIn('status', [PatientLinkRequest::STATUS_PENDING_EMAIL, PatientLinkRequest::STATUS_PENDING_REVIEW])
                ->lockForUpdate()->latest('id')->first();

            $candidates = $this->findCandidates($payload);
            $candidate = $candidates->count() === 1 ? $candidates->first() : null;
            if ($candidate) {
                $candidate = Patient::query()->without('doctor')->whereKey($candidate->id)->lockForUpdate()->first();
            }
            // Re-evaluate the exact record after acquiring its lock.
            $verificationEmail = $candidate ? $this->currentVerificationAddress($candidate, $payload) : null;
            $code = null;
            if ($verificationEmail !== null) {
                do {
                    $code = (string) random_int(100000, 999999);
                } while ($linkRequest?->verification_code_hash && Hash::check($code, $linkRequest->verification_code_hash));
            }

            $values = [
                'patient_id' => $candidate?->id,
                'status' => $code !== null ? PatientLinkRequest::STATUS_PENDING_EMAIL : PatientLinkRequest::STATUS_PENDING_REVIEW,
                'payload' => $payload,
                'verification_email' => $verificationEmail,
                'verification_code_hash' => $code !== null ? Hash::make($code) : null,
                'verification_expires_at' => $code !== null ? now()->addMinutes(15) : null,
                'verification_attempts' => 0,
                'verification_channel' => 'email',
                'verified_at' => null,
                'reviewed_by_user_id' => null,
                'reviewed_at' => null,
                'review_note' => null,
            ];
            if ($linkRequest) {
                $linkRequest->fill($values)->save();
            } else {
                $linkRequest = PatientLinkRequest::query()->create($values + ['user_id' => $account->id]);
            }
            return [$linkRequest, $verificationEmail, $code];
        });

        if ($verificationEmail !== null && $code !== null) {
            try {
                Mail::to($verificationEmail)->send(new PatientLinkVerificationMail($code));
            } catch (Throwable $exception) {
                report($exception);
                // A failed send must not roll back a newer code or an already approved request.
                PatientLinkRequest::query()->whereKey($linkRequest->id)
                    ->where('status', PatientLinkRequest::STATUS_PENDING_EMAIL)
                    ->where('verification_code_hash', $linkRequest->verification_code_hash)
                    ->update([
                        'status' => PatientLinkRequest::STATUS_PENDING_REVIEW,
                        'verification_email' => null,
                        'verification_code_hash' => null,
                        'verification_expires_at' => null,
                        'review_note' => 'Не удалось отправить код подтверждения. Требуется дополнительная проверка.',
                    ]);
            }
        }
        return $linkRequest->fresh(['user', 'patient']);
    }

    public function verify(User $user, int $requestId, string $code): string
    {
        return DB::transaction(function () use ($user, $requestId, $code): string {
            $account = $this->lockedAccount($user);
            $linkRequest = PatientLinkRequest::query()->whereKey($requestId)
                ->where('user_id', $account->id)->lockForUpdate()->firstOrFail();

            if ($linkRequest->status !== PatientLinkRequest::STATUS_PENDING_EMAIL) {
                return 'manual';
            }
            if (!$linkRequest->verification_expires_at || $linkRequest->verification_expires_at->lte(now())) {
                return $this->manualReview($linkRequest, 'Истёк срок действия кода подтверждения.');
            }
            if ((int) $linkRequest->verification_attempts >= 5) {
                return $this->manualReview($linkRequest, 'Превышено количество попыток ввода кода.');
            }
            if (!$linkRequest->verification_code_hash || !Hash::check($code, $linkRequest->verification_code_hash)) {
                $attempts = (int) $linkRequest->verification_attempts + 1;
                $linkRequest->forceFill(['verification_attempts' => $attempts]);
                if ($attempts >= 5) {
                    return $this->manualReview($linkRequest, 'Превышено количество попыток ввода кода.');
                }
                $linkRequest->save();
                return 'invalid';
            }

            $patient = Patient::query()->without('doctor')->whereKey($linkRequest->patient_id)->lockForUpdate()->first();
            if (!$patient || $account->patient()->exists()) {
                return $this->manualReview($linkRequest, 'Карта недоступна или уже существует привязка.');
            }
            $address = $this->currentVerificationAddress($patient, (array) $linkRequest->payload);
            if ($address === null || $address !== $linkRequest->verification_email) {
                return $this->manualReview($linkRequest, 'Сведения карты изменились или совпадение неоднозначно.');
            }

            // Identity linkage is not authorization to modify identity fields, documents or affiliations.
            $patient->user_id = $account->id;
            $patient->save();
            $linkRequest->forceFill([
                'patient_id' => $patient->id,
                'status' => PatientLinkRequest::STATUS_APPROVED,
                'verified_at' => now(),
                'verification_code_hash' => null,
                'verification_expires_at' => null,
                'review_note' => null,
            ])->save();
            return 'linked';
        });
    }

    private function manualReview(PatientLinkRequest $request, string $note): string
    {
        $request->forceFill([
            'status' => PatientLinkRequest::STATUS_PENDING_REVIEW,
            'verification_email' => null,
            'verification_code_hash' => null,
            'verification_expires_at' => null,
            'verified_at' => null,
            'review_note' => $note,
        ])->save();
        return 'manual';
    }

    private function currentVerificationAddress(Patient $patient, array $payload): ?string
    {
        if ($patient->user_id || !$patient->getRawOriginal('birth_at')
            || \Carbon\Carbon::parse($patient->getRawOriginal('birth_at'))->addYears(18)->isFuture()) {
            return null;
        }
        $address = mb_strtolower(trim((string) $patient->email));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $matches = $this->findCandidates($payload);
        if ($matches->count() !== 1 || (int) $matches->first()->id !== (int) $patient->id
            || !$this->hasStrongIdentifier($patient, $payload)) {
            return null;
        }
        return $address;
    }

    private function hasStrongIdentifier(Patient $patient, array $payload): bool
    {
        $snils = (string) ($payload['snils'] ?? '');
        if ($this->validSnils($snils) && $this->digits($patient->getRawOriginal('snils')) === $snils) {
            return true;
        }
        $number = $this->normalizeDocument($payload['document_number'] ?? null);
        $series = $this->normalizeDocument($payload['document_series'] ?? null);
        $type = $payload['document_type'] ?? null;
        if ($number === null || !$type || ($type === 'passport_rf' && $series === null)) {
            return false;
        }
        $documents = $patient->identityDocuments()->get();
        if ($documents->isNotEmpty()) {
            return $documents->contains(fn ($doc): bool => $doc->is_active && $doc->document_type === $type
                && $this->normalizeDocument($doc->number) === $number
                && $this->normalizeDocument($doc->series) === $series);
        }
        // Only a full legacy Russian passport match is accepted when there are no document rows.
        return $type === 'passport_rf' && $this->normalizeDocument($patient->getRawOriginal('number')) === $number
            && $this->normalizeDocument($patient->getRawOriginal('serial')) === $series;
    }

    /** Patient explicitly chooses the exact clinic and the reviewer category. The returned
     * secret is only for the authenticated applicant to present during an in-person review.
     * Its format and response do not reveal whether the chart was found. */
    public function startScopedReview(User $actor, int $requestId, int $clinicId, string $target): string
    {
        return DB::transaction(function () use ($actor, $requestId, $clinicId, $target): string {
            abort_unless(config('patient_identity_review.enabled') === true, 404);
            abort_unless($clinicId > 0 && in_array($target, ['administration', 'doctor'], true), 422);
            $account = $this->lockedAccount($actor);
            abort_if($account->patient()->exists(), 409);
            $clinic = Clinic::query()->whereKey($clinicId)->where('clinic_type', Clinic::TYPE_OUTPATIENT)
                ->where('registration_status', 'active')->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($clinic, 404);
            $request = PatientLinkRequest::query()->whereKey($requestId)->where('user_id', $account->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($request->status === PatientLinkRequest::STATUS_PENDING_REVIEW, 409);
            $payload = (array) $request->payload;
            $previous = $payload['_scoped_review'] ?? [];
            abort_if((int) ($previous['issued_at'] ?? 0) > now()->timestamp - 60, 429);
            $patient = Patient::query()->without('doctor')->whereKey($request->patient_id)->lockForUpdate()->first();
            $snapshot = $patient && !$patient->user_id
                ? app(PatientIdentityReviewAccess::class)->attachmentSnapshot($patient, $clinicId) : null;
            $code = strtoupper(bin2hex(random_bytes(12)));
            $payload['_scoped_review'] = [
                'clinic_id' => $clinicId, 'target' => $target,
                'attachment' => $snapshot,
                'patient_id' => $patient ? (int) $patient->id : null,
                'code_hash' => hash('sha256', $code),
                'issued_at' => now()->timestamp, 'expires_at' => now()->addMinutes(15)->timestamp,
            ];
            $request->forceFill(['payload' => $payload, 'verification_email' => null,
                'verification_code_hash' => null, 'verification_expires_at' => null])->save();
            return $code;
        }, 3);
    }

    /** The applicant may withdraw either pending request without revealing its match. */
    public function withdrawIdentityRequest(User $actor, int $requestId): void
    {
        DB::transaction(function () use ($actor, $requestId): void {
            abort_unless(config('patient_identity_review.enabled') === true, 404);
            $account = $this->lockedAccount($actor);
            $request = PatientLinkRequest::query()->whereKey($requestId)->where('user_id', $account->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($request->isPending(), 409);
            $payload = (array) $request->payload;
            unset($payload['_scoped_review']);
            $request->forceFill([
                'status' => PatientLinkRequest::STATUS_REJECTED, 'payload' => $payload,
                'verification_email' => null, 'verification_code_hash' => null, 'verification_expires_at' => null,
                'verified_at' => null, 'reviewed_by_user_id' => null, 'reviewed_at' => now(),
                'review_note' => 'Отозвана пациентом.',
            ])->save();
        }, 3);
    }

    public function previewScopedReview(User $actor, int $clinicId, string $target, int $requestId, string $code): array
    {
        return DB::transaction(function () use ($actor, $clinicId, $target, $requestId, $code): array {
            [$context, $patient, $request] = $this->scopedManualContext($actor, $clinicId, $target, $requestId, $code);
            return $this->manualPreview($context, $patient, $request);
        }, 3);
    }

    public function decideScopedReview(
        User $actor, int $clinicId, string $target, int $requestId, string $code,
        string $version, string $decision, bool $checked, array $originalIdentifier = [], ?string $reason = null
    ): void {
        DB::transaction(function () use ($actor, $clinicId, $target, $requestId, $code, $version, $decision, $checked, $originalIdentifier, $reason): void {
            [$context, $patient, $request] = $this->scopedManualContext($actor, $clinicId, $target, $requestId, $code);
            $preview = $this->manualPreview($context, $patient, $request);
            abort_unless(hash_equals($preview['version'], $version), 409, 'Сведения изменились. Повторите проверку.');
            abort_unless($checked && in_array($decision, ['approve', 'reject'], true), 422);
            $payload = (array) $request->payload;
            if ($decision === 'approve') {
                // Staff must attest in-person identity and transcribe a matching original identifier.
                // The entered evidence is neither logged nor copied into the chart.
                $kind = $originalIdentifier['kind'] ?? null;
                $valid = false;
                if ($kind === 'snils' && is_string($originalIdentifier['number'] ?? null)) {
                    $number = $this->digits($originalIdentifier['number']);
                    $valid = $number !== null && $this->validSnils($number)
                        && $number === ($payload['snils'] ?? null)
                        && $number === $this->digits($patient->getRawOriginal('snils'));
                } elseif ($kind === 'document' && is_string($originalIdentifier['number'] ?? null)
                    && is_string($originalIdentifier['type'] ?? null)
                    && (is_string($originalIdentifier['series'] ?? null) || ($originalIdentifier['series'] ?? null) === null)) {
                    $number = $this->normalizeDocument($originalIdentifier['number']);
                    $series = $this->normalizeDocument($originalIdentifier['series'] ?? null);
                    $type = $originalIdentifier['type'];
                    $valid = $number !== null && $type === ($payload['document_type'] ?? null)
                        && $number === $this->normalizeDocument($payload['document_number'] ?? null)
                        && $series === $this->normalizeDocument($payload['document_series'] ?? null)
                        && $this->hasStrongIdentifier($patient, array_replace($payload, ['snils' => null]));
                }
                abort_unless($valid, 422, 'Идентификатор оригинала не совпадает.');
                $patient->user_id = $request->user_id;
                $patient->save();
            } else {
                abort_unless(in_array($reason, ['identity_mismatch', 'document_invalid', 'declined'], true), 422);
            }
            abort_unless(Schema::hasTable('patient_profile_events'), 503);
            unset($payload['_scoped_review']);
            $reviewer = $context['user'];
            $request->forceFill([
                'payload' => $payload,
                'status' => $decision === 'approve' ? PatientLinkRequest::STATUS_APPROVED : PatientLinkRequest::STATUS_REJECTED,
                'reviewed_by_user_id' => $reviewer->id, 'reviewed_at' => now(),
                'review_note' => $decision === 'approve' ? 'Личность и владение аккаунтом проверены очно.' : match ($reason) {
                    'identity_mismatch' => 'Личность не подтверждена.',
                    'document_invalid' => 'Не подтверждён документ.',
                    default => 'Заявитель отказался от проверки.',
                },
                'verification_email' => null, 'verification_code_hash' => null,
                'verification_expires_at' => null, 'verified_at' => null,
                'verification_channel' => 'manual',
            ])->save();
            PatientProfileEvent::query()->create([
                'patient_id' => $patient->id, 'actor_user_id' => $reviewer->id,
                'event_type' => $decision === 'approve' ? 'identity_link_approved' : 'identity_link_rejected',
                'title' => $decision === 'approve' ? 'Медицинская карта привязана после очной проверки' : 'Очная привязка отклонена',
                'changes' => null,
                'meta' => ['link_request_id' => $request->id, 'review_clinic_id' => $clinicId,
                    'review_target' => $target, 'decision' => $decision],
                'occurred_at' => now(),
            ]);
        }, 3);
    }

    private function scopedManualContext(User $actor, int $clinicId, string $target, int $requestId, string $code): array
    {
        $access = app(PatientIdentityReviewAccess::class);
        $context = $access->context($actor, $clinicId, $target);
        abort_unless(preg_match('/^[A-F0-9]{24}$/D', $code), 404);
        // Filter on the actual current attachment before loading even the encrypted payload.
        $query = PatientLinkRequest::query()->whereKey($requestId)
            ->where('status', PatientLinkRequest::STATUS_PENDING_REVIEW)
            ->whereExists(function ($q) use ($clinicId, $context, $target): void {
                $q->selectRaw('1')->from('patient_clinics as pc')
                    ->whereColumn('pc.patient_id', 'patient_link_requests.patient_id')
                    ->where('pc.clinic_id', $clinicId)->where('pc.is_active', true)->whereNull('pc.detached_at');
                if ($target === 'doctor') $q->where('pc.doctor_id', $context['doctorId']);
            });
        $candidate = (clone $query)->first(['id', 'patient_id', 'user_id']);
        abort_unless($candidate, 404);
        abort_if((int) $candidate->user_id === (int) $context['user']->id, 403);
        $account = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
        abort_unless($account && self::eligible($account) && !$account->patient()->exists(), 404);
        $request = $query->where('user_id', $account->id)->where('patient_id', $candidate->patient_id)
            ->lockForUpdate()->first();
        abort_unless($request, 404);
        $payload = (array) $request->payload;
        $scope = $payload['_scoped_review'] ?? [];
        abort_unless(($scope['clinic_id'] ?? null) === $clinicId && ($scope['target'] ?? null) === $target
            && ($scope['patient_id'] ?? null) === (int) $request->patient_id
            && is_string($scope['code_hash'] ?? null) && hash_equals($scope['code_hash'], hash('sha256', $code))
            && (int) ($scope['expires_at'] ?? 0) > now()->timestamp, 404);
        $patient = Patient::query()->without('doctor')->whereKey($request->patient_id)->lockForUpdate()->first();
        abort_unless($patient && !$patient->user_id && $patient->getRawOriginal('birth_at')
            && !\Carbon\Carbon::parse($patient->getRawOriginal('birth_at'))->addYears(18)->isFuture(), 404);
        $access->assertAttachment($context, $patient, $scope['attachment'] ?? null);
        $matches = $this->findCandidates($payload);
        abort_unless($matches->count() === 1 && (int) $matches->first()->id === (int) $patient->id
            && $this->hasStrongIdentifier($patient, $payload), 404);
        return [$context, $patient, $request];
    }

    private function manualPreview(array $context, Patient $patient, PatientLinkRequest $request): array
    {
        $payload = (array) $request->payload;
        $snils = (string) ($payload['snils'] ?? '');
        $hasSnils = $this->validSnils($snils) && $this->digits($patient->getRawOriginal('snils')) === $snils;
        $hasDocument = $this->hasStrongIdentifier($patient, array_replace($payload, ['snils' => null]));
        $number = $this->normalizeDocument($payload['document_number'] ?? null);
        return [
            'id' => (int) $request->id, 'patient_id' => (int) $patient->id,
            'patient_name' => trim(implode(' ', array_filter([$patient->surname, $patient->name, $patient->patronym]))),
            'birth_at' => substr((string) $patient->getRawOriginal('birth_at'), 0, 10),
            'snils_suffix' => $hasSnils ? substr($snils, -4) : null,
            'document_type' => $hasDocument ? $payload['document_type'] : null,
            'document_suffix' => $hasDocument && $number ? substr($number, -4) : null,
            'version' => hash('sha256', serialize([
                (int) $context['user']->id, (int) $context['clinic']->id, $context['target'],
                $context['grantId'], (int) $request->id, $request->getRawOriginal('payload'),
                $request->getRawOriginal('updated_at'), $patient->getRawOriginal(),
                $patient->identityDocuments()->orderBy('id')->get()->map(fn ($doc) => $doc->getRawOriginal())->all(),
            ])),
        ];
    }

    /** Legacy global manual review is closed until a scoped, attested workflow is available. */
    public function approveManually(
        PatientLinkRequest $request,
        Patient $patient,
        User $actor,
        bool $applySubmittedData = false
    ): void {
        abort(403);
    }

    public function rejectManually(PatientLinkRequest $request, User $actor, string $reason): void
    {
        abort(403);
    }

    public function approveForDoctor(PatientLinkRequest $request, User $actor): void
    {
        abort(403);
    }

    public function rejectForDoctor(PatientLinkRequest $request, User $actor, string $reason): void
    {
        abort(403);
    }

    private function findCandidates(array $payload): Collection
    {
        $snils = $payload['snils'] ?? null;
        $oms = $payload['oms'] ?? null;
        $documentNumber = $this->normalizeDocument($payload['document_number'] ?? null);

        $query = Patient::query()->without('doctor')
            ->whereDate('birth_at', $payload['birth_at'])
            ->whereRaw('LOWER(surname) = ?', [
                mb_strtolower(trim((string) $payload['surname'])),
            ])
            ->whereRaw('LOWER(name) = ?', [
                mb_strtolower(trim((string) $payload['name'])),
            ])
            ->where(function (Builder $builder) use ($payload): void {
                $builder
                    ->whereNull('gender')
                    ->orWhere('gender', $payload['gender']);
            })
            ->where(function (Builder $builder) use ($payload): void {
                $patronym = trim((string) ($payload['patronym'] ?? ''));

                if ($patronym === '') {
                    return;
                }

                $builder
                    ->whereNull('patronym')
                    ->orWhereRaw('LOWER(patronym) = ?', [
                        mb_strtolower($patronym),
                    ]);
            })
            ->where(function (Builder $builder) use (
                $snils,
                $oms,
                $documentNumber,
                $payload
            ): void {
                $hasCondition = false;

                if ($snils) {
                    $builder->whereRaw(
                        "regexp_replace(coalesce(snils, ''), '[^0-9]', '', 'g') = ?",
                        [$snils]
                    );
                    $hasCondition = true;
                }

                if ($documentNumber) {
                    $documentCondition = function (Builder $documentQuery) use (
                        $documentNumber,
                        $payload
                    ): void {
                        $documentQuery
                            ->where('is_active', true)
                            ->where('document_type', $payload['document_type'])
                            ->whereRaw(
                                "regexp_replace(upper(coalesce(number, '')), '[^A-Z0-9]', '', 'g') = ?",
                                [$documentNumber]
                            );

                        $series = $this->normalizeDocument(
                            $payload['document_series'] ?? null
                        );

                        if ($series !== null) {
                            $documentQuery->whereRaw(
                                "regexp_replace(upper(coalesce(series, '')), '[^A-Z0-9]', '', 'g') = ?",
                                [$series]
                            );
                        }
                    };

                    if ($hasCondition) {
                        $builder->orWhereHas(
                            'identityDocuments',
                            $documentCondition
                        );
                    } else {
                        $builder->whereHas(
                            'identityDocuments',
                            $documentCondition
                        );
                    }

                    if (($payload['document_type'] ?? null) === 'passport_rf') {
                        $legacy = function (Builder $legacyQuery) use (
                            $documentNumber,
                            $payload
                        ): void {
                            $legacyQuery->whereRaw(
                                "regexp_replace(upper(coalesce(number, '')), '[^A-Z0-9]', '', 'g') = ?",
                                [$documentNumber]
                            );

                            $series = $this->normalizeDocument(
                                $payload['document_series'] ?? null
                            );

                            if ($series !== null) {
                                $legacyQuery->whereRaw(
                                    "regexp_replace(upper(coalesce(serial, '')), '[^A-Z0-9]', '', 'g') = ?",
                                    [$series]
                                );
                            }
                        };

                        $builder->orWhere($legacy);
                    }

                    $hasCondition = true;
                }

                if ($oms) {
                    $omsCondition = function (Builder $omsQuery) use ($oms): void {
                        $omsQuery->whereRaw(
                            "regexp_replace(upper(coalesce(oms, '')), '[^A-Z0-9]', '', 'g') = ?",
                            [$oms]
                        );
                    };

                    if ($hasCondition) {
                        $builder->orWhere($omsCondition);
                    } else {
                        $builder->where($omsCondition);
                    }
                }
            });

        // A truncated search cannot prove uniqueness. Fail closed even at exactly 50.
        $rows = $query->orderBy('id')->limit(50)->get();
        if ($rows->count() >= 50) {
            return collect();
        }

        return $rows
            ->filter(fn (Patient $patient): bool =>
                $this->identifiersAreCompatible($patient, $payload)
            )
            ->values();
    }

    private function identifiersAreCompatible(
        Patient $patient,
        array $payload
    ): bool {
        $snils = $payload['snils'] ?? null;
        $oms = $payload['oms'] ?? null;
        $documentNumber = $this->normalizeDocument(
            $payload['document_number'] ?? null
        );
        $documentSeries = $this->normalizeDocument(
            $payload['document_series'] ?? null
        );

        $snilsMatch = false;
        $omsMatch = false;
        $documentMatch = false;

        if ($snils && filled($patient->getRawOriginal('snils'))) {
            if ($this->digits($patient->getRawOriginal('snils')) !== $snils) {
                return false;
            }

            $snilsMatch = true;
        }

        if ($oms && filled($patient->getRawOriginal('oms'))) {
            if ($this->normalizeDocument($patient->getRawOriginal('oms')) !== $oms) {
                return false;
            }

            $omsMatch = true;
        }

        if ($documentNumber) {
            $documents = $patient->identityDocuments()->get();

            if ($documents->isNotEmpty()) {
                $documentMatch = $documents->contains(
                    function ($document) use (
                        $payload,
                        $documentNumber,
                        $documentSeries
                    ): bool {
                        if (
                            ! $document->is_active
                            || $document->document_type !== $payload['document_type']
                            || $this->normalizeDocument($document->number) !== $documentNumber
                        ) {
                            return false;
                        }

                        return $documentSeries === null
                            || $this->normalizeDocument($document->series) === $documentSeries;
                    }
                );

                if (! $documentMatch) {
                    return false;
                }
            } elseif (($payload['document_type'] ?? null) === 'passport_rf') {
                $legacyNumber = $this->normalizeDocument(
                    $patient->getRawOriginal('number')
                );
                $legacySeries = $this->normalizeDocument(
                    $patient->getRawOriginal('serial')
                );

                if ($legacyNumber || $legacySeries) {
                    $documentMatch = $legacyNumber === $documentNumber
                        && (
                            $documentSeries === null
                            || $legacySeries === $documentSeries
                        );

                    if (! $documentMatch) {
                        return false;
                    }
                }
            }
        }

        return $snilsMatch || $omsMatch || $documentMatch;
    }

    private function validSnils(string $snils): bool
    {
        if (!preg_match('/^\d{11}$/D', $snils)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $snils[$i] * (9 - $i);
        }
        $expected = $sum < 100 ? $sum : $sum % 101;
        return (int) substr($snils, 9) === ($expected === 100 ? 0 : $expected);
    }

    private function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return $digits !== '' ? $digits : null;
    }

    private function normalizeDocument(mixed $value): ?string
    {
        $normalized = strtoupper(preg_replace(
            '/[^0-9A-Z]/i',
            '',
            (string) $value
        ));

        return $normalized !== '' ? $normalized : null;
    }
}
