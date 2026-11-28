<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use App\Support\LegacyPrescriptionAccess;
use App\Support\PatientClinicRevocation;
use Illuminate\Support\Facades\DB;

/** Lock the legacy single-practice scope before a clinical action. Not a new grant of access. */
final class LegacyClinicalAction
{
    public static function lock(?User $actor, int $patientId): array
    {
        abort_unless(DB::transactionLevel()>0,500);
        abort_unless($actor,403);
        $user=User::query()->find($actor->id);
        abort_unless($user && !Banned::query()->active()->where('user_id',$user->id)->exists(),403);
        $access=app(LegacyPrescriptionAccess::class);
        $candidate=$access->doctor($user);
        $doctor=Doctor::query()->whereKey($candidate->id)->where('user_id',$user->id)
            ->lockForUpdate()->firstOrFail();
        abort_unless($doctor->clinic_id!==null && ($doctor->registration_status===null || $doctor->registration_status==='approved'),403);
        $clinic=Clinic::query()->whereKey($doctor->clinic_id)->whereNull('deleted_at')
            ->where('registration_status','active')->lockForUpdate()->firstOrFail();
        abort_if((int)$clinic->id===0 && $clinic->system_code!=='private_practice',403);
        $patient=$access->patients($doctor)->without('doctor')->whereKey($patientId)->lockForUpdate()->firstOrFail();
        if ((int) $clinic->id > 0) {
            PatientClinicRevocation::assertNotRevoked((int) $patient->id, (int) $clinic->id);
        }
        $memberships=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)
            ->where('clinic_id',$clinic->id)->lockForUpdate()->get(['status']);
        abort_if($memberships->isNotEmpty() && !$memberships->contains('status','active'),403);
        RegistrationClinicalHolds::assertLegacyAllowed($doctor,$clinic);
        $organizationId=(int)$clinic->id>0 ? (int)$clinic->medical_organization_id : 0;
        $revision=RegistrationClinicalHolds::revision((int)$doctor->id,$organizationId);
        return compact('user','doctor','clinic','patient','organizationId','revision');
    }
}
