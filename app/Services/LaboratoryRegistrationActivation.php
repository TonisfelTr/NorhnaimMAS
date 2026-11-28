<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class LaboratoryRegistrationActivation
{
    // Called inside RegistrationReviewService's transaction while the request is locked.
    public function activate(RegistrationRequest $application, User $actor, int $laboratoryId): void
    {
        abort_unless(DB::transactionLevel() > 0 && $application->request_type === 'laborant'
            && $application->status === 'clinic_confirmed' && ($application->payload['clinic_activation']['decision'] ?? $application->payload['clinic_review']['decision'] ?? null) === 'confirm',409);
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if((int)$actor->id === (int)$application->user_id,403);
        StaffRegistrationEligibility::assertClinicManager($actor,(int)$application->clinic_id);
        $lab = DB::table('laboratories')->where('id', $laboratoryId)->where('clinic_id', $application->clinic_id)
            ->where('status', 'active')->whereNull('deleted_at')->lockForUpdate()->first();
        if (!$lab) throw ValidationException::withMessages(['laboratory_id'=>'Выберите действующую лабораторию своей клиники.']);
        $user = User::query()->lockForUpdate()->findOrFail($application->user_id);
        StaffRegistrationEligibility::assertCleanApplicant($user,'laboratory_id');
        $fields = PublicRegistrationService::privateFields($application);
        $now = now();
        $staffId = DB::table('laboratory_staff')->insertGetId([
            'user_id'=>$user->id, 'surname'=>$fields['surname'], 'name'=>$fields['name'],
            'patronym'=>$fields['patronym'] ?? null, 'phone'=>$fields['phone'], 'profession'=>$fields['profession'],
            'registration_status'=>'active', 'registration_submitted_at'=>$application->submitted_at,
            'registration_reviewed_at'=>$now, 'registration_reviewed_by_user_id'=>$actor->id,
            'created_at'=>$now, 'updated_at'=>$now,
        ]);
        $membershipId = DB::table('laboratory_staff_memberships')->insertGetId([
            'laboratory_id'=>$lab->id, 'laboratory_staff_id'=>$staffId, 'status'=>'active', 'is_primary'=>true,
            'position_title'=>$fields['profession'], 'started_at'=>now(\App\Support\ClinicAppointmentTime::timezone((int)$application->clinic_id))->toDateString(), 'granted_by_user_id'=>$actor->id,
            'accepted_at'=>$now, 'source'=>'self_request', 'created_at'=>$now, 'updated_at'=>$now,
        ]);
        $user->assignRole(Role::findOrCreate('laborant', 'web'));
        $payload = $application->payload;
        $payload['laboratory_id'] = $laboratoryId;
        $payload['activation'] = ['reviewer_id'=>$actor->id, 'activated_at'=>$now->toIso8601String(),
            'staff_id'=>$staffId, 'membership_id'=>$membershipId];
        $application->forceFill(['payload'=>$payload, 'status'=>'approved'])->save();
    }
}
