<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Optional local-document gate for NEW appointments only. Never changes medical records or access roles. */
final class RegistrationBookingEligibility
{
    public const DOCTOR_UNAVAILABLE = 'Новая запись к врачу недоступна: необходимо проверить актуальность аккредитации.';
    public const CLINIC_UNAVAILABLE = 'Новая запись в клинику недоступна: необходимо проверить действующую лицензию на эту площадку.';

    public static function enabled(): bool
    {
        return config('registration_registry.booking_eligibility_required') === true;
    }

    /** Both the current local day and the day of the proposed appointment must be covered. */
    public function doctorAllows(int $doctorId, string $today, string $date, bool $lock = false): bool
    {
        $from=min($today,$date); $until=max($today,$date);
        $lock=$lock && DB::transactionLevel()>0;
        $profiles=DB::table('doctors')->where('id',$doctorId)
            ->where(fn ($q)=>$q->whereNull('registration_status')->orWhere('registration_status','approved'))
            ->where('accreditation_status','verified')->whereNotNull('professional_verified_at')
            ->whereDate('accreditation_valid_until','>=',$until)
            ->where(fn ($q)=>$q->whereNull('accreditation_valid_from')->orWhereDate('accreditation_valid_from','<=',$from));
        if ($lock) $profiles->lockForUpdate();
        $doctor=$profiles->first(['id','accreditation_number','accreditation_speciality','accreditation_valid_until']);
        if (!$doctor || trim((string)$doctor->accreditation_number)==='' || trim((string)$doctor->accreditation_speciality)==='') return false;
        // A historical document with a different expiry or specialty cannot confirm the current profile.
        $credentials=DB::table('doctor_credentials')->where('doctor_id',$doctorId)->where('kind','accreditation')
            ->where('registry_number',$doctor->accreditation_number)->where('speciality',$doctor->accreditation_speciality)
            ->whereDate('valid_until',(string)$doctor->accreditation_valid_until)
            ->where('verification_status','verified')->whereNotNull('verified_at')
            ->where(fn ($q)=>$q->whereNull('issued_at')->orWhereDate('issued_at','<=',$from));
        if ($lock) $credentials->lockForUpdate();
        return $credentials->orderByDesc('id')->first(['id'])!==null;
    }

    /** An unrelated site or a license valid only on one of the two days is insufficient. */
    public function clinicAllows(int $clinicId, string $today, string $date, bool $lock = false): bool
    {
        if ($clinicId<=0) return false; // Never interpret the private sentinel as a licensed clinic.
        $from=min($today,$date); $until=max($today,$date);
        $lock=$lock && DB::transactionLevel()>0;
        $clinics=DB::table('clinics')->where('id',$clinicId)->where('registration_status','active')
            ->whereNull('deleted_at')->whereNotNull('medical_organization_id');
        if ($lock) $clinics->lockForUpdate();
        $clinic=$clinics->first(['id','medical_organization_id']);
        if (!$clinic || (int)$clinic->medical_organization_id<=0) return false;
        $orgs=DB::table('medical_organizations')->where('id',$clinic->medical_organization_id)
            ->where('status','active')->whereNull('deleted_at');
        if ($lock) $orgs->lockForUpdate();
        if (!$orgs->first(['id'])) return false;
        $licenses=DB::table('medical_organization_license_clinics as s')
            ->join('medical_organization_licenses as l',function ($join) {
                $join->on('l.id','=','s.medical_organization_license_id')
                    ->on('l.medical_organization_id','=','s.medical_organization_id');
            })->where('s.clinic_id',$clinicId)->where('s.medical_organization_id',$clinic->medical_organization_id)
            ->where('l.status','active')->whereNotNull('l.verified_at')
            ->whereRaw("trim(l.license_number) <> ''")
            ->where(fn ($q)=>$q->whereNull('l.issued_at')->orWhereDate('l.issued_at','<=',$from))
            ->where(fn ($q)=>$q->whereNull('l.valid_until')->orWhereDate('l.valid_until','>=',$until));
        if ($lock) $licenses->lockForUpdate();
        return $licenses->orderBy('l.id')->first(['l.id'])!==null;
    }
}
