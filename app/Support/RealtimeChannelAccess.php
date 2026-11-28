<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Banned;
use App\Models\RegistrationRequest;
use App\Models\User;

/** Authorization of a new subscription, not revocation of existing sockets. */
final class RealtimeChannelAccess
{
    public static function allowsAccount(User $user): bool
    {
        return $user->exists && !$user->trashed()
            && DevelopmentAuthAccess::allowsAccount($user->email)
            && !Banned::isActiveFor($user->getKey());
    }

    public static function personal(User $user, mixed $userId): bool
    {
        return (string) $user->getAuthIdentifier() === (string) $userId
            && self::allowsAccount($user);
    }

    public static function patient(User $user, mixed $userId): bool
    {
        if (!$user->hasRole('patients') || !self::personal($user, $userId)) {
            return false;
        }

        $application = RegistrationRequest::query()
            ->where('user_id', $user->getKey())->oldest('id')->first();

        return !$application || ($application->request_type === 'patient'
            && $application->status === 'approved' && $user->hasVerifiedEmail());
    }

    /** Both subscription and delivery use the same recipient boundary. */
    public static function laboratoryRecipient(User $user, string $clinicId, mixed $userId): bool
    {
        return (string) $user->getAuthIdentifier() === (string) $userId
            && self::legacyLaboratory($user, $clinicId);
    }

    public static function legacyLaboratory(User $user, string $clinicId): bool
    {
        if (!ctype_digit($clinicId) || (int) $clinicId <= 0
            || !$user->hasRole('laborant')
            || (int) ($user->laboratory_clinic_id ?? 0) !== (int) $clinicId
            || !self::allowsAccount($user)) {
            return false;
        }

        // Publicly registered laboratory staff use their own scoped workspace.
        // A stale legacy clinic assignment is not authority for this channel.
        return !RegistrationRequest::query()->where('user_id', $user->getKey())->exists();
    }
}
