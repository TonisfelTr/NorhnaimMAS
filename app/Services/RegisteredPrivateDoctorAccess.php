<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RegisteredPrivateDoctorAccess
{
    /** Every request checks identity, verified accreditation, organization, license and membership. */
    public function context(User $user, bool $lock = false): array
    {
        abort_unless($user->hasVerifiedEmail() && $user->hasRole('doctors'),403);
        abort_if(Banned::query()->active()->where('user_id',$user->id)->exists(),403);
        $applications = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id');
        if ($lock) $applications->lockForUpdate();
        $a = $applications->first();
        abort_unless($a && $a->request_type === 'private_doctor' && $a->status === 'approved' && $a->clinic_id === null,403);
        $profiles = $user->doctor()->where('registration_status','approved')->where('accreditation_status','verified')
            ->whereNotNull('accreditation_valid_until');
        if ($lock) $profiles->lockForUpdate();
        $doctor = $profiles->first();
        $activation = $a->payload['activation'] ?? [];
        abort_unless($doctor && (int)($activation['doctor_id'] ?? 0) === (int)$doctor->id,403);
        $day = now(\App\Support\DoctorAppointmentTimezone::resolve($doctor))->toDateString();
        abort_if(substr((string)$doctor->getRawOriginal('accreditation_valid_until'),0,10) < $day,403);
        $links = DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->id)->where('status','active')
            ->where(fn ($q)=>$q->whereNull('started_at')->orWhereDate('started_at','<=',$day))
            ->where(fn ($q)=>$q->whereNull('ended_at')->orWhereDate('ended_at','>=',$day));
        if ($lock) $links->lockForUpdate();
        abort_unless($links->first(),403,'Частная практика неактивна.');
        abort_unless(DB::table('clinics')->where('id',0)->where('system_code','private_practice')->whereNull('medical_organization_id')
            ->whereNull('deleted_at')->where('registration_status','active')->exists(),403);
        $orgs = DB::table('medical_organizations')->where('id',(int)($activation['medical_organization_id'] ?? 0))
            ->where('organization_type','individual_entrepreneur')->where('status','active')->whereNull('deleted_at');
        if ($lock) $orgs->lockForUpdate();
        $organization = $orgs->first();
        abort_unless($organization,403,'Регистрация ИП неактивна.');
        $owners = DB::table('organization_memberships')->where('medical_organization_id',$organization->id)->where('user_id',$user->id)
            ->where('role','owner')->where('status','active');
        if ($lock) $owners->lockForUpdate();
        abort_unless($owners->first(),403);
        $licenses = DB::table('medical_organization_licenses')->where('id',(int)($activation['license_id'] ?? 0))
            ->where('medical_organization_id',$organization->id)->where('status','active')->whereNotNull('verified_at')
            ->whereRaw("TRIM(license_number) <> ''")
            ->where(fn ($q)=>$q->whereNull('valid_until')->orWhereDate('valid_until','>=',$day))
            ->where(fn ($q)=>$q->whereNull('issued_at')->orWhereDate('issued_at','<=',$day));
        if ($lock) $licenses->lockForUpdate();
        $license = $licenses->first();
        abort_unless($license,403,'Медицинская лицензия неактивна.');
        return compact('doctor','organization','license');
    }

    public function patients(Doctor $doctor)
    {
        // clinic 0 is shared infrastructure, never a grant to all private patients.
        return DB::table('patients as p')->join('private_practice_patients as pc','pc.patient_id','=','p.id')
            ->where('pc.doctor_id',$doctor->id)->where('pc.is_active',true);
    }

    public function schedules(Doctor $doctor)
    {
        return DB::table('employee_work_schedules')->where('clinic_id',0)->where('employee_type','doctor')->where('employee_id',$doctor->id);
    }
}
