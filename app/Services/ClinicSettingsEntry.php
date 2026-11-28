<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Entry to the existing doctor-panel settings, never a clinical role grant. */
final class ClinicSettingsEntry
{
    public const ROUTES = [
        'doctors.settings.index',
        'doctors.settings.index.update',
        'doctors.settings.employees.update',
    ];

    public const REQUEST_CLINIC = 'clinic_settings_clinic';

    public static function forRequest(Request $request): Clinic
    {
        $clinic = $request->attributes->get(self::REQUEST_CLINIC);
        abort_unless($clinic instanceof Clinic, 403);

        return $clinic;
    }

    public static function canManageEmployees(?Doctor $doctor, Clinic $clinic): bool
    {
        return $doctor !== null
            && (int) $doctor->clinic_id === (int) $clinic->getKey()
            && (int) $doctor->getKey() === (int) $clinic->headmaster_id;
    }

    public function clinicId(?User $user): ?int
    {
        if (!$user || !$user->hasVerifiedEmail() || !$user->hasRole('clinic_admin') || Banned::isActiveFor($user->id)) {
            return null;
        }
        $ids=DB::table('clinic_user_memberships as m')->join('clinics as c','c.id','=','m.clinic_id')
            ->where('m.user_id',$user->id)->where('m.role','clinic_admin')->where('m.status','active')
            ->where('c.id','>',0)->whereNull('c.deleted_at')->where('c.registration_status','active')
            ->orderBy('c.id')->pluck('c.id')->map(fn ($id)=>(int)$id)->unique()->values()->all();
        if ($ids===[]) return null;
        $application=RegistrationRequest::query()->where('user_id',$user->id)->oldest('id')->first();
        if ($application && (
            $application->status !== 'approved'
            || !in_array($application->request_type, ['clinic', 'doctor', 'private_doctor'], true)
        )) {
            return null;
        }
        // Existing settings use the physician's clinic when a physician profile exists.
        // Do not silently substitute another clinic if its direct membership was revoked.
        $doctorClinic=(int)($user->doctor?->clinic_id ?? 0);
        if ($doctorClinic>0) return in_array($doctorClinic,$ids,true)?$doctorClinic:null;
        if ($application && $application->request_type==='clinic') {
            $clinic=(int)$application->clinic_id;
            return in_array($clinic,$ids,true)?$clinic:null;
        }
        // Legacy non-physician administrator: a single unambiguous direct membership.
        return count($ids)===1?$ids[0]:null;
    }
}
