<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\ClinicUserMembership;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\MedicalOrganizationLicenseClinic;
use App\Models\OrganizationMembership;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class MedicalOrganizationRegistrationService
{
    public function register(
        User $registrant,
        array $data,
        UploadedFile $licenseDocument
    ): MedicalOrganization {
        $createdMediaDirectory = null;

        try {
            return DB::transaction(function () use (
                $registrant,
                $data,
                $licenseDocument,
                &$createdMediaDirectory
            ): MedicalOrganization {
                $registrant = User::query()->lockForUpdate()->findOrFail($registrant->id);
                if (!$registrant->hasVerifiedEmail() || \App\Models\Banned::isActiveFor($registrant->id)) {
                    throw new RuntimeException('Подтвердите электронную почту и проверьте доступность аккаунта.');
                }
                $application = RegistrationRequest::query()
                    ->where('user_id', $registrant->id)->where('request_type', 'clinic')
                    ->oldest('id')->lockForUpdate()->first();
                if ($application && $application->status !== 'draft') {
                    throw new RuntimeException('Заявка уже отправлена или не готова к отправке.');
                }
                app(RegistrationIdentityReservation::class)->assertAvailable(
                    (string)$data['inn'], (string)$data['ogrn'],
                    [$data['license_number'], $data['license_registry_number'] ?? null]
                );
                $now = now();

                $organization = MedicalOrganization::query()->create([
                    'organization_type' => $data['organization_type'],
                    'name' => trim($data['name']),
                    'short_name' => $this->nullableString($data['short_name'] ?? null),
                    'inn' => $data['inn'],
                    'ogrn' => $data['ogrn'],
                    'kpp' => $this->nullableString($data['kpp'] ?? null),
                    'legal_address' => trim($data['legal_address']),
                    'contact_phone' => $this->nullableString($data['contact_phone'] ?? null),
                    'contact_email' => $this->nullableString($data['contact_email'] ?? null),
                    'status' => MedicalOrganization::STATUS_PENDING_REVIEW,
                    'created_by_user_id' => $registrant->id,
                    'submitted_at' => $now,
                ]);

                // This role belongs only to the organization_memberships record.
                // It is not a Spatie role and does not grant access to every branch.
                OrganizationMembership::query()->create([
                    'medical_organization_id' => $organization->id,
                    'user_id' => $registrant->id,
                    'role' => OrganizationMembership::ROLE_MANAGER,
                    'status' => OrganizationMembership::STATUS_ACTIVE,
                    'invited_by_user_id' => null,
                    'accepted_at' => $now,
                ]);

                $clinic = Clinic::query()->create([
                    'medical_organization_id' => $organization->id,
                    'name' => trim($data['clinic_name']),
                    'clinic_type' => Clinic::TYPE_OUTPATIENT,
                    'parent_clinic_id' => null,
                    'city' => $this->nullableString($data['clinic_city'] ?? null),
                    'address' => trim($data['clinic_address']),
                    'description' => $this->nullableString($data['clinic_description'] ?? null),
                    'phones' => $this->clinicPhones($data['clinic_phone'] ?? null),
                    'services' => ['in_person'],
                    'registration_status' => 'pending_review',
                    'registered_by_user_id' => $registrant->id,
                    'registration_submitted_at' => $now,
                ]);

                ClinicUserMembership::query()->create([
                    'clinic_id' => $clinic->id,
                    'user_id' => $registrant->id,
                    'role' => ClinicUserMembership::ROLE_CLINIC_ADMIN,
                    'status' => ClinicUserMembership::STATUS_SUSPENDED,
                    'granted_by_user_id' => null,
                    'accepted_at' => null,
                ]);

                // No clinical/admin privileges are granted until platform review.
                // Existing unrelated Spatie roles are preserved.

                $license = MedicalOrganizationLicense::query()->create([
                    'medical_organization_id' => $organization->id,
                    'license_number' => trim($data['license_number']),
                    'registry_number' => $this->nullableString($data['license_registry_number'] ?? null),
                    'issuer' => trim($data['license_issuer']),
                    'issued_at' => $data['license_issued_at'],
                    'valid_until' => $this->nullableString($data['license_valid_until'] ?? null),
                    'status' => MedicalOrganizationLicense::STATUS_PENDING_REVIEW,
                    'verification_source' => null,
                    'verification_payload' => null,
                ]);

                $originalName = $this->safeOriginalName(
                    $licenseDocument->getClientOriginalName()
                );
                $extension = $this->extensionForMime($licenseDocument->getMimeType());

                $media = $license->addMedia($licenseDocument)
                    ->usingName(pathinfo($originalName, PATHINFO_FILENAME) ?: 'medical-license')
                    ->usingFileName(Str::uuid() . '.' . $extension)
                    ->withCustomProperties([
                        'original_name' => $originalName,
                        'uploaded_by_user_id' => (int) $registrant->id,
                    ])
                    ->toMediaCollection(
                        MedicalOrganizationLicense::MEDIA_COLLECTION_LICENSE_DOCUMENT
                    );

                $createdMediaDirectory = dirname($media->getPath());

                MedicalOrganizationLicenseClinic::query()->create([
                    'medical_organization_id' => $organization->id,
                    'medical_organization_license_id' => $license->id,
                    'clinic_id' => $clinic->id,
                    'activity_address' => $this->nullableString(
                        $data['activity_address'] ?? null
                    ) ?: trim($data['clinic_address']),
                    'activity_types' => $this->parseActivityTypes($data['activity_types']),
                ]);

                if ($application && $application->status === 'draft') {
                    $application->forceFill([
                        'clinic_id' => $clinic->id,
                        'status' => 'manual_review',
                    ])->save();
                }

                return $organization->load([
                    'clinics',
                    'licenses.media',
                    'memberships',
                ]);
            }, 1);
        } catch (Throwable $exception) {
            if ($createdMediaDirectory && is_dir($createdMediaDirectory)) {
                File::deleteDirectory($createdMediaDirectory);
            }

            throw $exception;
        }
    }

    private function parseActivityTypes(string $value): array
    {
        return collect(preg_split('/\R/u', $value) ?: [])
            ->map(static fn (string $item): string => trim($item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function clinicPhones(?string $phone): array
    {
        $phone = $this->nullableString($phone);

        return $phone === null
            ? []
            : [[
                'label' => 'Регистратура',
                'phone' => $phone,
            ]];
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function safeOriginalName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'license-document';

        return mb_substr($name, 0, 255);
    }

    private function extensionForMime(?string $mime): string
    {
        return match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw new RuntimeException('Недопустимый тип документа лицензии.'),
        };
    }
}
