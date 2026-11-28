<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared transaction-scoped identity reservation for organization and private-practice registration. */
final class RegistrationIdentityReservation
{
    public function assertAvailable(string $inn, string $ogrn, array $licenseNumbers, ?int $exceptOrganizationId = null, ?string $errorField = null): void
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $numbers = [];
        foreach ($licenseNumbers as $number) {
            $number = trim((string)$number);
            if ($number === '') continue;
            // Use the same database normalization for lock keys and lookups.
            $numbers[] = (string)DB::selectOne('SELECT LOWER(TRIM(CAST(? AS VARCHAR))) AS normalized', [$number])->normalized;
        }
        $numbers = array_values(array_unique($numbers));
        if (!$numbers) {
            throw ValidationException::withMessages([$errorField ?? 'license_number'=>'Укажите номер медицинской лицензии.']);
        }
        if (DB::getDriverName() === 'pgsql') {
            $keys = ['norhnaim-legal-inn:'.$inn, 'norhnaim-legal-ogrn:'.$ogrn];
            foreach ($numbers as $number) $keys[] = 'norhnaim-legal-license:'.$number;
            sort($keys, SORT_STRING);
            foreach (array_unique($keys) as $key) {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$key]);
            }
        }
        $organizations = DB::table('medical_organizations')->whereNull('deleted_at')->where('status','<>','rejected');
        if ($exceptOrganizationId !== null) $organizations->where('id','<>',$exceptOrganizationId);
        if ((clone $organizations)->where('inn',$inn)->exists()) {
            throw ValidationException::withMessages([$errorField ?? 'inn'=>'Организация с такими реквизитами уже существует или ожидает проверки.']);
        }
        if ((clone $organizations)->where('ogrn',$ogrn)->exists()) {
            throw ValidationException::withMessages([$errorField ?? 'ogrn'=>'Организация с такими реквизитами уже существует или ожидает проверки.']);
        }
        $licenses = DB::table('medical_organization_licenses as l')
            ->join('medical_organizations as o','o.id','=','l.medical_organization_id')
            ->whereNull('o.deleted_at')->where('o.status','<>','rejected')->where('l.status','<>','rejected');
        if ($exceptOrganizationId !== null) $licenses->where('o.id','<>',$exceptOrganizationId);
        $duplicate = $licenses->where(fn ($q)=>$q
            ->whereIn(DB::raw('LOWER(TRIM(l.license_number))'),$numbers)
            ->orWhereIn(DB::raw('LOWER(TRIM(l.registry_number))'),$numbers))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([$errorField ?? 'license_number'=>'Лицензия уже связана с другой организацией или ожидает проверки. Требуется отдельное рассмотрение.']);
        }
    }
}
