<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

final class RegistrarRegistrationActivation
{
    /** The caller has locked the registration request in the review transaction. */
    public function activate(RegistrationRequest $application, User $actor): void
    {
        abort_unless(DB::transactionLevel() > 0 && $application->request_type === 'registrar'
            && $application->status === 'clinic_confirmed' && ($application->payload['clinic_activation']['decision'] ?? $application->payload['clinic_review']['decision'] ?? null) === 'confirm',409);
        $clinicId = (int) $application->clinic_id;
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if((int)$actor->id === (int)$application->user_id,403);
        StaffRegistrationEligibility::assertClinicManager($actor,$clinicId);
        $user = User::query()->lockForUpdate()->findOrFail($application->user_id);
        StaffRegistrationEligibility::assertCleanApplicant($user);
        $now=now();
        $membershipId=DB::table('clinic_user_memberships')->insertGetId([
            'clinic_id'=>$clinicId,'user_id'=>$user->id,'role'=>'registrar','status'=>'active',
            'granted_by_user_id'=>$actor->id,'accepted_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        $user->assignRole(Role::findOrCreate('registrar','web'));
        $payload=$application->payload;
        $payload['activation']=['membership_id'=>$membershipId,'reviewer_id'=>$actor->id,'activated_at'=>$now->toIso8601String()];
        $application->forceFill(['payload'=>$payload,'status'=>'approved'])->save();
    }
}
