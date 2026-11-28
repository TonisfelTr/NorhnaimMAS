<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Never borrow a sibling site's license. Legacy clinics without legal organization retain existing behavior. */
final class ClinicRegistrationEligibility
{
    public function allows(int $clinicId, bool $lock = false): bool
    {
        if ($clinicId <= 0) return false;
        if ($lock) abort_unless(DB::transactionLevel() > 0, 500);
        $query = DB::table('clinics')->where('id',$clinicId)->whereNull('deleted_at')->where('registration_status','active');
        if ($lock) $query->lockForUpdate();
        $clinic = $query->first(['id','medical_organization_id']);
        if (!$clinic) return false;
        if ($clinic->medical_organization_id === null) return true;
        $today = now(\App\Support\ClinicAppointmentTime::timezone($clinicId))->toDateString();
        return app(RegistrationBookingEligibility::class)->clinicAllows($clinicId,$today,$today,$lock);
    }
}
