<?php

declare(strict_types=1);

namespace App\Billing;

use App\Models\Banned;
use App\Models\MedicalOrganization;
use App\Models\OrganizationMembership;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class BalanceAccess
{
    public const REGISTRATION_TYPES = ['patient', 'doctor', 'private_doctor', 'clinic'];
    private const FINANCE_ROLES = ['owner', 'admin', 'accountant'];

    public static function allows(?User $user): bool
    {
        if (!$user || !$user->hasVerifiedEmail() || Banned::isActiveFor($user->getKey())) return false;
        $application = RegistrationRequest::query()->where('user_id', $user->getKey())->oldest('id')->first();
        return !$application || ($application->status === 'approved' && in_array($application->request_type, self::REGISTRATION_TYPES, true));
    }

    /** Legal-organization finance membership, not a medical role or clinical permission. */
    public static function organizations(User $user): Builder
    {
        return MedicalOrganization::query()->where('status', MedicalOrganization::STATUS_ACTIVE)
            ->whereHas('memberships', static fn (Builder $q) => $q->where('user_id', $user->getKey())
                ->where('status', OrganizationMembership::STATUS_ACTIVE)->whereIn('role', self::FINANCE_ROLES));
    }

    public static function organization(User $user, ?int $id): ?MedicalOrganization
    {
        abort_unless(self::allows($user), 403);
        if ($id === null) return null;
        // Never substitute another clinic or organization when a membership has ended.
        return self::organizations($user)->whereKey($id)->firstOrFail();
    }
}
