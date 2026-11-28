<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A public staff activation must never repurpose an existing profile or its rights. */
final class StaffRegistrationEligibility
{
    public static function assertCleanApplicant(User $user, string $errorField = 'checked'): void
    {
        abort_unless(DB::transactionLevel() > 0,500);
        abort_unless($user->hasVerifiedEmail() && DevelopmentAuthAccess::allowsAccount($user->email)
            && !Banned::isActiveFor($user->id),403);
        if ($user->roles()->exists() || $user->permissions()->exists() || $user->doctor()->exists()
            || $user->patient()->exists() || $user->nurse()->exists() || $user->laboratory_clinic_id !== null
            || DB::table('clinic_user_memberships')->where('user_id',$user->id)->exists()
            || DB::table('organization_memberships')->where('user_id',$user->id)->exists()
            || DB::table('laboratory_staff')->where('user_id',$user->id)->exists()) {
            throw ValidationException::withMessages([$errorField=>'У аккаунта уже есть профиль или права. Требуется отдельная проверка.']);
        }
    }

    /** The calling transaction must lock the user before checking the direct membership. */
    public static function assertClinicManager(User $actor, int $clinicId): void
    {
        abort_unless(DB::transactionLevel() > 0,500);
        abort_unless($clinicId > 0 && $actor->hasVerifiedEmail() && $actor->hasRole('clinic_admin')
            && DevelopmentAuthAccess::allowsAccount($actor->email) && !Banned::isActiveFor($actor->id),403);
        abort_unless(DB::table('clinic_user_memberships')->where('clinic_id',$clinicId)->where('user_id',$actor->id)
            ->where('role','clinic_admin')->where('status','active')->lockForUpdate()->first(['id']),403);
        if (!app(ClinicRegistrationEligibility::class)->allows($clinicId,true)) {
            throw ValidationException::withMessages(['clinic_id'=>'У клиники нет действующей регистрации и лицензии на эту площадку.']);
        }
    }
}
