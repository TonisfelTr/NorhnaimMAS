<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pilot: close an unused additional membership, never an original or private membership. */
final class DoctorClinicMembershipEnd
{
    public const TABLE='doctor_clinic_membership_end_events';

    public static function enabled(): bool
    {
        return DoctorClinicMembershipService::enabled() && config('registration.membership_end_enabled')===true && Schema::hasTable(self::TABLE);
    }

    public function version(object $row): string
    {
        return hash_hmac('sha256',json_encode([(int)$row->id,(int)$row->membership_id,(int)$row->doctor_id,(int)$row->clinic_id,(int)$row->user_id,$row->status],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public function end(User $actor,int $id,string $version,bool $staff): void
    {
        abort_unless(self::enabled(),404);
        DB::transaction(function () use ($actor,$id,$version,$staff): void {
            $service=app(DoctorClinicMembershipService::class);
            $q=DB::table(DoctorClinicMembershipService::TABLE)->where('id',$id)->where('status','approved');
            if ($staff) {
                $scope=$service->clinicIds($actor);abort_if($scope===[],403);$q->whereIn('clinic_id',$scope);
            } else $q->where('user_id',$actor->id);
            $hint=$q->first();abort_unless($hint,404);
            $owner=User::query()->findOrFail($hint->user_id);$doctor=$service->doctor($owner,true);
            $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
            if ($staff) {
                abort_if($actor->hasRole('admins') || (int)$actor->id===(int)$owner->id,403);
                StaffRegistrationEligibility::assertClinicManager($actor,(int)$hint->clinic_id);
            } else abort_unless((int)$actor->id===(int)$owner->id,403);
            $row=DB::table(DoctorClinicMembershipService::TABLE)->where('id',$id)->lockForUpdate()->first();
            abort_unless($row && $row->status==='approved' && (int)$row->doctor_id===(int)$doctor->id && hash_equals($this->version($row),$version),409);
            $link=DB::table('clinic_doctors')->where('id',$row->membership_id)->where('clinic_id',$row->clinic_id)->where('doctor_id',$doctor->id)->lockForUpdate()->first();
            abort_unless($link && $link->status==='active' && !$link->is_primary && !$link->ready_for_telemedicine && $link->source==='self_request' && $link->ended_at===null,409);
            // Conservative boundary: no patient, visit, schedule, price or cabinet history in this site.
            foreach (['patients','patient_clinics','registry_records','doctor_pricelists'] as $table) {
                abort_if(DB::table($table)->where('clinic_id',$row->clinic_id)->where('doctor_id',$doctor->id)->exists(),409);
            }
            abort_if(DB::table('employee_work_schedules')->where('clinic_id',$row->clinic_id)->where('employee_type','doctor')->where('employee_id',$doctor->id)->exists(),409);
            abort_if(DB::table('clinic_cabinets')->where('clinic_id',$row->clinic_id)->where(fn ($q)=>$q->where('doctor_id',$doctor->id)->orWhere('replace_doctor_id',$doctor->id))->exists(),409);
            abort_if(DB::table(self::TABLE)->where('membership_id',$link->id)->exists(),409);
            $now=now()->utc()->toIso8601String();
            DB::table('clinic_doctors')->where('id',$link->id)->update(['status'=>'ended','is_primary'=>false,'ready_for_telemedicine'=>false,
                'ended_at'=>now(ClinicAppointmentTime::timezone((int)$row->clinic_id))->toDateString(),'updated_at'=>$now]);
            DB::table(self::TABLE)->insert(['membership_id'=>$link->id,'request_id'=>$row->id,'actor_user_id'=>$actor->id,
                'reason_code'=>$staff?'clinic_termination':'doctor_termination','occurred_at'=>$now]);
        },3);
    }
}
