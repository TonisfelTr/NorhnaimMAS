<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DevelopmentAuthAccess;
use App\Support\PatientClinicRevocation;
use Illuminate\Support\Facades\DB;

/**
 * Explicit patient consent followed by a decision of the exact clinic.
 * A pending request never grants clinical access.
 */
final class PatientClinicAttachmentRequests
{
    public const TABLE = 'patient_clinic_attachment_requests';

    /** Patient-facing catalogue and own history only. No lookup by supplied patient ID. */
    public function portal(User $actor, ?int $clinicId, string $search = '', string $doctorSearch = ''): array
    {
        $user = $this->account($actor, 'patients', 'patient');
        $patients = Patient::query()->without('doctor')->where('user_id', $user->id)->orderBy('id')->limit(2)->get(['id','name']);
        $hasPatient = $patients->count() === 1;
        $patient = $hasPatient ? $patients->first() : null;
        $links = collect();
        $requests = collect();
        $privateLinks = collect();
        $clinics = collect();
        $doctors = collect();
        $selectedClinic = null;
        if (!$hasPatient) return compact('patient','hasPatient','links','requests','privateLinks','clinics','doctors','selectedClinic');
        $patientId = (int) $patient->id;
        $links = DB::table('patient_clinics as pc')->join('clinics as c','c.id','=','pc.clinic_id')
            ->leftJoin('doctors as d','d.id','=','pc.doctor_id')
            ->where('pc.patient_id',$patientId)->where('pc.clinic_id','>',0)
            ->select('pc.clinic_id','pc.doctor_id','pc.is_active','pc.is_primary','pc.attached_at','pc.detached_at',
                'c.name as clinic_name','c.address','c.clinic_type','c.deleted_at as clinic_deleted_at','c.registration_status as clinic_registration_status',
                'd.surname as doctor_surname','d.name as doctor_name','d.patronym as doctor_patronym')
            ->orderByDesc('pc.is_active')->orderByDesc('pc.is_primary')->orderBy('c.name')->get();
        $requests = DB::table(self::TABLE.' as r')->join('clinics as c','c.id','=','r.clinic_id')->join('doctors as d','d.id','=','r.doctor_id')
            ->where('r.patient_id',$patientId)->where('r.requested_by_user_id',$user->id)
            ->select('r.id','r.clinic_id','r.status','r.created_at','r.decided_at','c.name as clinic_name',
                'd.surname as doctor_surname','d.name as doctor_name','d.patronym as doctor_patronym')
            ->orderByRaw("CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.id')->paginate(20,['*'],'history_page')->withQueryString();
        $privateLinks = DB::table('private_practice_patients as pc')->join('doctors as d','d.id','=','pc.doctor_id')
            ->where('pc.patient_id',$patientId)->select('pc.is_active','d.surname as doctor_surname','d.name as doctor_name','d.patronym as doctor_patronym')
            ->orderByDesc('pc.is_active')->orderBy('d.surname')->get();
        $clinics = Clinic::query()->where('id','>',0)->where('registration_status','active')
            ->where('clinic_type',Clinic::TYPE_OUTPATIENT)->whereNull('deleted_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('name','ilike','%'.$search.'%')->orWhere('address','ilike','%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->paginate(20,['id','name','address'],'clinics_page')->withQueryString();
        if ($clinicId !== null) {
            $selectedClinic = $this->clinic($clinicId, false);
            $date = now(ClinicAppointmentTime::timezone($selectedClinic))->toDateString();
            // Bounded catalogue search. Reuse the exact service validation, without write locks.
            // Submission and approval still revalidate all conditions under locks.
            $candidates = Doctor::query()->whereNotNull('user_id')->whereExists(function ($q) use ($clinicId,$date): void {
                $q->selectRaw('1')->from('clinic_doctors as cd')->whereColumn('cd.doctor_id','doctors.id')
                    ->where('cd.clinic_id',$clinicId)->where('cd.status','active')
                    ->where(fn ($s) => $s->whereNull('cd.started_at')->orWhereDate('cd.started_at','<=',$date))
                    ->where(fn ($s) => $s->whereNull('cd.ended_at')->orWhereDate('cd.ended_at','>=',$date));
            })->when($doctorSearch !== '', fn ($q) => $q->where(fn ($s) => $s->where('surname','ilike','%'.$doctorSearch.'%')
                ->orWhere('name','ilike','%'.$doctorSearch.'%')->orWhere('profession','ilike','%'.$doctorSearch.'%')))
                ->orderBy('surname')->orderBy('name')->orderBy('id')->paginate(20,['id'],'doctors_page')->withQueryString();
            $visible = collect();
            foreach ($candidates as $candidate) {
                try {
                    $doctor = $this->doctor($selectedClinic, (int) $candidate->id, false);
                    $visible->push((object) ['id'=>(int)$doctor->id,'surname'=>$doctor->surname,'name'=>$doctor->name,
                        'patronym'=>$doctor->patronym,'profession'=>$doctor->profession]);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
                    if (!in_array($error->getStatusCode(), [403,404], true)) throw $error;
                }
            }
            // Paginator still represents candidate pages, including pages with no eligible doctors.
            $doctors = $candidates->setCollection($visible);
        }
        return compact('patient','hasPatient','links','requests','privateLinks','clinics','doctors','selectedClinic');
    }

    /** Navigation only. The destination independently authorizes every request. */
    public function canReviewPortal(?User $actor): bool
    {
        if (config('patient_attachments.enabled') !== true || !$actor
            || !$actor->hasRole('clinic_admin') || $actor->hasRole('admins')) {
            return false;
        }
        foreach ([self::TABLE, 'patient_clinic_revocation_events', 'patient_clinic_revoked_visits'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) return false;
        }
        try {
            $reviewer = $this->account($actor, 'clinic_admin', 'clinic');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            if ($error->getStatusCode() === 403) return false;
            throw $error;
        }
        return $this->reviewableClinics($reviewer)->exists();
    }

    private function reviewableClinics(User $reviewer): \Illuminate\Database\Query\Builder
    {
        return DB::table('clinic_user_memberships as m')->join('clinics as c','c.id','=','m.clinic_id')
            ->where('m.user_id',$reviewer->id)->where('m.role','clinic_admin')->where('m.status','active')
            ->where('c.id','>',0)->where('c.registration_status','active')->where('c.clinic_type',Clinic::TYPE_OUTPATIENT)
            ->whereNull('c.deleted_at');
    }

    /** Local reviewer sees only consent requests submitted to their exact clinic. */
    public function reviewPortal(User $actor, ?int $clinicId): array
    {
        $reviewer = $this->account($actor, 'clinic_admin', 'clinic');
        $clinics = $this->reviewableClinics($reviewer)->orderBy('c.name')->get(['c.id','c.name','c.address']);
        $selectedClinic = $clinicId === null ? $clinics->first() : $clinics->first(fn ($c) => (int)$c->id === $clinicId);
        abort_if($clinicId !== null && !$selectedClinic, 404);
        $requests = collect();
        if ($selectedClinic) {
            $requests = DB::table(self::TABLE.' as r')->join('patients as p','p.id','=','r.patient_id')->join('doctors as d','d.id','=','r.doctor_id')
                ->where('r.clinic_id',$selectedClinic->id)->whereColumn('r.requested_by_user_id','p.user_id')
                // Recheck the direct grant in the actual data query, not just the selector.
                ->whereExists(function ($q) use ($reviewer): void {
                    $q->selectRaw('1')->from('clinic_user_memberships as m')->whereColumn('m.clinic_id','r.clinic_id')
                        ->where('m.user_id',$reviewer->id)->where('m.role','clinic_admin')->where('m.status','active');
                })->select('r.id','r.status','r.created_at','r.decided_at',
                    'd.surname as doctor_surname','d.name as doctor_name','d.patronym as doctor_patronym')
                // Closed requests retain administrative history, not live demographics.
                ->selectRaw("CASE WHEN r.status = 'pending' THEN p.surname ELSE NULL END as surname,
                    CASE WHEN r.status = 'pending' THEN p.name ELSE NULL END as name,
                    CASE WHEN r.status = 'pending' THEN p.patronym ELSE NULL END as patronym,
                    CASE WHEN r.status = 'pending' THEN p.birth_at ELSE NULL END as birth_at")
                ->orderByRaw("CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.id')->paginate(25)->withQueryString();
        }
        return compact('clinics','selectedClinic','requests');
    }

    public function submit(User $actor, int $clinicId, int $doctorId): int
    {
        return DB::transaction(function () use ($actor, $clinicId, $doctorId): int {
            $patientUser = $this->account($actor, 'patients', 'patient');
            $clinic = $this->clinic($clinicId);
            $patient = $this->ownedPatient($patientUser);
            $current = $this->membership((int) $patient->id, $clinicId);
            $pending = DB::table(self::TABLE)->where('patient_id', $patient->id)
                ->where('clinic_id', $clinicId)->where('status', 'pending')->lockForUpdate()->first();
            if ($pending) {
                abort_unless((int) $pending->requested_by_user_id === (int) $patientUser->id
                    && (int) $pending->doctor_id === $doctorId, 409,
                    'Уже есть другая заявка. Сначала отзовите её.');
                return (int) $pending->id;
            }
            abort_if($current && $current->is_active && (int) $current->doctor_id === $doctorId,
                409, 'Пациент уже прикреплён к этому врачу.');
            $this->doctor($clinic, $doctorId);
            $snapshot = $this->snapshot($current);

            return (int) DB::table(self::TABLE)->insertGetId([
                'patient_id' => $patient->id,
                'clinic_id' => $clinicId,
                'doctor_id' => $doctorId,
                'requested_by_user_id' => $patientUser->id,
                'status' => 'pending',
                'previous_membership' => $snapshot === null ? null : json_encode($snapshot, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function approve(User $actor, int $requestId): void
    {
        $this->decide($actor, $requestId, 'approved');
    }

    public function reject(User $actor, int $requestId): void
    {
        $this->decide($actor, $requestId, 'rejected');
    }

    private function decide(User $actor, int $requestId, string $decision): void
    {
        DB::transaction(function () use ($actor, $requestId, $decision): void {
            $reviewer = $this->account($actor, 'clinic_admin', 'clinic');
            // Scope the request to an active direct membership before inspecting the patient.
            // The global Gate and inherited organizational access are deliberately not used.
            $candidate = DB::table(self::TABLE.' as r')->where('r.id', $requestId)
                ->whereExists(function ($q) use ($reviewer): void {
                    $q->selectRaw('1')->from('clinic_user_memberships as m')
                        ->whereColumn('m.clinic_id', 'r.clinic_id')->where('m.user_id', $reviewer->id)
                        ->where('m.role', 'clinic_admin')->where('m.status', 'active');
                })->first(['r.id', 'r.clinic_id', 'r.patient_id']);
            abort_unless($candidate, 404);
            $clinic = $this->clinic((int) $candidate->clinic_id);
            $membership = DB::table('clinic_user_memberships')->where('clinic_id', $clinic->id)
                ->where('user_id', $reviewer->id)->where('role', 'clinic_admin')
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($membership, 403);
            // Use the same patient row lock as the booking workflows.
            $patient = Patient::query()->without('doctor')->whereKey($candidate->patient_id)->lockForUpdate()->first();
            abort_unless($patient, 404);
            $request = DB::table(self::TABLE)->where('id', $requestId)
                ->where('clinic_id', $clinic->id)->where('patient_id', $patient->id)
                ->lockForUpdate()->first();
            abort_unless($request, 404);
            abort_unless((int) $request->requested_by_user_id !== (int) $reviewer->id, 403);
            $this->assertPending($request);

            if ($decision === 'approved') {
                // Re-check the original patient's account and actual ownership.
                $patientUser = User::query()->find($request->requested_by_user_id);
                abort_unless($patientUser, 403);
                $patientUser = $this->account($patientUser, 'patients', 'patient');
                abort_unless((int) $patient->user_id === (int) $patientUser->id, 403);
                // Do not approve an ambiguous account-to-chart mapping.
                abort_unless(Patient::query()->without('doctor')->where('user_id', $patientUser->id)->count() === 1, 409);
                $current = $this->membership((int) $patient->id, (int) $clinic->id);
                $expected = $request->previous_membership === null ? null
                    : json_decode((string) $request->previous_membership, true, 512, JSON_THROW_ON_ERROR);
                // PostgreSQL jsonb does not preserve key order. Normalize before strict comparison.
                $actual = $this->snapshot($current);
                if (is_array($expected)) ksort($expected);
                if (is_array($actual)) ksort($actual);
                abort_unless($expected === $actual, 409,
                    'Прикрепление изменилось после подачи заявки. Подайте новую заявку.');
                $doctor = $this->doctor($clinic, (int) $request->doctor_id);
                $now = now();
                if ($current) {
                    $changes = ['doctor_id' => $doctor->id, 'updated_at' => $now];
                    if (!$current->is_active) {
                        // Do not silently restore a legacy reservation when reactivating a link.
                        // Approval is not consent to cancel visits on the patient's behalf.
                        $plan = PatientClinicDetachmentPlan::inspect($patient, $clinic, $current);
                        abort_if($plan['blockers'] !== [] || $plan['cancellable'] !== [], 409,
                            'Сначала необходимо урегулировать незавершённые приёмы прежнего прикрепления.');
                        // Also cover legacy inactive links and records added while inactive.
                        // Reactivation must never make a previously issued invitation live.
                        $this->recordRevocation($patient, $clinic, $current, $reviewer, 'reattachment_guard');
                        // Reattachment never silently makes another clinic non-primary.
                        $changes += ['is_active' => true, 'is_primary' => false,
                            'attached_at' => $now, 'detached_at' => null];
                    }
                    DB::table('patient_clinics')->where('id', $current->id)->update($changes);
                } else {
                    // Do not overwrite an attachment established concurrently outside this workflow.
                    $inserted = DB::table('patient_clinics')->insertOrIgnore([
                        'patient_id' => $patient->id, 'clinic_id' => $clinic->id,
                        'doctor_id' => $doctor->id, 'is_active' => true, 'is_primary' => false,
                        'attached_at' => $now, 'detached_at' => null, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    abort_unless($inserted === 1, 409, 'Прикрепление уже изменилось.');
                }
            }
            $this->finish($requestId, $reviewer, $decision);
        }, 3);
    }

    public function withdraw(User $actor, int $requestId): void
    {
        DB::transaction(function () use ($actor, $requestId): void {
            $patientUser = $this->account($actor, 'patients', 'patient');
            $patient = $this->ownedPatient($patientUser);
            $request = DB::table(self::TABLE)->where('id', $requestId)
                ->where('patient_id', $patient->id)->where('requested_by_user_id', $patientUser->id)
                ->lockForUpdate()->first();
            abort_unless($request, 404);
            $this->assertPending($request);
            $this->finish($requestId, $patientUser, 'withdrawn');
        }, 3);
    }

    /** Read-only preview of the patient's own outpatient detachment. No HTTP routes yet. */
    public function previewDetachment(User $actor, int $clinicId): array
    {
        return DB::transaction(function () use ($actor, $clinicId): array {
            [, $clinic, $patient, $current] = $this->detachmentContext($actor, $clinicId);
            return PatientClinicDetachmentPlan::inspect($patient, $clinic, $current);
        }, 3);
    }

    /** Explicit confirmation is required to cancel any future appointment. */
    public function detach(User $actor, int $clinicId, ?string $confirmationToken = null): int
    {
        return DB::transaction(function () use ($actor, $clinicId, $confirmationToken): int {
            [$user, $clinic, $patient, $current] = $this->detachmentContext($actor, $clinicId);
            $plan = PatientClinicDetachmentPlan::inspect($patient, $clinic, $current);
            PatientClinicDetachmentPlan::cancelConfirmed($user, $patient, $clinic, $plan, $confirmationToken);
            $pending = DB::table(self::TABLE)->where('patient_id', $patient->id)
                ->where('clinic_id', $clinicId)->where('status', 'pending')->lockForUpdate()->first();
            if ($pending) {
                abort_unless((int) $pending->requested_by_user_id === (int) $user->id, 409,
                    'Сначала необходимо урегулировать предыдущую заявку.');
                $this->finish((int) $pending->id, $user, 'withdrawn');
            }
            $event = $this->recordRevocation($patient, $clinic, $current, $user, 'detached');
            $now = now();
            $updated = DB::table('patient_clinics')->where('id', $current->id)->where('is_active', true)
                ->update(['is_active' => false, 'is_primary' => false,
                    'detached_at' => $now, 'updated_at' => $now]);
            abort_unless($updated === 1, 409);
            return $event;
        }, 3);
    }

    /** Must be called within the transaction; identical order for preview and mutation. */
    private function detachmentContext(User $actor, int $clinicId): array
    {
        $user = $this->account($actor, 'patients', 'patient');
        abort_unless($clinicId > 0, 404);
        $clinic = Clinic::query()->withoutGlobalScopes()->whereKey($clinicId)
            ->where('clinic_type', Clinic::TYPE_OUTPATIENT)->lockForUpdate()->first();
        abort_unless($clinic, 404);
        $patient = $this->ownedPatient($user);
        $current = $this->membership((int) $patient->id, $clinicId);
        abort_unless($current, 404);
        abort_unless($current->is_active, 409, 'Прикрепление уже прекращено.');
        return [$user, $clinic, $patient, $current];
    }

    /** Keep the first revocation of every old visit, including soft-deleted visits. */
    private function recordRevocation(Patient $patient, Clinic $clinic, object $membership, User $actor, string $action): int
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $event = (int) DB::table(PatientClinicRevocation::EVENTS)->insertGetId([
            'patient_id' => $patient->id, 'clinic_id' => $clinic->id,
            'patient_clinic_id' => $membership->id, 'actor_user_id' => $actor->id,
            'action' => $action, 'previous_membership' => json_encode($this->snapshot($membership), JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
        // All formats are included, because an old in-person visit could later
        // be converted to telemedicine. This audit never edits appointment or session rows.
        $visits = DB::table('registry_records as rr')->where('rr.patient_id', $patient->id)
            ->where('rr.clinic_id', $clinic->id)->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from(PatientClinicRevocation::VISITS.' as revoked')
                    ->whereColumn('revoked.registry_record_id', 'rr.id');
            })->select('rr.id')->selectRaw('CAST(? AS BIGINT) as revocation_id', [$event]);
        DB::table(PatientClinicRevocation::VISITS)->insertUsing(['registry_record_id', 'revocation_id'], $visits);
        return $event;
    }

    private function account(User $actor, string $role, string $registrationType): User
    {
        $user = User::query()->whereKey($actor->getKey())->first();
        abort_unless($user && $user->hasVerifiedEmail() && $user->hasRole($role)
            && !$user->hasRole('admins') && DevelopmentAuthAccess::allowsAccount($user->email), 403);
        abort_if(Banned::isActiveFor($user->id), 403);
        $application = RegistrationRequest::query()->where('user_id', $user->id)->oldest('id')->first();
        abort_unless(!$application || ($application->request_type === $registrationType
            && $application->status === 'approved'), 403);
        return $user;
    }

    private function ownedPatient(User $user): Patient
    {
        $rows = Patient::query()->without('doctor')->where('user_id', $user->id)
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        abort_unless($rows->count() === 1, 409, 'Необходимо подтвердить единственную медицинскую карту.');
        return $rows->first();
    }

    private function clinic(int $clinicId, bool $lock = true): Clinic
    {
        abort_unless($clinicId > 0, 404);
        $clinic = Clinic::query()->whereKey($clinicId)->whereNull('deleted_at')
            ->where('registration_status', 'active')->where('clinic_type', Clinic::TYPE_OUTPATIENT)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($clinic, 404);
        return $clinic;
    }

    private function doctor(Clinic $clinic, int $doctorId, bool $lock = true): Doctor
    {
        abort_unless($doctorId > 0, 404);
        $doctor = Doctor::query()->whereKey($doctorId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($doctor && $doctor->user_id, 404);
        $owner = User::query()->find($doctor->user_id);
        abort_unless($owner, 403);
        $owner = $this->account($owner, 'doctors', 'doctor');
        $date = now(ClinicAppointmentTime::timezone($clinic))->toDateString();
        $link = DB::table('clinic_doctors')->where('clinic_id', $clinic->id)->where('doctor_id', $doctorId)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('started_at')->orWhereDate('started_at', '<=', $date))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhereDate('ended_at', '>=', $date))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($link, 404);
        $application = RegistrationRequest::query()->where('user_id', $owner->id)->oldest('id')->first();
        if ($doctor->registration_status !== null || $application) {
            // The registered clinical context already checks approval, accreditation,
            // the active workplace and the exact licensed site, independently of Gate.
            $context = app(RegisteredClinicalAccess::class)->context($owner, (int) $clinic->id, $lock);
            abort_unless((int) $context['doctor']->id === $doctorId, 403);
            abort_unless(!$doctor->accreditation_valid_from
                || $doctor->getRawOriginal('accreditation_valid_from') <= $date, 403);
        }
        return $doctor;
    }

    private function membership(int $patientId, int $clinicId): ?object
    {
        return DB::table('patient_clinics')->where('patient_id', $patientId)
            ->where('clinic_id', $clinicId)->lockForUpdate()->first();
    }

    private function snapshot(?object $row): ?array
    {
        if (!$row) return null;
        return [
            'id' => (int) $row->id,
            'doctor_id' => $row->doctor_id === null ? null : (int) $row->doctor_id,
            'is_active' => (bool) $row->is_active,
            'is_primary' => (bool) $row->is_primary,
            'attached_at' => $row->attached_at,
            'detached_at' => $row->detached_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function assertPending(object $request): void
    {
        abort_unless($request->status === 'pending', 409, 'Решение по заявке уже принято.');
    }

    private function finish(int $requestId, User $actor, string $status): void
    {
        $updated = DB::table(self::TABLE)->where('id', $requestId)->where('status', 'pending')
            ->update(['status' => $status, 'decided_by_user_id' => $actor->id,
                'decided_at' => now(), 'updated_at' => now()]);
        abort_unless($updated === 1, 409);
    }
}
