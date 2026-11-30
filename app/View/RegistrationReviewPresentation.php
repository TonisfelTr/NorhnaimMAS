<?php

declare(strict_types=1);

namespace App\View;

use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\DoctorClinicMembershipService;
use App\Services\OrganizationSiteRegistration;
use App\Services\PatientClinicAttachmentRequests;
use App\Services\PatientIdentityReviewAccess;
use App\Services\PatientIdentityReviewGrantManagement;
use App\Services\PrivateTelemedicinePermissions;
use App\Services\RegistrationRegistryReview;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

final class RegistrationReviewPresentation
{
    private const STAGES = [
        'manual_review' => 'Проверка квалификации',
        'awaiting_clinic' => 'На подтверждении клиники',
        'clinic_confirmed' => 'Клиника подтвердила',
        'professional_confirmed' => 'Квалификация подтверждена',
    ];

    private const QUALIFICATION_FIELDS = [
        'birth_at' => 'Дата рождения',
        'snils' => 'СНИЛС',
        'accreditation_number' => 'Номер аккредитации',
        'accreditation_valid_until' => 'Аккредитация действует до',
    ];

    private const PRACTICE_FIELDS = [
        'inn' => 'ИНН',
        'ogrn' => 'ОГРНИП',
        'license_number' => 'Медицинская лицензия',
        'practice_address' => 'Адрес частной практики',
        'practice_timezone' => 'Часовой пояс',
        'license_valid_until' => 'Лицензия действует до',
    ];

    public function present(
        iterable $applications,
        array $fields,
        bool $platform,
        bool $hasManagedClinics,
        array $platformRechecks,
        array $clinicDecisions,
        Collection $laboratories,
        User $actor
    ): array {
        $registry = $platform && config('registration_registry.enabled')
            && RegistrationRegistryReview::canAdmin($actor);
        $rows = [];
        foreach ($applications as $application) {
            $id = $application->id;
            $data = $fields[$id] ?? [];
            $names = array_values(array_filter([
                trim((string) ($data['surname'] ?? '')),
                trim((string) ($data['name'] ?? '')),
                trim((string) ($data['patronym'] ?? '')),
            ], static fn (string $part): bool => $part !== ''));
            $platformRechecks[$id] = $platformRechecks[$id] ?? false;
            $clinicDecisions[$id] = $clinicDecisions[$id] ?? false;
            $showCredentials = $platform && (
                in_array($application->status, ['manual_review', 'professional_confirmed'], true)
                || $platformRechecks[$id]
            );
            $initials = '';
            foreach (array_slice($names, 0, 2) as $part) {
                $initials .= mb_substr($part, 0, 1);
            }
            $canOpenRegistry = $registry && (int) $application->user_id !== (int) $actor->id
                && in_array($application->request_type, ['doctor', 'private_doctor'], true);

            $rows[$id] = [
                'name' => implode(' ', $names) ?: 'Заявка №' . $id,
                'initials' => mb_strtoupper($initials) ?: '№',
                'stage' => self::STAGES[$application->status] ?? 'На рассмотрении',
                'details' => $this->details($application, $data, $showCredentials, $laboratories),
                'registryUrl' => $canOpenRegistry
                    ? route('registration.review.registry.show', ['application', $id]) : null,
            ];
        }

        return [
            'reviewRows' => $rows,
            'reviewTools' => $this->tools($actor, $platform, $hasManagedClinics, $registry),
            'platformRechecks' => $platformRechecks,
            'clinicDecisions' => $clinicDecisions,
            'reviewOld' => $this->formInput(),
        ];
    }

    private function formInput(): array
    {
        $input = [];
        foreach (['registration_review_form', 'review_application_id', 'laboratory_id', 'comment', 'clinic_id', 'name'] as $key) {
            $value = old($key);
            $input[$key] = is_string($value) || is_int($value) ? (string) $value : '';
        }

        return $input;
    }

    private function details(RegistrationRequest $application, array $data, bool $showCredentials, Collection $laboratories): array
    {
        $details = [
            'Место работы' => $application->request_type === 'private_doctor'
                ? 'Частная практика' : ($application->clinic?->name ?? 'Клиника не указана'),
        ];
        if (!empty($data['profession'])) {
            $details['Специальность'] = $data['profession'];
        }
        $details['Электронная почта'] = $application->user?->email ?: 'Не указана';
        $details['Телефон'] = $data['phone'] ?? 'Не указан';
        if ($application->request_type === 'laborant') {
            $labId = $application->payload['laboratory_id'] ?? null;
            $details['Лаборатория'] = $labId
                ? ($laboratories->get($application->clinic_id)?->firstWhere('id', $labId)?->name ?? '№' . $labId)
                : 'Определяет клиника';
        }
        if ($showCredentials) {
            $labels = self::QUALIFICATION_FIELDS;
            if ($application->request_type === 'private_doctor') {
                $labels += self::PRACTICE_FIELDS;
            }
            foreach ($labels as $key => $label) {
                $value = $data[$key] ?? null;
                if ($value === null || $value === '') {
                    $details[$label] = $key === 'license_valid_until' ? 'Срок не указан' : 'Не указано';
                } elseif (in_array($key, ['birth_at', 'accreditation_valid_until', 'license_valid_until'], true)
                    && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string) $value, $date)) {
                    $details[$label] = $date[3] . '.' . $date[2] . '.' . $date[1];
                } else {
                    $details[$label] = $value;
                }
            }
        }

        return $details;
    }

    private function tools(User $actor, bool $platform, bool $hasManagedClinics, bool $registry): array
    {
        $links = [];
        if ($platform) {
            if ($registry) {
                $links[] = $this->link('Официальные реестры', 'registration.review.registry.index', 'registry');
            }
            if (PrivateTelemedicinePermissions::canAdmin($actor)) {
                $links[] = $this->link('Частная телемедицина', 'registration.review.private-telemedicine.index', 'telemedicine');
            }
            if (PatientIdentityReviewGrantManagement::canManage($actor)) {
                $links[] = $this->link('Полномочия проверки личности', 'registration.identity-review-permissions.index', 'identityGrant');
            }
            if (Route::has('registration.sites.review') && class_exists(OrganizationSiteRegistration::class)
                && OrganizationSiteRegistration::enabled()) {
                $links[] = $this->link('Новые площадки организаций', 'registration.sites.review', 'site');
            }
        } else {
            if ($hasManagedClinics && Route::has('registration.memberships.review') && class_exists(DoctorClinicMembershipService::class)
                && DoctorClinicMembershipService::enabled()) {
                $links[] = $this->link('Дополнительные места работы', 'registration.memberships.review', 'membership');
            }
            if (config('patient_attachments.enabled') === true && app(PatientClinicAttachmentRequests::class)->canReviewPortal($actor)) {
                $links[] = $this->link('Открыть заявки на прикрепление', 'registration.attachments.index', 'attachment');
            }
            if (config('patient_identity_review.enabled') === true && app(PatientIdentityReviewAccess::class)->canOpenPortal($actor)) {
                $links[] = $this->link('Проверка личности пациентов', 'registration.identity-review.index', 'identity');
            }
        }

        return $links;
    }

    private function link(string $label, string $name, string $icon): array
    {
        return ['label' => $label, 'url' => route($name), 'icon' => $icon];
    }
}
