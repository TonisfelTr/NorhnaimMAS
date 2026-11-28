<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Support\Facades\DB;

final class RegisteredLaboratoryAccess
{
    public function ids(User $user, bool $lock = false): array
    {
        $application = RegisteredStaffAccount::approved($user,'laborant',$lock);
        if (!$application) return [];
        $clinicId = (int)$application->clinic_id;
        $labId = (int)($application->payload['laboratory_id'] ?? 0);
        $activation = $application->payload['activation'] ?? [];
        $reviewer = (int)($activation['reviewer_id'] ?? 0);
        if ($labId <= 0 || $reviewer <= 0 || $reviewer === (int)$user->id) return [];
        if (!app(ClinicRegistrationEligibility::class)->allows($clinicId,$lock)) return [];
        $labs = DB::table('laboratories')->where('id',$labId)->where('clinic_id',$clinicId)
            ->where('status','active')->whereNull('deleted_at');
        if ($lock) $labs->lockForUpdate();
        if (!$labs->first(['id'])) return [];
        $staff = DB::table('laboratory_staff')->where('user_id',$user->id)->where('registration_status','active')
            ->where('registration_reviewed_by_user_id',$reviewer)->whereNotNull('registration_reviewed_at');
        if (array_key_exists('staff_id',$activation)) $staff->where('id',(int)$activation['staff_id']);
        if ($lock) $staff->lockForUpdate();
        $profile = $staff->first(['id']);
        if (!$profile) return [];
        $day = now(ClinicAppointmentTime::timezone($clinicId))->toDateString();
        $memberships = DB::table('laboratory_staff_memberships')->where('laboratory_staff_id',$profile->id)
            ->where('laboratory_id',$labId)->where('status','active')->where('source','self_request')
            ->where('granted_by_user_id',$reviewer)->whereNotNull('accepted_at')
            ->where(fn($q) => $q->whereNull('started_at')->orWhereDate('started_at','<=',$day))
            ->where(fn($q) => $q->whereNull('ended_at')->orWhereDate('ended_at','>=',$day));
        // Pre-patch approvals have only reviewer_id and laboratory_id. New approvals
        // bind the exact membership so an unrelated replacement row is not a grant.
        if (array_key_exists('membership_id',$activation)) $memberships->where('id',(int)$activation['membership_id']);
        if ($lock) $memberships->lockForUpdate();
        return $memberships->first(['id']) ? [$labId] : [];
    }
}
