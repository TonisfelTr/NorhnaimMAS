<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RegisteredDoctorAccess
{
    public function profile(User $user, bool $lock = false, bool $allowPrivate = false): Doctor
    {
        abort_unless($user->hasVerifiedEmail() && $user->hasRole('doctors'), 403);
        abort_if(Banned::query()->active()->where('user_id', $user->id)->exists(), 403);
        abort_unless(!$lock || DB::transactionLevel()>0,500);
        $applications = RegistrationRequest::query()->where('user_id', $user->id)->oldest('id');
        if ($lock) $applications->lockForUpdate();
        $application = $applications->first();
        abort_unless($application && $application->status === 'approved' && ($application->request_type === 'doctor'
            || ($allowPrivate && $application->request_type === 'private_doctor' && DoctorClinicMembershipService::enabled())),403);
        if ($application->request_type === 'private_doctor') {
            return app(DoctorClinicMembershipService::class)->doctor($user,$lock);
        }
        $profiles = $user->doctor()->where('registration_status', 'approved')
            ->where('accreditation_status', 'verified')->whereDate('accreditation_valid_until', '>=', today()->toDateString());
        if ($lock) $profiles->lockForUpdate();
        $doctor = $profiles->first();
        abort_unless($doctor && (int) ($application->payload['activation']['doctor_id'] ?? 0) === (int) $doctor->id, 403);
        return $doctor;
    }

    public function clinics(Doctor $doctor): Collection
    {
        $query = DB::table('clinic_doctors as m')->join('clinics as c', 'c.id', '=', 'm.clinic_id')
            ->where('m.doctor_id', $doctor->id)->where('m.status', 'active')
            ->where('c.id', '>', 0)->where('c.registration_status', 'active')->whereNull('c.deleted_at')
            ->select('c.id','c.name','c.timezone','m.is_primary','m.id as membership_id','m.started_at','m.ended_at')->orderByDesc('m.is_primary')->orderBy('c.name');
        return $query->get()->filter(function ($clinic) use ($doctor) {
            $day = DoctorClinicMembershipService::managedMembership((int)$clinic->membership_id)
                ? now(\App\Support\ClinicAppointmentTime::timezone((int)$clinic->id))->toDateString() : today()->toDateString();
            if (($clinic->started_at && substr((string)$clinic->started_at,0,10)>$day)
                || ($clinic->ended_at && substr((string)$clinic->ended_at,0,10)<$day)) return false;
            if (!DoctorClinicMembershipService::permitsMembership($doctor,(int)$clinic->id,(int)$clinic->membership_id)) return false;
            return app(ClinicRegistrationEligibility::class)->allows((int)$clinic->id);
        })->values();
    }
}
