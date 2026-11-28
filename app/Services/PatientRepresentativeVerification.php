<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Verification and minimal representative identity cabinet. Never authorizes clinical records. */
final class PatientRepresentativeVerification
{
    public const REQUESTS = 'patient_representative_link_requests';
    public const ACCOUNTS = 'patient_representative_accounts';
    public const REVIEW_EVENTS = 'patient_representative_review_events';
    public const CABINET_EVENTS = 'patient_representative_cabinet_access_events';
    public const GUARDIANSHIP_TYPES = ['guardian', 'trustee'];
    private const PARENT_RECORD_TYPES = ['mother', 'father', 'adoptive_parent'];
    private const PARENT_FORM_TYPES = ['mother', 'father', 'parent'];
    public const RELATIONSHIP_LABELS = [
        'mother' => 'Мать', 'father' => 'Отец', 'parent' => 'Родитель',
        'guardian' => 'Опекун', 'trustee' => 'Попечитель',
    ];
    public const EVIDENCE_RULES = [
        'child_birth_at' => ['required','date_format:Y-m-d','before_or_equal:today'],
        'child_series' => ['required','string','max:50'],
        'child_number' => ['required','string','max:30'],
        'parent_birth_at' => ['required','date_format:Y-m-d','before_or_equal:today'],
        'parent_series' => ['required','string','max:30'],
        'parent_number' => ['required','string','max:30'],
        'relationship' => ['required','in:mother,father,parent,guardian,trustee'],
        'authority_series' => ['nullable','string','max:50','prohibited_unless:relationship,guardian,trustee'],
        'authority_number' => ['required_if:relationship,guardian,trustee','nullable','string','max:100','prohibited_unless:relationship,guardian,trustee'],
        'authority_issued_by' => ['required_if:relationship,guardian,trustee','nullable','string','max:500','prohibited_unless:relationship,guardian,trustee'],
        'authority_issued_at' => ['required_if:relationship,guardian,trustee','nullable','date_format:Y-m-d','prohibited_unless:relationship,guardian,trustee'],
    ];

    public static function guardianshipEnabled(): bool
    {
        return config('patient_representatives.guardianship_enabled') === true;
    }

    public static function parentalPilotEnabled(): bool
    {
        return config('patient_representatives.adoption_enabled') === true;
    }

    public static function exceptionalReviewEnabled(): bool
    {
        return config('patient_representatives.passport_renewal_enabled') === true
            || config('patient_representatives.hold_review_enabled') === true;
    }

    /** In this opt-in pilot the form describes a parent, not the origin of parenthood.
     * Legacy mother/father form values remain compatible; exact documents and recorded
     * identity still have to match. Never accept adoptive_parent as a client form value. */
    private function relationshipMatches(string $stored, string $submitted): bool
    {
        if (self::parentalPilotEnabled() && in_array($submitted, self::PARENT_FORM_TYPES, true)) {
            return in_array($stored, self::PARENT_RECORD_TYPES, true);
        }
        return $stored === $submitted && in_array($stored, ['mother', 'father', 'guardian', 'trustee'], true);
    }

    private function reviewRelationship(string $stored): string
    {
        if (in_array($stored, self::PARENT_RECORD_TYPES, true)) {
            if (self::parentalPilotEnabled()) return 'parent';
            abort_if($stored === 'adoptive_parent', 404);
        }
        abort_unless(in_array($stored, ['mother', 'father', 'guardian', 'trustee'], true), 404);
        return $stored;
    }

    private function isGuardianship(string $type): bool
    {
        return in_array($type, self::GUARDIANSHIP_TYPES, true);
    }

    public const STAFF_REVOCATION_REASONS = [
        'authority_terminated' => 'Прекращение полномочий представителя',
        'document_invalid' => 'Недействительные документы',
        'identity_mismatch' => 'Несоответствие личности',
        'security' => 'Нарушение безопасности',
    ];

    public static function schemaReady(): bool
    {
        return Schema::hasTable(self::REQUESTS) && Schema::hasTable(self::ACCOUNTS)
            && Schema::hasColumns(self::REQUESTS, ['invalidated_at', 'invalidated_by_account_id'])
            && Schema::hasColumns(self::ACCOUNTS, ['revocation_grant_event_id', 'revocation_event_id'])
            && Schema::hasColumn(self::REQUESTS, 'invalidation_event_id')
            && Schema::hasTable('patient_representative_evidence_events')
            && Schema::hasColumn('patient_representative_evidence_events', 'clinic_id')
            && Schema::hasTable(self::REVIEW_EVENTS);
    }

    private function enabled(): void
    {
        abort_unless(config('patient_representatives.verification_enabled') === true, 404);
        abort_unless(self::schemaReady(), 503);
    }

    private function applicant(User $actor): User
    {
        $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
        abort_unless($user && PatientLinkingService::canUseIdentity($user), 403);
        return $user;
    }

    private function clinic(int $id): Clinic
    {
        abort_unless($id > 0, 404);
        return Clinic::query()->whereKey($id)->where('clinic_type', Clinic::TYPE_OUTPATIENT)
            ->where('registration_status', 'active')->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
    }

    private function digest(array $data): string
    {
        $key = (string) config('app.key');
        abort_unless($key !== '', 503);
        return hash_hmac('sha256', serialize($data), $key);
    }

    private function compactIdentifier(?string $value): string
    {
        // Unlike the adult legacy normalizer, do not discard Cyrillic letters in birth certificate series.
        return mb_strtoupper(preg_replace('/[\s\-]+/u', '', (string) $value) ?? '', 'UTF-8');
    }

