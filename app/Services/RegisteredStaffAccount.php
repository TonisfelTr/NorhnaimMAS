<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;

/** A role alone is not proof of an approved public staff application. */
final class RegisteredStaffAccount
{
    public static function approved(User $user, string $role, bool $lock = false): ?RegistrationRequest
    {
        abort_unless(!$lock || DB::transactionLevel() > 0,500);
        $applications = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id');
        if ($lock) $applications->lockForUpdate();
        $application = $applications->first();
        if (!$application || $application->request_type !== $role || $application->status !== 'approved'
            || (int)$application->clinic_id <= 0) return null;
        $users = User::query()->whereKey($user->id);
        if ($lock) $users->lockForUpdate();
        $fresh = $users->first();
        if (!$fresh || !$fresh->hasVerifiedEmail() || !DevelopmentAuthAccess::allowsAccount($fresh->email)
            || Banned::isActiveFor($fresh->id) || !$fresh->hasRole($role)
            || $fresh->roles()->where('name','<>',$role)->exists()) return null;
        return $application;
    }
}
