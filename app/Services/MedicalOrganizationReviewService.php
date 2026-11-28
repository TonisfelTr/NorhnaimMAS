<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\RegistrationRequest;
use App\Models\ClinicUserMembership;
use App\Models\MedicalOrganizationLicenseClinic;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class MedicalOrganizationReviewService
{
    public function approve(MedicalOrganization $organization, User $reviewer): MedicalOrganization
    {
        $this->authorizeReviewer($reviewer);
        return DB::transaction(function () use ($organization, $reviewer): MedicalOrganization {
            $reviewer = User::query()->lockForUpdate()->findOrFail($reviewer->id);
            $this->authorizeReviewer($reviewer);
            $locked = MedicalOrganization::query()
                ->whereKey($organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== MedicalOrganization::STATUS_PENDING_REVIEW) {
                throw new DomainException('Рассматривать можно только заявку со статусом «На проверке».');
            }

            if ((int)$locked->created_by_user_id === (int)$reviewer->id) {
                throw new DomainException('Нельзя одобрить собственную заявку.');
            }
            $registryEvidence = [];
            if (config('registration_registry.approval_required')) {
                if (!RegistrationRegistryReview::canAdmin($reviewer)) {
                    throw new DomainException('Требуются действующие полномочия администратора платформы.');
                }
                $registryEvidence = app(RegistrationRegistryReview::class)->evidenceForApproval('organization',(int)$locked->id);
            }

            $licenses = $locked->licenses()->lockForUpdate()->get();

            if ($licenses->isEmpty()) {
                throw new DomainException('Нельзя одобрить организацию без медицинской лицензии.');
            }

            $numbers = [];
            foreach ($licenses as $license) {
                if ($license->status !== MedicalOrganizationLicense::STATUS_PENDING_REVIEW
                    || trim((string)$license->license_number) === ''
                    || ($license->issued_at && $license->issued_at->gt(today()))) {
                    throw new DomainException('Лицензия не готова к одобрению. Проверьте её статус, номер и дату выдачи.');
                }
                $numbers[] = $license->license_number;
                $numbers[] = $license->registry_number;
                $document = $license->licenseDocument();

                if (!$document || !is_file($document->getPath())) {
                    throw new DomainException(
                        "Не найден файл лицензии «{$license->license_number}». Загрузите документ повторно."
                    );
                }

                if ($license->valid_until && $license->valid_until->lt(today())) {
                    throw new DomainException(
                        "Срок действия лицензии «{$license->license_number}» истёк."
                    );
                }
            }

            try {
                app(RegistrationIdentityReservation::class)->assertAvailable(
                    (string)$locked->inn, (string)$locked->ogrn, $numbers, (int)$locked->id
                );
            } catch (ValidationException $e) {
                throw new DomainException('Регистрационные реквизиты или лицензия уже используются другой организацией.');
            }

            $clinics = $locked->clinics()->lockForUpdate()->get();

            if ($clinics->isEmpty()) {
                throw new DomainException('Нельзя одобрить организацию без зарегистрированной клиники.');
            }

            foreach ($clinics as $clinic) {
                if ((int)$clinic->id <= 0 || $clinic->deleted_at !== null || $clinic->registration_status !== 'pending_review') {
                    throw new DomainException('Состояние одной из площадок не позволяет одобрить заявку.');
                }
                $assignments = MedicalOrganizationLicenseClinic::query()
                    ->where('medical_organization_id', $locked->id)
                    ->where('clinic_id', $clinic->id)
                    ->whereIn('medical_organization_license_id', $licenses->pluck('id'))
                    ->lockForUpdate()->get();
                $covered = $assignments->contains(static function ($assignment): bool {
                    return trim((string)$assignment->activity_address) !== ''
                        && is_array($assignment->activity_types)
                        && count(array_filter($assignment->activity_types, static fn ($value)=>is_string($value) && trim($value)!=='')) > 0;
                });
                if (!$covered) {
                    throw new DomainException('Для каждой клиники укажите адрес и виды деятельности в действующей заявке на лицензию.');
                }
            }

            $owner = User::query()->lockForUpdate()->find($locked->created_by_user_id);
            if (!$owner || !$owner->hasVerifiedEmail() || \App\Models\Banned::isActiveFor($owner->id)) {
                throw new DomainException('Учётная запись заявителя отсутствует или email не подтверждён.');
            }
            $ownerMembership = $locked->memberships()->where('user_id',$owner->id)
                ->whereIn('role',['owner','admin','manager'])->where('status','active')->lockForUpdate()->first();
            if (!$ownerMembership) throw new DomainException('Полномочия заявителя в организации недействительны.');
            foreach ($clinics as $clinic) {
                $membership = ClinicUserMembership::query()->where('clinic_id',$clinic->id)
                    ->where('user_id',$owner->id)->where('role','clinic_admin')->where('status','suspended')->lockForUpdate()->first();
                if (!$membership) throw new DomainException('Не найдено ожидающее подтверждения членство заявителя в клинике.');
            }
            $now = now();

            $locked->forceFill([
                'status' => MedicalOrganization::STATUS_ACTIVE,
                'rejection_reason' => null,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => $now,
            ])->save();

            foreach ($licenses as $license) {
                if ($registryEvidence !== []) {
                    $license->verification_payload = array_merge($license->verification_payload ?? [],[
                        'registration_registry_check_ids'=>$registryEvidence['check_ids'],
                        'registration_registry_subject_fingerprint'=>$registryEvidence['fingerprint'],
                    ]);
                }
                $license->forceFill([
                    'status' => MedicalOrganizationLicense::STATUS_ACTIVE,
                    'verification_source' => 'manual_review',
                    'verified_by_user_id' => $reviewer->id,
                    'verified_at' => $now,
                ])->save();
            }

            foreach ($clinics as $clinic) {
                $clinic->forceFill([
                    'registration_status' => 'active',
                    'registration_reviewed_by_user_id' => $reviewer->id,
                    'registration_reviewed_at' => $now,
                    'registration_rejection_reason' => null,
                ])->save();
            }

            foreach ($clinics as $clinic) {
                // Only the membership originally created for this registration is activated.
                ClinicUserMembership::query()->where('clinic_id', $clinic->id)
                    ->where('user_id', $owner->id)->where('role', 'clinic_admin')
                    ->where('status', 'suspended')->update([
                        'status'=>'active','granted_by_user_id'=>$reviewer->id,'accepted_at'=>$now,
                        'updated_at'=>$now,
                    ]);
                RegistrationRequest::query()->where('clinic_id',$clinic->id)
                    ->where('user_id',$owner->id)->where('request_type','clinic')
                    ->where('status','manual_review')->update([
                        'status'=>'approved','reviewed_by'=>$reviewer->id,'reviewed_at'=>$now,'updated_at'=>$now,
                    ]);
            }
            if (ClinicUserMembership::query()->whereIn('clinic_id',$clinics->pluck('id'))
                ->where('user_id',$owner->id)->where('role','clinic_admin')->where('status','active')->exists()) {
                $owner->assignRole(Role::findOrCreate('clinic_admin','web'));
            }
            return $locked->fresh(['clinics', 'licenses', 'memberships']);
        }, 3);
    }

    public function reject(
        MedicalOrganization $organization,
        User $reviewer,
        string $reason
    ): MedicalOrganization {
        $this->authorizeReviewer($reviewer);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('Укажите причину отклонения заявки.');
        }

        return DB::transaction(function () use ($organization, $reviewer, $reason): MedicalOrganization {
            $reviewer = User::query()->lockForUpdate()->findOrFail($reviewer->id);
            $this->authorizeReviewer($reviewer);
            $locked = MedicalOrganization::query()
                ->whereKey($organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== MedicalOrganization::STATUS_PENDING_REVIEW) {
                throw new DomainException('Отклонять можно только заявку со статусом «На проверке».');
            }

            if ((int)$locked->created_by_user_id === (int)$reviewer->id) {
                throw new DomainException('Нельзя рассматривать собственную заявку.');
            }
            $now = now();

            $locked->forceFill([
                'status' => MedicalOrganization::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => $now,
            ])->save();

            $locked->licenses()->update([
                'status' => MedicalOrganizationLicense::STATUS_REJECTED,
            ]);

            $locked->clinics()->where('registration_status', 'pending_review')->update([
                'registration_status' => 'rejected',
                'registration_reviewed_by_user_id' => $reviewer->id,
                'registration_reviewed_at' => $now,
                'registration_rejection_reason' => $reason,
            ]);

            $clinicIds = $locked->clinics()->pluck('id');
            ClinicUserMembership::query()->whereIn('clinic_id',$clinicIds)
                ->where('user_id',$locked->created_by_user_id)->where('role','clinic_admin')
                ->whereIn('status',['suspended','active'])->update(['status'=>'ended','updated_at'=>$now]);
            RegistrationRequest::query()->whereIn('clinic_id',$clinicIds)
                ->where('user_id',$locked->created_by_user_id)->where('request_type','clinic')
                ->where('status','manual_review')->update([
                    'status'=>'rejected','reviewed_by'=>$reviewer->id,'reviewed_at'=>$now,
                    'review_comment'=>$reason,'updated_at'=>$now,
                ]);
            return $locked->fresh(['clinics', 'licenses', 'memberships']);
        }, 3);
    }
    private function authorizeReviewer(User $reviewer): void
    {
        if (!$reviewer->hasRole('admins') || !$reviewer->hasVerifiedEmail() || \App\Models\Banned::isActiveFor($reviewer->id)) {
            throw new DomainException('Требуются полномочия администратора платформы.');
        }
    }
}