    private function evidence(array $data): array
    {
        $data = Validator::make($data, self::EVIDENCE_RULES)->validate();
        abort_if($data['relationship'] === 'parent' && !self::parentalPilotEnabled(), 422);
        if ($this->isGuardianship($data['relationship'])) {
            abort_unless(self::guardianshipEnabled(), 422);
            foreach (['authority_series', 'authority_number', 'authority_issued_by'] as $field) {
                // Preserve punctuation and internal spaces: do not conflate distinct order numbers.
                $data[$field] = trim((string) ($data[$field] ?? ''));
            }
            abort_unless($data['authority_number'] !== '' && $data['authority_issued_by'] !== '', 422);
        }
        foreach (['child_series','child_number','parent_series','parent_number'] as $field) {
            $data[$field] = $this->compactIdentifier($data[$field]);
        }
        abort_unless(preg_match('/^[\p{L}\p{N}]{1,50}$/uD', $data['child_series'])
            && preg_match('/^[0-9]{6}$/D', $data['child_number'])
            && preg_match('/^[0-9]{4}$/D', $data['parent_series'])
            && preg_match('/^[0-9]{6}$/D', $data['parent_number']), 422, 'Некорректный формат реквизитов.');
        return $data;
    }

    /** Query exact numeric part, then compare the complete Unicode series. Never pick the first duplicate. */
    private function childDocument(array $data): ?object
    {
        $docs = DB::table('patient_identity_documents')->where('document_type', 'birth_certificate')
            ->where('is_active', true)
            ->whereRaw("regexp_replace(coalesce(number, ''), '[[:space:]-]', '', 'g') = ?", [$data['child_number']])
            ->orderBy('id')->limit(51)->get();
        if ($docs->count() > 50) return null;
        $matches = $docs->filter(fn ($doc) => $this->compactIdentifier($doc->series) === $data['child_series']
            && $this->compactIdentifier($doc->number) === $data['child_number']);
        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function personName(array $row): array
    {
        return array_map(static fn ($value) => mb_strtoupper(trim((string)$value),'UTF-8'), [
            $row['surname'] ?? null, $row['name'] ?? null, $row['patronym'] ?? null,
        ]);
    }

    /** An already linked own chart cannot represent a different person. The pilot requires
     * matching current passport evidence if an own chart exists, not just a common name. */
    private function ownChartEvidence(User $user, object $representative, array $data): ?array
    {
        $own = Patient::query()->without('doctor')->where('user_id',$user->id)->orderBy('id')->limit(2)->lockForUpdate()->get();
        if ($own->isEmpty()) return [];
        if ($own->count() !== 1) return null;
        $chart = $own->first();
        $raw = $chart->getRawOriginal();
        if ($this->personName($raw) !== $this->personName((array)$representative)
            || substr((string)$chart->getRawOriginal('birth_at'),0,10) !== $data['parent_birth_at']) return null;
        $passport = DB::table('patient_identity_documents')->where('patient_id',$chart->id)
            ->where('document_type','passport_rf')->where('is_primary',true)->where('is_active',true)->lockForUpdate()->first();
        if (!$passport || $this->compactIdentifier($passport->series) !== $data['parent_series']
            || $this->compactIdentifier($passport->number) !== $data['parent_number']) return null;
        return [array_intersect_key($raw,array_flip(['id','user_id','surname','name','patronym','birth_at','deleted_at'])),(array)$passport];
    }

    /** One unambiguous active original authority document. Other and power_of_attorney
     * are deliberately not equivalent to a guardianship order. */
    private function guardianshipDocument(object $representative): ?object
    {
        $docs = DB::table('patient_representative_documents')
            ->where('representative_id', $representative->id)->where('document_purpose', 'authority')
            ->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get();
        if ($docs->count() !== 1) return null;
        $doc = $docs->first();
        if (!$doc->is_primary || $doc->document_type !== 'guardianship_order'
            || trim((string) $doc->number) === '' || trim((string) $doc->issued_by) === ''
            || !$doc->issued_at) return null;
        return $doc;
    }

    private function authorityEvidenceMatches(object $doc, array $data, CarbonImmutable $today): bool
    {
        $issued = substr((string) $doc->issued_at, 0, 10);
        return trim((string) $doc->series) === trim((string) ($data['authority_series'] ?? ''))
            && trim((string) $doc->number) === trim((string) ($data['authority_number'] ?? ''))
            && trim((string) $doc->issued_by) === trim((string) ($data['authority_issued_by'] ?? ''))
            && $issued === ($data['authority_issued_at'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $issued)
            && $issued >= $data['child_birth_at'] && $issued <= $today->toDateString();
    }

    /** The child row is locked before checking the attachment and the mutable evidence rows. */
    private function matched(User $user, Clinic $clinic, array $data): ?array
    {
        $type = $data['relationship'];
        if (!array_key_exists($type, self::RELATIONSHIP_LABELS)
            || ($type === 'parent' && !self::parentalPilotEnabled())
            || ($this->isGuardianship($type) && !self::guardianshipEnabled())) return null;
        $document = $this->childDocument($data);
        if (!$document) return null;
        $patient = Patient::query()->without('doctor')->whereKey($document->patient_id)->lockForUpdate()->first();
        if (!$patient || (int) $patient->user_id === (int) $user->id
            || substr((string) $patient->getRawOriginal('birth_at'), 0, 10) !== $data['child_birth_at']) return null;
        $today = CarbonImmutable::now(ClinicAppointmentTime::timezone($clinic));
        $adultAt = CarbonImmutable::parse($data['child_birth_at'], $today->getTimezone())->addYearsNoOverflow(18)->startOfDay();
        $parentAdultAt = CarbonImmutable::parse($data['parent_birth_at'], $today->getTimezone())->addYearsNoOverflow(18)->startOfDay();
        if ($adultAt->lte($today) || $parentAdultAt->gt($today)
            || CarbonImmutable::parse($data['child_birth_at'], $today->getTimezone())->gt($today)) return null;
        // Conservative pilot bounds, independently of any legal determination by the system.
        $transitionAt = CarbonImmutable::parse($data['child_birth_at'], $today->getTimezone())->addYearsNoOverflow(14)->startOfDay();
        if (($type === 'guardian' && $transitionAt->lte($today))
            || ($type === 'trustee' && $transitionAt->gt($today))) return null;
        $scopeEndsAt = $type === 'guardian' ? $transitionAt : $adultAt;
        $attachment = app(PatientIdentityReviewAccess::class)->attachmentSnapshot($patient, (int) $clinic->id);
        if (!$attachment) return null;
        // More than one active birth certificate for this child is ambiguous, even if one matches.
        $childDocs = DB::table('patient_identity_documents')->where('patient_id',$patient->id)
            ->where('document_type','birth_certificate')->where('is_active',true)->limit(2)->lockForUpdate()->get();
        if ($childDocs->count() !== 1) return null;
        // Re-read the complete document identity after taking the child lock.
        $current = $this->childDocument($data);
        if (!$current || (int) $current->id !== (int) $document->id) return null;
        $document = DB::table('patient_identity_documents')->where('id', $current->id)->lockForUpdate()->first();
        if (!$document || !$document->is_active || $document->document_type !== 'birth_certificate'
            || (int) $document->patient_id !== (int) $patient->id
            || $this->compactIdentifier($document->series) !== $data['child_series']
            || $this->compactIdentifier($document->number) !== $data['child_number']) return null;
        $representatives = DB::table('patient_representatives')->where('patient_id', $patient->id)
            ->where('is_active', true)
            ->orderBy('id')->limit(51)->lockForUpdate()->get();
        if ($representatives->count() > 50) return null;
        $matches = [];
        foreach ($representatives as $representative) {
            $passport = DB::table('patient_representative_documents')->where('representative_id', $representative->id)
                ->where('document_purpose', 'identity')->where('document_type', 'passport_rf')
                ->where('is_primary', true)->where('is_active', true)->lockForUpdate()->first();
            if ($passport && $this->compactIdentifier($passport->series) === $data['parent_series']
                && $this->compactIdentifier($passport->number) === $data['parent_number']) {
                $matches[] = [$representative, $passport];
            }
        }
        if (count($matches) !== 1) return null;
        [$representative, $passport] = $matches[0];
        if (!$this->relationshipMatches($representative->representative_type, $data['relationship'])
            || substr((string) $representative->birth_at, 0, 10) !== $data['parent_birth_at']) return null;
        $authority = null;
        if ($this->isGuardianship($type)) {
            $authority = $this->guardianshipDocument($representative);
            if (!$authority || !$this->authorityEvidenceMatches($authority, $data, $today)) return null;
        }
        // Pilot requires stored issuance evidence; the reviewer still checks originals in person.
        foreach ([$document, $passport] as $doc) {
            if (!$doc->issued_at || !$doc->issued_by || substr((string) $doc->issued_at, 0, 10) > $today->toDateString()) return null;
        }
        $ownChart = $this->ownChartEvidence($user,$representative,$data);
        if ($ownChart === null) return null;
        $identityDigest = $this->digest([$this->personName((array)$representative),$data['parent_birth_at'],
            $data['parent_series'],$data['parent_number']]);
        $snapshot = [
            'user' => [(int) $user->id, $user->email, $user->getRawOriginal('email_verified_at')],
            'own_chart' => $ownChart,
            'clinic' => (int) $clinic->id,
            'attachment' => $attachment,
            'child' => array_intersect_key($patient->getRawOriginal(), array_flip(['id','user_id','surname','name','patronym','birth_at','gender','snils','deleted_at'])),
            'representative' => (array) $representative,
            'child_document' => (array) $document,
            'parent_document' => (array) $passport,
        ];
        // Preserve the digest format for already submitted mother/father challenges.
        if ($authority) $snapshot['authority_document'] = (array) $authority;
        $digest = $this->digest($snapshot);
        return compact('patient','representative','document','passport','authority','digest','identityDigest','adultAt','scopeEndsAt');
    }

    /** No raw identifiers are stored. Match and no-match responses have exactly the same shape. */
    public function submit(User $actor, int $clinicId, array $data): array
    {
        $this->enabled();
        return DB::transaction(function () use ($actor,$clinicId,$data): array {
            $user = $this->applicant($actor);
            $clinic = $this->clinic($clinicId);
            $data = $this->evidence($data);
            // Bound repeated submissions, without exposing whether any matched.
            abort_if(DB::table(self::REQUESTS)->where('user_id', $user->id)
                ->where('created_at', '>', now('UTC')->subHour()->toIso8601String())->count() >= 10, 429);
            $match = $this->matched($user, $clinic, $data);
            if ($match) {
                $this->expireDueAccountsForScope(
                    (int) $user->id,
                    (int) $match['patient']->id,
                    (int) $match['representative']->id
                );
            }
            $code = strtoupper(bin2hex(random_bytes(12)));
            $clock = now('UTC')->startOfSecond();
            $expires = $clock->copy()->addMinutes(15);
            $id = DB::table(self::REQUESTS)->insertGetId([
                'user_id'=>$user->id, 'clinic_id'=>$clinicId,
                'patient_id'=>$match ? $match['patient']->id : null,
                'representative_id'=>$match ? $match['representative']->id : null,
                'evidence_digest'=>$match['digest'] ?? null,
                'status'=>'pending', 'code_hash'=>hash('sha256',$code), 'expires_at'=>$expires->toIso8601String(),
                'created_at'=>$clock->toIso8601String(), 'updated_at'=>$clock->toIso8601String(),
            ]);
            return ['request_id'=>(int)$id,'code'=>$code,'expires_at'=>$expires->toIso8601String()];
        }, 3);
    }

    /**
     * Move due records out of the partial unique indexes before a replacement is approved.
     * Any future authorization gate must check BOTH status=active and valid_until > now().
     */
    private function expireDueAccountsForScope(int $userId, int $patientId, int $representativeId): void
    {
        $now = now('UTC')->toIso8601String();
        $query = DB::table(self::ACCOUNTS)
            ->where('status', 'active')
            ->where('valid_until', '<=', $now)
            ->where(function ($query) use ($userId, $patientId, $representativeId): void {
                $query->where('representative_id', $representativeId)
                    ->orWhere(function ($query) use ($userId, $patientId): void {
                        $query->where('user_id', $userId)
                            ->where('patient_id', $patientId);
                    });
            });

        $ids = (clone $query)->lockForUpdate()->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table(self::ACCOUNTS)
            ->whereIn('id', $ids)
            ->where('status', 'active')
            ->update([
                'status' => 'expired',
                'expired_at' => $now,
            ]);
    }

    private function reviewContext(User $actor, int $clinicId, int $requestId, string $code, bool $exceptional = false): array
    {
        $this->enabled();
        // Pilot only for explicitly authorized local administration, not all clinic staff.
        $context = app(PatientIdentityReviewAccess::class)->context($actor, $clinicId, 'administration');
        abort_unless(preg_match('/^[A-F0-9]{24}$/D', $code), 404);
        $query = DB::table(self::REQUESTS)->where('id', $requestId)->where('clinic_id', $clinicId)
            ->where('status','pending')->where('expires_at','>',now('UTC')->toIso8601String())->whereNotNull('patient_id')
            ->whereNull('invalidated_at')->where('code_hash',hash('sha256',$code));
        $candidate = (clone $query)->first(['user_id', 'patient_id']);
        abort_unless($candidate, 404);
        abort_if((int) $candidate->user_id === (int) $actor->id, 403);
        $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
        abort_unless($user && PatientLinkingService::canUseIdentity($user), 404);
        // The applicant and child are locked before pending request rows, as in revocation.
        // Recheck the request after waiting for either lock. A stale preview cannot bypass a withdrawal.
        $patient = Patient::query()->without('doctor')->whereKey($candidate->patient_id)->lockForUpdate()->first();
        abort_unless($patient, 404);
        // Take the membership lock before the challenge. The database revocation trigger
        // runs under that membership lock, so it must not wait on a challenge we hold.
        abort_unless(app(PatientIdentityReviewAccess::class)->attachmentSnapshot($patient, $clinicId), 404);
        $request = $query->where('user_id',$user->id)->where('patient_id',$patient->id)
            ->where('expires_at', '>', now('UTC')->toIso8601String())->lockForUpdate()->first();
        abort_unless($request, 404);
        // Reconstruct from the existing rows, not from caller-supplied patient IDs.
        $representative = DB::table('patient_representatives')->where('id',$request->representative_id)
            ->where('patient_id',$patient->id)->lockForUpdate()->first();
        abort_unless($representative && $representative->is_active, 404);
        $childDocs = DB::table('patient_identity_documents')->where('patient_id',$patient->id)
            ->where('document_type','birth_certificate')->where('is_active',true)->limit(2)->lockForUpdate()->get();
        abort_unless($childDocs->count() === 1, 404);
        $childDoc = $childDocs->first();
        $passport = DB::table('patient_representative_documents')->where('representative_id',$representative->id)
            ->where('document_purpose','identity')->where('document_type','passport_rf')->where('is_primary',true)
            ->where('is_active',true)->lockForUpdate()->first();
        abort_unless($passport, 404);
        $data = [
            'child_birth_at'=>substr((string)$patient->getRawOriginal('birth_at'),0,10),
            'child_series'=>$this->compactIdentifier($childDoc->series), 'child_number'=>$this->compactIdentifier($childDoc->number),
            'parent_birth_at'=>substr((string)$representative->birth_at,0,10),
            'parent_series'=>$this->compactIdentifier($passport->series), 'parent_number'=>$this->compactIdentifier($passport->number),
            'relationship'=>$this->reviewRelationship($representative->representative_type),
        ];
        if ($this->isGuardianship($data['relationship'])) {
            abort_unless(self::guardianshipEnabled(), 404);
            $authority = $this->guardianshipDocument($representative);
            abort_unless($authority, 404);
            $data += [
                'authority_series' => trim((string) $authority->series),
                'authority_number' => trim((string) $authority->number),
                'authority_issued_by' => trim((string) $authority->issued_by),
                'authority_issued_at' => substr((string) $authority->issued_at, 0, 10),
            ];
        }
        // Missing or changed evidence must fail before names are returned.
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$data['child_birth_at'])
            && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$data['parent_birth_at']),404);
        $match = $this->matched($user,$context['clinic'],$data);
        abort_unless($match && (int)$match['patient']->id === (int)$request->patient_id
            && (int)$match['representative']->id === (int)$request->representative_id
            && hash_equals($request->evidence_digest,$match['digest']),404);
        // Recheck the real expiry instant after acquiring locks on mutable evidence.
        abort_unless(CarbonImmutable::parse($request->expires_at)->gt(now('UTC')), 404);
        $plan = null;
        if ($exceptional) {
            abort_unless(self::exceptionalReviewEnabled(), 404);
            $plan = $this->exceptionPlan($context, $request, $match);
        } else {
            $this->assertNoStaffRevocation($request);
        }
        return [$context,$user,$request,$match,$plan];
    }

    private function version(array $context, object $request, ?array $plan = null): string
    {
        $parts = [(int)$context['user']->id, (int)$context['grantId'], (int)$request->id,
            (int)$request->clinic_id, $request->code_hash,$request->evidence_digest];
        if ($plan !== null) {
            $parts[] = 'exceptional-review-v1';
            $parts[] = $plan;
        }
        return $this->digest($parts);
    }

    public function preview(User $actor, int $clinicId, int $requestId, string $code, bool $exceptional = false): array
    {
        return DB::transaction(function () use ($actor,$clinicId,$requestId,$code,$exceptional): array {
            [$context,,$request,$match,$plan] = $this->reviewContext($actor,$clinicId,$requestId,$code,$exceptional);
            $p = $match['patient']; $r = $match['representative'];
            $result = ['request_id'=>(int)$request->id,
                'child_name'=>trim(implode(' ',array_filter([$p->surname,$p->name,$p->patronym]))),
                'child_birth_at'=>substr((string)$p->getRawOriginal('birth_at'),0,10),
                'parent_name'=>trim(implode(' ',array_filter([$r->surname,$r->name,$r->patronym]))),
                'parent_birth_at'=>substr((string)$r->birth_at,0,10),
                'relationship'=>$this->reviewRelationship($r->representative_type),
                'child_document_suffix'=>substr($this->compactIdentifier($match['document']->number),-4),
                'parent_document_suffix'=>substr($this->compactIdentifier($match['passport']->number),-4),
                'authority_document_suffix' => $match['authority'] && mb_strlen((string) $match['authority']->number) > 4
                    ? mb_substr((string) $match['authority']->number, -4) : null,
                'version'=>$this->version($context,$request,$plan)];
            if ($plan !== null) {
                // Never expose the previous identity digest, old passport or stored parent subtype.
                $result['exception_review'] = [
                    'renewal_account_id' => $plan['renewal'] ? (int)$plan['renewal']->id : null,
                    'hold_account_id' => $plan['hold'] ? (int)$plan['hold']->id : null,
                    'hold_reason' => $plan['hold']?->revocation_reason,
                ];
            }
            return $result;
        },3);
    }

    /** Originals and present authority are checked in person. For guardianship the reviewer
     * sets a review cutoff not later than the document's validity, capped below by the pilot.
     * No government registry or clinical authorization is implied. */
    public function approve(User $actor, int $clinicId, int $requestId, string $code, string $version,
        array $originalEvidence, bool $identityChecked, bool $authorityChecked, ?string $authorityReviewUntil = null,
        bool $exceptional = false, array $exceptionEvidence = []): int
    {
        return DB::transaction(function () use ($actor,$clinicId,$requestId,$code,$version,$originalEvidence,$identityChecked,$authorityChecked,$authorityReviewUntil,$exceptional,$exceptionEvidence): int {
            [$context,$user,$request,$match,$plan] = $this->reviewContext($actor,$clinicId,$requestId,$code,$exceptional);
            abort_unless(hash_equals($this->version($context,$request,$plan),$version),409);
            abort_unless($identityChecked && $authorityChecked,422);
            $original = $this->matched($user,$context['clinic'],$this->evidence($originalEvidence));
            abort_unless($original && hash_equals($match['digest'],$original['digest']),422,'Оригиналы документов не совпадают.');
            // Expire due rows before checking the partial unique indexes.
            $this->expireDueAccountsForScope(
                (int) $user->id,
                (int) $request->patient_id,
                (int) $request->representative_id
            );
            // The most recent approved record is the current identity generation. Historic
            // identities remain immutable and cannot be reused after a passport renewal.
            $latest = $this->latestIdentity((int)$user->id);
            if ($plan !== null) {
                $this->assertExceptionEvidence($plan, $match, $exceptionEvidence);
            } else {
                abort_unless($exceptionEvidence === [],422);
                abort_if($latest && !hash_equals($latest->identity_digest,$match['identityDigest']),409);
            }
            // No transfer of an already verified representative to a different account.
            // Account recovery is a separate workflow, even after expiry or revocation.
            abort_if(DB::table(self::ACCOUNTS)->where('representative_id',$request->representative_id)
                ->where('user_id','<>',$user->id)->exists(),409);
            // The child lock serializes competing approvals for the same representative or child.
            abort_if(DB::table(self::ACCOUNTS)->where('status','active')->where(function ($q) use ($request): void {
                $q->where('representative_id',$request->representative_id)->orWhere(function ($q) use ($request): void {
                    $q->where('user_id',$request->user_id)->where('patient_id',$request->patient_id);
                });
            })->exists(),409);
            $verified = now('UTC')->startOfSecond();
            abort_unless(CarbonImmutable::parse($request->expires_at)->gt($verified), 404);
            $limit = $verified->copy()->addDays(90);
            if ($match['scopeEndsAt']->lt($limit)) $limit = $match['scopeEndsAt'];
            if ($match['authority']) {
                $date = Validator::make(['until' => $authorityReviewUntil], ['until' => 'required|date_format:Y-m-d']);
                abort_if($date->fails(), 422);
                $zone = ClinicAppointmentTime::timezone($context['clinic']);
                // Conservative exclusive boundary at the start of the selected date, local clinic time.
                $cutoff = CarbonImmutable::parse($authorityReviewUntil, $zone)->startOfDay();
                abort_unless($cutoff->gt($verified), 422);
                if ($cutoff->lt($limit)) $limit = $cutoff;
            } else {
                abort_unless($authorityReviewUntil === null, 422);
            }
            abort_unless($limit->gt($verified),409);
            // Consume this exact challenge first, within the same transaction. The invalidation
            // function then revokes all old active links and pending matched codes for the account,
            // without touching the approved challenge or the not-yet-created replacement.
            DB::table(self::REQUESTS)->where('id',$request->id)->update(['status'=>'approved','code_hash'=>null,
                'reviewed_by_user_id'=>$context['user']->id,'decided_at'=>$verified->toIso8601String(),'updated_at'=>$verified->toIso8601String()]);
            if ($plan !== null && $plan['renewal']) {
                DB::select('SELECT nh_rep_evidence_invalidate(?, CAST(? AS bigint), ?)',
                    ['user',(int)$user->id,'identity_renewed']);
            }
            if ($plan !== null && $plan['hold']) {
                $this->invalidatePendingForAccount($plan['hold'], $verified->toIso8601String());
            }
            $id = DB::table(self::ACCOUNTS)->insertGetId([
                'request_id'=>$request->id,'user_id'=>$user->id,'patient_id'=>$request->patient_id,
                'representative_id'=>$request->representative_id,'clinic_id'=>$clinicId,
                'verified_by_user_id'=>$context['user']->id,'review_grant_event_id'=>$context['grantId'],
                'status'=>'active','evidence_digest'=>$match['digest'],'identity_digest'=>$match['identityDigest'],
                'verified_at'=>$verified->toIso8601String(),'valid_until'=>$limit->toIso8601String(),
            ]);
            if ($plan !== null) {
                foreach (['renewal'=>'passport_renewal','hold'=>'hold_release'] as $key=>$kind) {
                    if ($plan[$key]) DB::table(self::REVIEW_EVENTS)->insert([
                        'kind'=>$kind, 'previous_account_id'=>$plan[$key]->id,
                        'replacement_account_id'=>$id, 'occurred_at'=>$verified->toIso8601String(),
                    ]);
                }
            }
            return (int)$id;
        },3);
    }

    /** A separate, deliberately narrow pilot. No generic patient context, clinical access,
     * session impersonation or authorization of existing patient routes. */
    public static function cabinetEnabled(): bool
    {
        return config('patient_representatives.cabinet_enabled') === true
            && config('patient_representatives.verification_enabled') === true
            && config('patient_identity_review.enabled') === true;
    }

    /** Read one verified child identity summary and persist the access event before returning.
     * Keep locks in the same order as challenge approval: user, clinic, child, attachment,
     * evidence rows, confirmation. Never return an Eloquent model or a medical record. */
    public function openCabinet(User $actor, int $accountId): array
    {
        abort_unless(self::cabinetEnabled(), 404);
        $this->enabled();
        abort_unless(Schema::hasTable(self::CABINET_EVENTS), 503);
        return DB::transaction(function () use ($actor, $accountId): array {
            $user = $this->applicant($actor);
            $owned = DB::table(self::ACCOUNTS)->where('id', $accountId)->where('user_id', $user->id)
                ->where('status', 'active')->where('valid_until', '>', now('UTC')->toIso8601String())->first();
            abort_unless($owned, 404);
            $clinic = $this->clinic((int) $owned->clinic_id);
            $patient = Patient::query()->without('doctor')->whereKey($owned->patient_id)->lockForUpdate()->first();
            // Deliberately conservative pilot: no child with a separate linked account,
            // no access from age fourteen onward, even if representation is still verified.
            abort_unless($patient && $patient->user_id === null, 404);
            $birth = substr((string) $patient->getRawOriginal('birth_at'), 0, 10);
            $zone = ClinicAppointmentTime::timezone($clinic);
            $today = CarbonImmutable::now($zone);
            abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $birth), 404);
            $birthDate = CarbonImmutable::parse($birth, $zone)->startOfDay();
            abort_if($birthDate->gt($today) || $birthDate->addYearsNoOverflow(14)->lte($today), 404);
            abort_unless(app(PatientIdentityReviewAccess::class)->attachmentSnapshot($patient, (int) $clinic->id), 404);

            // Revalidate the live evidence using the same matching algorithm. The approved
            // digest binds the historic decision; do not compare a freshly computed full
            // snapshot, since phone/address/updated_at and doctor changes are not identity changes.
            $docs = DB::table('patient_identity_documents')->where('patient_id', $patient->id)
                ->where('document_type', 'birth_certificate')->where('is_active', true)
                ->orderBy('id')->limit(2)->lockForUpdate()->get();
            abort_unless($docs->count() === 1, 404);
            $document = $docs->first();
            $representative = DB::table('patient_representatives')->where('id', $owned->representative_id)
                ->where('patient_id', $patient->id)->where('is_active', true)->lockForUpdate()->first();
            abort_unless($representative, 404);
            $type = $this->reviewRelationship((string) $representative->representative_type);
            abort_if($type === 'trustee' || ($type === 'guardian' && !self::guardianshipEnabled()), 404);
            $passport = DB::table('patient_representative_documents')->where('representative_id', $representative->id)
                ->where('document_purpose', 'identity')->where('document_type', 'passport_rf')
                ->where('is_primary', true)->where('is_active', true)->lockForUpdate()->first();
            abort_unless($passport, 404);
            $data = [
                'child_birth_at' => $birth, 'child_series' => (string) $document->series,
                'child_number' => (string) $document->number,
                'parent_birth_at' => substr((string) $representative->birth_at, 0, 10),
                'parent_series' => (string) $passport->series, 'parent_number' => (string) $passport->number,
                'relationship' => $type,
            ];
            if ($type === 'guardian') {
                $authority = $this->guardianshipDocument($representative);
                abort_unless($authority, 404);
                $data += ['authority_series' => $authority->series,
                    'authority_number' => $authority->number, 'authority_issued_by' => $authority->issued_by,
                    'authority_issued_at' => substr((string) $authority->issued_at, 0, 10)];
            }
            // Invalid historic or changed data must not expose validation details.
            try {
                $data = $this->evidence($data);
            } catch (\Illuminate\Validation\ValidationException $error) {
                abort(404);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
                if ($error->getStatusCode() === 422) abort(404);
                throw $error;
            }
            $match = $this->matched($user, $clinic, $data);
            abort_unless($match && (int) $match['patient']->id === (int) $owned->patient_id
                && (int) $match['representative']->id === (int) $owned->representative_id
                && hash_equals($owned->identity_digest, $match['identityDigest']), 404);
            // Source-change triggers preserve the irreversible generation even when old
            // fields are restored. Take the final lock and recheck all terminal conditions.
            $account = DB::table(self::ACCOUNTS)->where('id', $accountId)->where('user_id', $user->id)
                ->where('status', 'active')->lockForUpdate()->first();
            $clock = CarbonImmutable::now('UTC')->startOfSecond();
            abort_unless($account && (int) $account->patient_id === (int) $patient->id
                && (int) $account->representative_id === (int) $representative->id
                && (int) $account->clinic_id === (int) $clinic->id
                && CarbonImmutable::parse($account->verified_at)->lte($clock)
                && CarbonImmutable::parse($account->valid_until)->gt($clock)
                && $birthDate->addYearsNoOverflow(14)->gt($clock), 404);
            $approved = DB::table(self::REQUESTS)->where('id', $account->request_id)
                ->where('status', 'approved')->where('user_id', $user->id)
                ->where('patient_id', $patient->id)->where('representative_id', $representative->id)
                ->where('clinic_id', $clinic->id)->where('reviewed_by_user_id', $account->verified_by_user_id)
                ->whereNull('invalidated_at')->whereNull('code_hash')->first();
            $latest = $this->latestIdentity((int) $user->id);
            abort_unless($approved && $latest && hash_equals($account->evidence_digest, $approved->evidence_digest)
                && hash_equals($account->identity_digest, $latest->identity_digest), 404);
            $this->assertNoStaffRevocation($account);
            abort_unless(self::cabinetEnabled() && PatientLinkingService::canUseIdentity($user), 403);
            DB::table(self::CABINET_EVENTS)->insert([
                'account_id' => $accountId, 'action' => 'identity_summary_opened',
                'occurred_at' => $clock->toIso8601String(),
            ]);
            // Explicit field allowlist. No card ID, documents, type of parenthood,
            // diagnoses, visits, messages, test results or clinical data.
            $name = trim(implode(' ', array_filter([
                (string) $patient->getRawOriginal('surname'), (string) $patient->getRawOriginal('name'),
                (string) $patient->getRawOriginal('patronym'),
            ], fn ($part) => trim($part) !== '')));
            return ['account_id' => $accountId, 'child_name' => $name, 'birth_at' => $birth,
                'clinic_name' => (string) $clinic->name,
                'valid_until' => CarbonImmutable::parse($account->valid_until)->setTimezone($zone)->format('d.m.Y H:i T')];
        }, 3);
    }

    public function withdraw(User $actor, int $requestId): void
    {
        $this->enabled();
        DB::transaction(function () use ($actor,$requestId): void {
            $user = $this->applicant($actor);
            $request = DB::table(self::REQUESTS)->where('id',$requestId)->where('user_id',$user->id)->lockForUpdate()->first();
            abort_unless($request,404);
            abort_unless($request->status === 'pending',409);
            DB::table(self::REQUESTS)->where('id',$request->id)->update(['status'=>'withdrawn','code_hash'=>null,'decided_at'=>now('UTC')->toIso8601String(),'updated_at'=>now('UTC')->toIso8601String()]);
        },3);
    }

    /** Owner withdrawal preserves the old verification; a subsequent approval creates a new row. */
    public function revoke(User $actor, int $accountId): void
    {
        $this->enabled();
        DB::transaction(function () use ($actor,$accountId): void {
            $user = $this->applicant($actor);
            $scope = DB::table(self::ACCOUNTS)->where('id',$accountId)->where('user_id',$user->id);
            $candidate = (clone $scope)->first(['patient_id']);
            abort_unless($candidate,404);
            // Serialize with matching and approval even if another account is claiming the same parent.
            // Include soft-deleted charts so an owner may still withdraw their own historical link.
            abort_unless(DB::table('patients')->where('id',$candidate->patient_id)->lockForUpdate()->first(['id']),404);
            $record = $scope->where('patient_id',$candidate->patient_id)->lockForUpdate()->first();
            abort_unless($record,404);
            if (in_array($record->status, ['revoked', 'expired'], true)) return;
            $now = now('UTC')->toIso8601String();
            // Use the same database time comparison as scope expiry, under the existing row lock.
            $expired = DB::table(self::ACCOUNTS)->where('id', $record->id)
                ->where('status', 'active')->where('valid_until', '<=', $now)
                ->update(['status' => 'expired', 'expired_at' => $now]);
            if ($expired === 1) return;
            DB::table(self::ACCOUNTS)->where('id',$record->id)->update(['status'=>'revoked','revoked_at'=>$now,
                'revoked_by_user_id'=>$user->id,'revocation_reason'=>'owner_withdrawal']);

            $this->invalidatePendingForAccount($record, $now);
        },3);
    }

    /** Match the same representation, including an alternate account claiming that parent. */
    private function representationScope($query, object $record)
    {
        return $query->where('patient_id', $record->patient_id)
            ->where(function ($q) use ($record): void {
                $q->where('representative_id', $record->representative_id)
                    ->orWhere('user_id', $record->user_id);
            });
    }

    /** Keep public receipts neutral. Old codes cannot be used after the transaction commits. */
    private function invalidatePendingForAccount(object $record, $clock): void
    {
        $this->representationScope(DB::table(self::REQUESTS), $record)
            ->where('status', 'pending')->whereNull('invalidated_at')->update([
                'code_hash' => null,
                'invalidated_by_account_id' => $record->id,
                'invalidated_at' => $clock,
                'updated_at' => $clock,
            ]);
    }

    private function latestIdentity(int $userId): ?object
    {
        // Caller holds applicant's user lock; approvals are serialized across all children.
        return DB::table(self::ACCOUNTS)->where('user_id',$userId)->orderByDesc('id')->first();
    }

    private function unresolvedStaffRevocations(object $request)
    {
        return $this->representationScope(DB::table(self::ACCOUNTS), $request)
            ->where('status','revoked')->whereNotNull('revocation_grant_event_id')
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from(self::REVIEW_EVENTS.' as resolution')
                    ->whereColumn('resolution.previous_account_id',self::ACCOUNTS.'.id')
                    ->where('resolution.kind','hold_release');
            });
    }

    /** Ordinary review never lifts a hold, even when the exceptional pilot is enabled. */
    private function assertNoStaffRevocation(object $request): void
    {
        abort_if($this->unresolvedStaffRevocations($request)->exists(),404);
    }

    /** Only an already verified same account, same child, same representative and same clinic.
     * No recovery of another person's account, change of name/birth date or cross-clinic override. */
    private function exceptionPlan(array $context, object $request, array $match): array
    {
        $latest = $this->latestIdentity((int)$request->user_id);
        abort_unless($latest,404);
        $reviewer = (int)$context['user']->id;
        $renewal = null;
        if (!hash_equals($latest->identity_digest,$match['identityDigest'])) {
            abort_unless(config('patient_representatives.passport_renewal_enabled') === true,404);
            // A prior identity cannot be reactivated after rotation, even with its former digits.
            abort_if(DB::table(self::ACCOUNTS)->where('user_id',$request->user_id)
                ->where('identity_digest',$match['identityDigest'])->exists(),409);
            $renewal = DB::table(self::ACCOUNTS)->where('user_id',$request->user_id)
                ->where('patient_id',$request->patient_id)->where('representative_id',$request->representative_id)
                ->where('clinic_id',$request->clinic_id)->where('identity_digest',$latest->identity_digest)
                ->whereIn('status',['revoked','expired'])->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($renewal,404);
            abort_if((int)$renewal->verified_by_user_id === $reviewer,403);
        }
        $holds = $this->unresolvedStaffRevocations($request)->orderBy('id')->limit(2)->lockForUpdate()->get();
        $hold = null;
        if ($holds->isNotEmpty()) {
            abort_unless(config('patient_representatives.hold_review_enabled') === true && $holds->count() === 1,404);
            $hold = $holds->first();
            abort_unless((int)$hold->user_id === (int)$request->user_id
                && (int)$hold->representative_id === (int)$request->representative_id
                && (int)$hold->clinic_id === (int)$request->clinic_id,404);
            abort_if((int)$hold->revoked_by_user_id === $reviewer,403);
        }
        abort_unless($renewal || $hold,404);
        return ['identity_generation_id'=>(int)$latest->id,'renewal'=>$renewal,'hold'=>$hold];
    }

    private function assertExceptionEvidence(array $plan, array $match, array $data): void
    {
        if ($plan['renewal']) {
            abort_unless(($data['renewal_checked'] ?? false) === true,422);
            $series = $this->compactIdentifier($data['previous_passport_series'] ?? null);
            $number = $this->compactIdentifier($data['previous_passport_number'] ?? null);
            abort_unless(preg_match('/^[0-9]{4}$/D',$series) && preg_match('/^[0-9]{6}$/D',$number),422);
            $previous = $this->digest([$this->personName((array)$match['representative']),
                substr((string)$match['representative']->birth_at,0,10),$series,$number]);
            abort_unless(hash_equals($plan['renewal']->identity_digest,$previous),422);
        } else {
            abort_if(isset($data['previous_passport_series']) || isset($data['previous_passport_number'])
                || ($data['renewal_checked'] ?? false),422);
        }
        if ($plan['hold']) {
            abort_unless(($data['hold_checked'] ?? false) === true,422);
        } else {
            abort_if(($data['hold_checked'] ?? false),422);
        }
    }

    /** No directory or new access to personal/clinical data: use an already known local chart ID
     * and confirmation number. An applicant's consent or active login is not required for safety revocation. */
    private function staffRevocationContext(User $actor, int $clinicId, int $patientId, int $accountId): array
    {
        $this->enabled();
        $access = app(PatientIdentityReviewAccess::class);
        $context = $access->context($actor, $clinicId, 'administration');
        abort_unless($patientId > 0 && $accountId > 0, 404);
        $scope = DB::table(self::ACCOUNTS)->where('id', $accountId)
            ->where('clinic_id', $clinicId)->where('patient_id', $patientId)->where('status', 'active');
        $candidate = (clone $scope)->first(['user_id']);
        abort_unless($candidate, 404);
        abort_if((int) $candidate->user_id === (int) $context['user']->id, 403);
        // Same user -> patient -> account order as owner withdrawal and approval.
        abort_unless(DB::table('users')->where('id', $candidate->user_id)->lockForUpdate()->first(['id']), 404);
        $patient = Patient::query()->without('doctor')->whereKey($patientId)->lockForUpdate()->first();
        abort_unless($patient, 404);
        $attachment = $access->attachmentSnapshot($patient, $clinicId);
        abort_unless($attachment, 404);
        $record = $scope->where('user_id', $candidate->user_id)
            ->where('valid_until', '>', now('UTC')->toIso8601String())->lockForUpdate()->first();
        abort_unless($record, 404);
        // A no-longer-active representative can still have their verification revoked.
        $representative = DB::table('patient_representatives')->where('id', $record->representative_id)
            ->where('patient_id', $patientId)->lockForUpdate()->first();
        abort_unless($representative, 404);
        $version = $this->digest(['staff-revocation-v1', (int) $context['user']->id,
            (int) $context['grantId'], $attachment, (array) $record,
            (array) $representative]);
        return [$context, $record, $version];
    }

    public function previewStaffRevocation(User $actor, int $clinicId, int $patientId, int $accountId): array
    {
        return DB::transaction(function () use ($actor, $clinicId, $patientId, $accountId): array {
            [, $record, $version] = $this->staffRevocationContext($actor, $clinicId, $patientId, $accountId);
            return ['account_id' => (int) $record->id, 'patient_id' => (int) $record->patient_id,
                'request_id' => (int) $record->request_id, 'clinic_id' => (int) $record->clinic_id,
                'verified_at' => $record->verified_at, 'valid_until' => $record->valid_until,
                'version' => $version];
        }, 3);
    }

    public function revokeByStaff(User $actor, int $clinicId, int $patientId, int $accountId,
        string $version, string $reason, bool $checked): void
    {
        DB::transaction(function () use ($actor, $clinicId, $patientId, $accountId, $version, $reason, $checked): void {
            [$context, $record, $current] = $this->staffRevocationContext($actor, $clinicId, $patientId, $accountId);
            abort_unless(hash_equals($current, $version), 409);
            abort_unless($checked && array_key_exists($reason, self::STAFF_REVOCATION_REASONS), 422);
            $clock = now('UTC')->toIso8601String();
            $updated = DB::table(self::ACCOUNTS)->where('id', $record->id)->where('status', 'active')
                ->where('valid_until', '>', $clock)->update([
                    'status' => 'revoked', 'revoked_at' => $clock,
                    'revoked_by_user_id' => $context['user']->id, 'revocation_reason' => $reason,
                    'revocation_grant_event_id' => $context['grantId'],
                ]);
            abort_unless($updated === 1, 409);
            $this->invalidatePendingForAccount($record, $clock);
        }, 3);
    }
}
