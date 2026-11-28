<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Manual, documented platform review. No claimed external registry integration. */
final class PrivatePracticeRegistration
{
    public static function reviewVersion(RegistrationRequest $application): string
    {
        return hash('sha256', (string)($application->payload['private'] ?? '').':'.$application->status);
    }

    public function validateDetails(array $fields): array
    {
        $data = Validator::make($fields, [
            'inn'=>'required|digits:12', 'ogrn'=>'required|digits:15',
            'license_number'=>'required|string|max:100',
            'license_valid_until'=>'nullable|date_format:Y-m-d|after_or_equal:today',
            'practice_address'=>'required|string|min:5|max:500',
            'practice_timezone'=>'required|string|max:64',
        ])->validate();
        if (!PublicRegistrationService::validInn($data['inn'])) {
            throw ValidationException::withMessages(['inn'=>'Неверное контрольное число ИНН.']);
        }
        if (!str_starts_with($data['ogrn'], '3') || !PublicRegistrationService::validOgrn($data['ogrn'])) {
            throw ValidationException::withMessages(['ogrn'=>'Неверное контрольное число ОГРНИП.']);
        }
        $data['license_number'] = trim($data['license_number']);
        if ($data['license_number'] === '') throw ValidationException::withMessages(['license_number'=>'Укажите номер лицензии.']);
        $data['license_valid_until'] = $data['license_valid_until'] ?? null;
        $data['practice_timezone'] = DoctorAppointmentTimezone::normalize($data['practice_timezone']);
        if (!$data['practice_timezone']) throw ValidationException::withMessages(['practice_timezone'=>'Укажите часовой пояс.']);
        return $data;
    }

    public function activate(RegistrationRequest $application, User $user, User $reviewer, array $fields): array
    {
        abort_unless(DB::transactionLevel() > 0 && $application->request_type === 'private_doctor'
            && $application->status === 'professional_confirmed' && $application->clinic_id === null
            && (int)$application->user_id === (int)$user->id && $reviewer->hasRole('admins')
            && $reviewer->hasVerifiedEmail() && (int)$reviewer->id !== (int)$user->id, 403);
        $data = $this->validateDetails($fields);
        $now = now();
        app(RegistrationIdentityReservation::class)->assertAvailable(
            $data['inn'], $data['ogrn'], [$data['license_number']], null, 'checked'
        );
        $name = trim(implode(' ',array_filter([$fields['surname'] ?? '',$fields['name'] ?? '',$fields['patronym'] ?? ''])));
        $orgId = DB::table('medical_organizations')->insertGetId([
            'organization_type'=>'individual_entrepreneur','name'=>'ИП '.$name,
            'inn'=>$data['inn'],'ogrn'=>$data['ogrn'],'contact_phone'=>$fields['phone'],'contact_email'=>$user->email,
            'status'=>'active','created_by_user_id'=>$user->id,'reviewed_by_user_id'=>$reviewer->id,
            'submitted_at'=>$application->submitted_at,'reviewed_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        $licenseId = DB::table('medical_organization_licenses')->insertGetId([
            'medical_organization_id'=>$orgId,'license_number'=>$data['license_number'],
            'valid_until'=>$data['license_valid_until'] ?? null,'status'=>'active','verification_source'=>'manual',
            'verified_by_user_id'=>$reviewer->id,'verified_at'=>$now,
            'verification_payload'=>json_encode(['review_request_id'=>$application->id,'activity_address'=>$data['practice_address'],'speciality'=>$fields['profession'],'review_method'=>'manual'],JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at'=>$now,'updated_at'=>$now,
        ]);
        DB::table('organization_memberships')->insert([
            'medical_organization_id'=>$orgId,'user_id'=>$user->id,'role'=>'owner','status'=>'active',
            'accepted_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        return ['medical_organization_id'=>$orgId,'license_id'=>$licenseId,'address'=>$data['practice_address'],'timezone'=>$data['practice_timezone']];
    }
}
