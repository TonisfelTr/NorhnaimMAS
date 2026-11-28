<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RegisteredRegistrarAccess
{
    private function application(User $user, bool $lock): RegistrationRequest
    {
        $application = RegisteredStaffAccount::approved($user,'registrar',$lock);
        abort_unless($application,403);
        return $application;
    }

    private function scopedClinic(RegistrationRequest $application, int $clinicId, bool $lock): ?Clinic
    {
        if ($clinicId <= 0 || $clinicId !== (int)$application->clinic_id) return null;
        $activation = $application->payload['activation'] ?? [];
        $membershipId = (int)($activation['membership_id'] ?? 0);
        $reviewer = (int)($activation['reviewer_id'] ?? 0);
        if ($membershipId <= 0 || $reviewer <= 0 || $reviewer === (int)$application->user_id) return null;
        $clinics = Clinic::query()->whereKey($clinicId)->where('registration_status','active')->whereNull('deleted_at');
        if ($lock) $clinics->lockForUpdate();
        $clinic = $clinics->first();
        if (!$clinic) return null;
        $membership = DB::table('clinic_user_memberships')->where('id',$membershipId)
            ->where('clinic_id',$clinicId)->where('user_id',$application->user_id)
            ->where('role','registrar')->where('status','active')->where('granted_by_user_id',$reviewer)->whereNotNull('accepted_at');
        if ($lock) $membership->lockForUpdate();
        // Preserve the ability to cancel an existing unperformed visit after a license
        // expires. New bookings separately require a current site license.
        return $membership->first(['id']) ? $clinic : null;
    }

    public function clinics(User $user, bool $lock = false): Collection
    {
        $application = $this->application($user,$lock);
        $clinic = $this->scopedClinic($application,(int)$application->clinic_id,$lock);
        return $clinic ? collect([(object)['id'=>$clinic->id,'name'=>$clinic->name,'timezone'=>$clinic->timezone]]) : collect();
    }

    public function clinic(User $user, int $clinicId, bool $lock = false): Clinic
    {
        $clinic = $this->scopedClinic($this->application($user,$lock),$clinicId,$lock);
        abort_unless($clinic,403);
        return $clinic;
    }
}
