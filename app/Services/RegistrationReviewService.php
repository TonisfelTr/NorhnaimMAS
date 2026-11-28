<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationRequest;
use App\Models\User;
use App\Notifications\StaffRegistrationSubmitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RegistrationReviewService
{
    public function notifyClinic(RegistrationRequest $application): void
    {
        if ($application->status !== 'awaiting_clinic' || (int)$application->clinic_id <= 0) return;
        // Exact clinic membership required; unrelated clinic_admin accounts receive nothing.
        $ids = DB::table('clinic_user_memberships')->where('clinic_id',$application->clinic_id)
            ->where('role','clinic_admin')->where('status','active')->pluck('user_id');
        $recipients = User::query()->whereIn('id',$ids)->get()->filter(
            fn(User $user) => $user->hasRole('clinic_admin') && $user->hasVerifiedEmail() && !\App\Models\Banned::isActiveFor($user->id)
        );
        if ($recipients->isEmpty()) {
            Log::warning('Заявка сотрудника без активного администратора клиники', ['application_id'=>$application->id,'clinic_id'=>$application->clinic_id]);
        }
        foreach ($recipients as $recipient) {
            foreach (['database','mail'] as $channel) {
                try { $recipient->notifyNow(new StaffRegistrationSubmitted((int)$application->id), [$channel]); }
                catch (Throwable $e) { report($e); }
            }
        }
    }

    public function clinicIds(User $user): array
    {
        if (!$user->hasRole('clinic_admin') || !$user->hasVerifiedEmail() || \App\Models\Banned::isActiveFor($user->id)) return [];
        return DB::table('clinic_user_memberships as m')->join('clinics as c','c.id','=','m.clinic_id')
            ->where('m.user_id',$user->id)->where('m.role','clinic_admin')->where('m.status','active')
            ->where('c.id','>',0)->where('c.registration_status','active')->whereNull('c.deleted_at')
            ->pluck('c.id')->map(fn($id)=>(int)$id)->all();
    }

    public static function professionalFingerprint(RegistrationRequest $application, User $applicant): string
    {
        return hash_hmac('sha256',json_encode([
            (int)$application->id,(int)$application->user_id,$application->clinic_id,$application->request_type,
            $application->payload['private'] ?? null,$applicant->email,$applicant->getRawOriginal('email_verified_at'),
        ],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public static function assertProfessionalApproval(RegistrationRequest $application, User $applicant): void
    {
        $review = $application->payload['platform_review'] ?? [];
        if (($review['decision'] ?? null) !== 'confirm' || !hash_equals(
            (string)($review['professional_fingerprint'] ?? ''), self::professionalFingerprint($application,$applicant)
        )) {
            throw ValidationException::withMessages(['checked'=>'Анкета или учётная запись изменились. Требуется повторное подтверждение квалификации администратором платформы.']);
        }
    }

    public static function registryDecisionVersion(RegistrationRequest $application): string
    {
        return hash_hmac('sha256',json_encode([
            $application->id,$application->user_id,$application->clinic_id,$application->status,
            $application->payload['private'] ?? null,$application->payload['platform_review'] ?? null,
            $application->payload['clinic_review'] ?? null,
        ],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public function decide(User $actor, int $id, string $decision, ?string $comment, bool $checked, ?int $laboratoryId = null, ?string $reviewVersion = null, ?string $registryDecisionVersion = null): RegistrationRequest
    {
        return DB::transaction(function () use ($actor,$id,$decision,$comment,$checked,$laboratoryId,$reviewVersion,$registryDecisionVersion) {
            $application = RegistrationRequest::query()->lockForUpdate()->findOrFail($id);
            abort_if((int)$application->user_id === (int)$actor->id,403);
            $users = User::query()->whereIn('id',[$actor->id,$application->user_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actor->id);
            $applicant = $users->get($application->user_id);
            abort_unless($actor && $actor->hasVerifiedEmail() && !\App\Models\Banned::isActiveFor($actor->id),403);
            abort_unless($applicant && $applicant->hasVerifiedEmail(),409);
            abort_if(!in_array($decision,['confirm','reject','reconfirm_platform'],true),422);
            $platform = $actor->hasRole('admins') && $actor->hasVerifiedEmail();
            $clinical = in_array((int)$application->clinic_id,$this->clinicIds($actor),true);
            $reconfirm = $decision === 'reconfirm_platform';
            if ($reconfirm) {
                abort_unless($platform,403);
                abort_unless($application->request_type === 'doctor'
                    && in_array($application->status,['awaiting_clinic','clinic_confirmed'],true),409);
                $stage = 'platform_review'; $next = 'awaiting_clinic'; $decision = 'confirm';
            } elseif (($application->status === 'manual_review' && in_array($application->request_type,['doctor','private_doctor'],true))
                || ($application->status === 'professional_confirmed' && $application->request_type === 'private_doctor')) {
                abort_unless($platform,403);
                $stage = 'platform_review';
                $next = $application->request_type === 'doctor' ? 'awaiting_clinic' : 'professional_confirmed';
            } elseif ($application->status === 'awaiting_clinic' && in_array($application->request_type,PublicRegistrationService::CLINIC_TYPES,true)) {
                abort_unless($clinical,403);
                $stage = 'clinic_review'; $next = 'clinic_confirmed';
            } elseif ($application->status === 'clinic_confirmed' && in_array($application->request_type, ['laborant','doctor','registrar'], true)) {
                abort_unless($clinical && $decision === 'confirm',403);
                $stage = 'clinic_activation'; $next = 'clinic_confirmed';
            } else { abort(409,'Заявка уже рассмотрена или не готова к рассмотрению.'); }
            if (in_array($stage,['clinic_review','clinic_activation'],true)) {
                $membership = DB::table('clinic_user_memberships')->where('clinic_id',$application->clinic_id)
                    ->where('user_id',$actor->id)->where('role','clinic_admin')->where('status','active')->lockForUpdate()->first();
                abort_unless($membership,403);
                abort_unless(DB::table('clinics')->where('id',$application->clinic_id)->where('registration_status','active')
                    ->whereNull('deleted_at')->lockForUpdate()->first(),409);
            }
            if ($decision === 'confirm') {
                abort_if(\App\Models\Banned::isActiveFor($applicant->id),403);
                if ($application->request_type === 'doctor' && $stage !== 'platform_review') {
                    self::assertProfessionalApproval($application,$applicant);
                    abort_if((int)($application->payload['platform_review']['reviewer_id'] ?? 0) === (int)$actor->id,403);
                }
            }
            if ($application->request_type === 'private_doctor'
                && !hash_equals(PrivatePracticeRegistration::reviewVersion($application), (string)$reviewVersion)) {
                throw ValidationException::withMessages(['checked'=>'Анкета изменилась или страница устарела. Откройте заявку заново и проверьте сведения.']);
            }
            $registryEvidence = [];
            if ($decision === 'confirm') {
                if (!$checked) throw ValidationException::withMessages(['checked'=>'Подтвердите, что необходимые сведения и документы проверены.']);
                if (config('registration_registry.approval_required')
                    && in_array($application->request_type,['doctor','private_doctor'],true)) {
                    abort_if(\App\Models\Banned::query()->active()->where('user_id',$actor->id)->exists(),403);
                    if (!hash_equals(self::registryDecisionVersion($application),(string)$registryDecisionVersion)) {
                        throw ValidationException::withMessages(['checked'=>'Страница заявки устарела. Обновите её перед подтверждением.']);
                    }
                    try {
                        $registryEvidence = app(RegistrationRegistryReview::class)->evidenceForApproval('application',(int)$application->id);
                    } catch (\DomainException $e) {
                        throw ValidationException::withMessages(['checked'=>$e->getMessage()]);
                    }
                    if ($stage !== 'platform_review' && !hash_equals(
                        (string)($application->payload['platform_review']['registry_subject_fingerprint'] ?? ''),
                        $registryEvidence['fingerprint']
                    )) {
                        throw ValidationException::withMessages(['checked'=>'Реквизиты изменились или предыдущее решение не связано с проверкой реестров. Необходимо повторное одобрение администрацией платформы.']);
                    }
                }
                app(PublicRegistrationService::class)->checkTarget([
                    'request_type'=>$application->request_type,'clinic_id'=>$application->clinic_id,
                    'laboratory_id'=>$application->request_type === 'laborant' ? ($laboratoryId ?? $application->payload['laboratory_id'] ?? null) : null,
                ]);
            } elseif (trim((string)$comment) === '') {
                throw ValidationException::withMessages(['comment'=>'Укажите причину отклонения.']);
            }
            $payload = $application->payload;
            if ($reconfirm) {
                // Preserve previous decisions while restarting the clinic confirmation stage.
                foreach (['platform_review','clinic_review','clinic_activation'] as $previousStage) {
                    if (isset($payload[$previousStage])) {
                        $payload['review_history'][] = ['stage'=>$previousStage,'review'=>$payload[$previousStage]];
                        unset($payload[$previousStage]);
                    }
                }
            }
            $payload[$stage] = ['decision'=>$decision,'reviewer_id'=>$actor->id,'reviewed_at'=>now()->toIso8601String(),'comment'=>$comment];
            if ($stage === 'platform_review' && $decision === 'confirm') {
                $payload[$stage]['professional_fingerprint'] = self::professionalFingerprint($application,$applicant);
            }
            if ($registryEvidence !== []) {
                $payload[$stage]['registry_check_ids'] = $registryEvidence['check_ids'];
                $payload[$stage]['registry_subject_fingerprint'] = $registryEvidence['fingerprint'];
            }
            $application->forceFill([
                'status'=>$decision === 'confirm' ? $next : 'rejected', 'payload'=>$payload,
                'reviewed_by'=>$actor->id,'reviewed_at'=>now(),'review_comment'=>$comment,
            ])->save();
            // Only the new, laboratory-scoped workspace is enabled in Phase 2A.
            if ($decision === 'confirm' && $application->request_type === 'laborant') {
                $target = $laboratoryId ?? $application->payload['laboratory_id'] ?? null;
                if ($target) app(LaboratoryRegistrationActivation::class)->activate($application, $actor, (int)$target);
            }
            if ($decision === 'confirm' && $application->request_type === 'doctor' && $application->status === 'clinic_confirmed') {
                app(DoctorRegistrationActivation::class)->activate($application, $actor);
            }
            if ($decision === 'confirm' && $application->request_type === 'private_doctor' && $application->status === 'professional_confirmed') {
                app(DoctorRegistrationActivation::class)->activate($application, $actor);
            }
            if ($decision === 'confirm' && $application->request_type === 'registrar' && $application->status === 'clinic_confirmed') {
                app(RegistrarRegistrationActivation::class)->activate($application, $actor);
            }
            return $application;
        });
    }
}
