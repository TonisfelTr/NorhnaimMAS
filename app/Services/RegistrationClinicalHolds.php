<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Separate local clinical hold. Never changes licenses, roles, records or booking-hold decisions. */
final class RegistrationClinicalHolds extends RegistrationBookingHolds
{
    protected const MANAGEMENT_FLAG = 'registration_registry.clinical_hold_management_enabled';
    public const TABLE = 'registration_clinical_hold_events';
    public const UNAVAILABLE = 'Новые медицинские действия ограничены администрацией платформы.';

    public static function blocked(int $doctorId,int $organizationId): bool
    {
        return static::held('doctor',$doctorId) || static::held('organization',$organizationId);
    }

    /** Caller must already hold the doctor and organization locks for any write. */
    public static function assertAllowed(int $doctorId,int $organizationId): void
    {
        abort_unless(DB::transactionLevel()>0,500);
        abort_if(static::blocked($doctorId,$organizationId),403,static::UNAVAILABLE);
    }

    /** Legacy callers must hold both the physician and current clinic rows in this transaction. */
    public static function assertLegacyAllowed(Doctor $doctor, Clinic $clinic): void
    {
        abort_unless(DB::transactionLevel()>0,500);
        abort_unless($doctor->clinic_id!==null && (int)$doctor->clinic_id===(int)$clinic->id,403);
        $organizationId=0;
        if ((int)$clinic->id>0) {
            $organizationId=(int)$clinic->medical_organization_id;
            if ($organizationId>0) {
                abort_unless(DB::table('medical_organizations')->where('id',$organizationId)
                    ->lockForUpdate()->first(['id']),403);
            }
        }
        // Legacy clinic 0 is a shared sentinel, not an organization. New private doctors
        // are already excluded by the legacy access boundary and use their actual owner context.
        static::assertAllowed((int)$doctor->id,$organizationId);
    }

    /** Bind a room to the decision history of both actual owners. Releasing a hold cannot revive an old token. */
    public static function revision(int $doctorId,int $organizationId): string
    {
        if (!Schema::hasTable(static::TABLE)) {
            abort_if(config(static::MANAGEMENT_FLAG),503);
            return '0:0';
        }
        $last=static fn(string $type,int $id): int => (int)DB::table(static::TABLE)
            ->where('target_type',$type)->where('target_id',$id)->max('id');
        return $last('doctor',$doctorId).':'.$last('organization',$organizationId);
    }
}
