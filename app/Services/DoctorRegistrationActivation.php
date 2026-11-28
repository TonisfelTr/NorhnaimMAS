<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use App\Models\DoctorCredential;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class DoctorRegistrationActivation
{
    /** The caller holds the registration row lock; all writes commit or roll back together. */
    public function activate(RegistrationRequest $application, User $actor): void
    {
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if(\App\Models\Banned::isActiveFor($actor->id),403);
        $private = $application->request_type === 'private_doctor';
        abort_unless(DB::transactionLevel() > 0 && (
            ($private && $application->status === 'professional_confirmed' && $application->clinic_id === null)
            || ($application->request_type === 'doctor' && $application->status === 'clinic_confirmed')
        ), 409);
        $clinicId = $private ? 0 : (int) $application->clinic_id;
        if ($private) {
            abort_unless($actor->hasRole('admins') && $actor->hasVerifiedEmail(), 403);
            abort_if(\App\Models\Banned::query()->active()->where('user_id',$actor->id)->exists(),403);
            $clinic = DB::table('clinics')->where('id',0)->where('system_code','private_practice')
                ->whereNull('medical_organization_id')->whereNull('deleted_at')->where('registration_status','active')->lockForUpdate()->first();
            if (!$clinic) throw ValidationException::withMessages(['checked'=>'Системный контекст частной практики не настроен.']);
        } else {
            abort_unless($clinicId > 0 && in_array($clinicId, app(RegistrationReviewService::class)->clinicIds($actor), true), 403);
            $membership = DB::table('clinic_user_memberships')->where('clinic_id', $clinicId)
                ->where('user_id', $actor->id)->where('role', 'clinic_admin')->where('status', 'active')
                ->lockForUpdate()->first();
            abort_unless($membership, 403);
            $clinic = DB::table('clinics')->where('id', $clinicId)->whereNull('deleted_at')
                ->where('registration_status', 'active')->lockForUpdate()->first();
            abort_unless($clinic, 409);
            if (!app(ClinicRegistrationEligibility::class)->allows($clinicId,true)) {
                throw ValidationException::withMessages(['clinic_id'=>'У клиники нет действующей лицензии на эту площадку.']);
            }
        }

        if (config('registration_registry.approval_required')) {
            abort_if(\App\Models\Banned::query()->active()->where('user_id',$actor->id)->exists(),403);
            try {
                $registry = app(RegistrationRegistryReview::class)->evidenceForApproval('application',(int)$application->id);
                if (!hash_equals((string)($application->payload['platform_review']['registry_subject_fingerprint'] ?? ''),$registry['fingerprint'])) {
                    throw new \DomainException('Необходимо повторное одобрение администрацией платформы.');
                }
            } catch (\DomainException $e) {
                throw ValidationException::withMessages(['checked'=>$e->getMessage()]);
            }
        }
        $payload = $application->payload;
        $professional = $payload['platform_review'] ?? [];
        $clinical = $payload['clinic_review'] ?? [];
        abort_unless(($professional['decision'] ?? null) === 'confirm'
            && ($private || ($clinical['decision'] ?? null) === 'confirm')
            && !empty($professional['reviewer_id']) && !empty($professional['reviewed_at']), 409);
        $reviewerId = (int) $professional['reviewer_id'];
        abort_unless($reviewerId !== (int) $application->user_id && User::query()->whereKey($reviewerId)->exists(), 409);
        abort_unless(!$private || $reviewerId === (int) $actor->id, 403);
        $fields = PublicRegistrationService::privateFields($application);
        $data = Validator::make($fields, [
            'surname'=>'required|string|max:100', 'name'=>'required|string|max:100',
            'patronym'=>'nullable|string|max:100', 'phone'=>'required|string|max:50',
            'profession'=>'required|string|max:255', 'birth_at'=>'required|date_format:Y-m-d|before_or_equal:today',
            'snils'=>'required|digits:11', 'accreditation_number'=>'required|string|max:255',
            'accreditation_valid_until'=>'required|date_format:Y-m-d|after_or_equal:today',
        ])->validate();
        $snils = (string) $data['snils'];
        if (!PublicRegistrationService::validSnils($snils)) {
            throw ValidationException::withMessages(['checked'=>'Некорректный СНИЛС. Проверьте анкету врача.']);
        }
        $user = User::query()->lockForUpdate()->findOrFail($application->user_id);
        abort_unless($user->hasVerifiedEmail(), 409);
        abort_if(\App\Models\Banned::isActiveFor($user->id),403);
        RegistrationReviewService::assertProfessionalApproval($application,$user);
        abort_if(!$private && $reviewerId === (int)$actor->id,403);
        StaffRegistrationEligibility::assertCleanApplicant($user);
        // Serialize new public activations for the same identity. Do not merge legacy profiles automatically.
        $duplicate = Doctor::query();
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['norhnaim-doctor-snils:'.$snils]);
            $duplicate->whereRaw("regexp_replace(COALESCE(snils, ''), '[^0-9]', '', 'g') = ?", [$snils]);
        } else {
            $duplicate->whereRaw("REPLACE(REPLACE(snils, '-', ''), ' ', '') = ?", [$snils]);
        }
        if ($duplicate->exists()) {
            throw ValidationException::withMessages(['checked'=>'Профиль с таким СНИЛС уже существует. Не создавайте дубль; нужна проверка существующей записи.']);
        }

        $now = now();
        $practice = $private ? app(PrivatePracticeRegistration::class)->activate($application, $user, $actor, $fields) : null;
        $doctor = Doctor::query()->create([
            'user_id'=>$user->id, 'clinic_id'=>null, // deliberately not a legacy single-clinic account
            'surname'=>$data['surname'], 'name'=>$data['name'], 'patronym'=>$data['patronym'] ?? null,
            'phone'=>$data['phone'], 'email'=>$user->email, 'birth_at'=>$data['birth_at'],
            'address_job'=>$private ? $practice['address'] : (string) $clinic->address, 'city'=>$private ? null : $clinic->city,
            'appointment_timezone'=>$private ? $practice['timezone'] : null,
            'profession'=>$data['profession'], 'status'=>$data['profession'],
            'snils'=>$snils, 'accreditation_status'=>DoctorCredential::STATUS_VERIFIED,
            'accreditation_number'=>$data['accreditation_number'], 'accreditation_speciality'=>$data['profession'],
            'accreditation_valid_until'=>$data['accreditation_valid_until'],
            'professional_verification_source'=>'manual', 'professional_verified_at'=>$professional['reviewed_at'],
            'registration_status'=>'approved', 'registration_submitted_at'=>$application->submitted_at,
            'registration_reviewed_by_user_id'=>$reviewerId, 'registration_reviewed_at'=>$professional['reviewed_at'],
            'ready_for_telemedicine'=>false,
        ]);
        $doctor->credentials()->create([
            'kind'=>DoctorCredential::KIND_ACCREDITATION, 'title'=>'Аккредитация специалиста',
            'registry_number'=>$data['accreditation_number'], 'speciality'=>$data['profession'],
            'valid_until'=>$data['accreditation_valid_until'], 'verification_status'=>DoctorCredential::STATUS_VERIFIED,
            'verification_source'=>'manual', 'verification_message'=>'Подтверждено администратором платформы при регистрации.',
            'verified_at'=>$professional['reviewed_at'],
        ]);
        DB::table('clinic_doctors')->insert([
            'clinic_id'=>$clinicId, 'doctor_id'=>$doctor->id, 'status'=>'active', 'is_primary'=>true,
            'position_title'=>$data['profession'], 'ready_for_telemedicine'=>false,
            'started_at'=>today()->toDateString(), 'created_by_user_id'=>$actor->id, 'accepted_at'=>$now,
            'source'=>'self_request', 'created_at'=>$now, 'updated_at'=>$now,
        ]);
        app(DoctorProfileAuditService::class)->record($doctor, 'registration_activated',
            $private ? 'Активирован профиль частного врача' : 'Активирован профиль врача клиники', null, ['registration_request_id'=>$application->id, 'clinic_id'=>$clinicId, 'platform_reviewer_id'=>$reviewerId]);
        $user->assignRole(Role::findOrCreate('doctors', 'web'));
        $payload['activation'] = ['doctor_id'=>$doctor->id, 'reviewer_id'=>$actor->id, 'activated_at'=>$now->toIso8601String()];
        if ($practice) {
            $payload['activation']['medical_organization_id'] = $practice['medical_organization_id'];
            $payload['activation']['license_id'] = $practice['license_id'];
        }
        $application->forceFill(['payload'=>$payload, 'status'=>'approved'])->save();
    }
}
