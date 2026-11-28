<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\PatientClinicAttachmentRequests as Requests;
use App\Services\RegisteredClinicalAccess;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientClinicAttachmentRequestsTest extends TestCase
{
    use RefreshDatabase;

    private function account(string ...$roles): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function clinic(): array
    {
        $clinic = Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC']);
        $admin = $this->account('clinic_admin');
        $this->grant($admin, $clinic);
        return [$clinic, $admin, $this->doctor($clinic)];
    }

    private function grant(User $user, Clinic $clinic): void
    {
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$user->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
    }

    private function doctor(Clinic $clinic): Doctor
    {
        $user = $this->account('doctors');
        // The current relation is explicit, not inferred from doctors.clinic_id.
        $doctor = Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>null,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id],
            ['status'=>'active','is_primary'=>true,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        return $doctor;
    }

    private function patient(Clinic $clinic, Doctor $doctor): array
    {
        $user = $this->account('patients');
        $id = DB::table('patients')->insertGetId(['surname'=>'Тестов','name'=>'Пациент','birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'user_id'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
        $patient = Patient::query()->without('doctor')->findOrFail($id);
        $this->link($patient, $clinic, $doctor, true, true);
        return [$user, $patient];
    }

    private function link(Patient $patient, Clinic $clinic, ?Doctor $doctor, bool $active, bool $primary = false): void
    {
        DB::table('patient_clinics')->updateOrInsert(['patient_id'=>$patient->id,'clinic_id'=>$clinic->id],[
            'doctor_id'=>$doctor?->id,'is_active'=>$active,'is_primary'=>$primary,
            'attached_at'=>now()->subDays(10),'detached_at'=>$active ? null : now()->subDay(),
            'created_at'=>now()->subDays(10),'updated_at'=>now()->subDay(),
        ]);
    }

    private function snapshot(Patient $patient, Clinic $clinic): ?array
    {
        $row = DB::table('patient_clinics')->where('patient_id',$patient->id)->where('clinic_id',$clinic->id)->first();
        return $row ? (array)$row : null;
    }

    private function identity(Patient $patient): array
    {
        return (array) DB::table('patients')->where('id',$patient->id)->first();
    }

    private function denied(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected HTTP exception '.$status);
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }

    public function test_pending_request_does_not_grant_access_and_approval_preserves_other_clinic(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $original = $this->snapshot($patient,$a);
        $identity = $this->identity($patient);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending','patient_id'=>$patient->id,
            'requested_by_user_id'=>$user->id,'doctor_id'=>$doctorB->id,'decided_at'=>null]);
        $this->assertNull($this->snapshot($patient,$b));
        $this->denied(404,fn()=>app(RegisteredClinicalAccess::class)->patient(['clinicId'=>(int)$b->id,'doctor'=>$doctorB],$patient->id));
        $service->approve($adminB,$id);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'approved','decided_by_user_id'=>$adminB->id]);
        $this->assertNotNull(DB::table(Requests::TABLE)->where('id',$id)->value('decided_at'));
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id,
            'doctor_id'=>$doctorB->id,'is_active'=>true,'is_primary'=>false]);
        $this->assertSame((int)$patient->id,(int)app(RegisteredClinicalAccess::class)->patient(['clinicId'=>(int)$b->id,'doctor'=>$doctorB],$patient->id)->id);
        $this->assertSame($original,$this->snapshot($patient,$a));
        $this->assertSame($identity,$this->identity($patient));
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient->id]);
    }

    public function test_reattachment_preserves_prior_period_and_does_not_rewrite_old_appointment(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $record = new RegistryRecord(['patient_id'=>$patient->id,'doctor_id'=>$doctorB->id,'clinic_id'=>$b->id,
            'appointment_format'=>'in_person','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal(now('UTC')->subDay()->toDateString().'T09:00',$b),(int)$b->id);
        $record->save();
        $this->link($patient,$b,$doctorB,false);
        $before = $this->snapshot($patient,$b);
        $appointment = (array)DB::table('registry_records')->where('id',$record->id)->first();
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $this->assertSame($before,$this->snapshot($patient,$b));
        $service->approve($adminB,$id);
        $after = $this->snapshot($patient,$b);
        $this->assertSame($before['id'],$after['id']);
        $this->assertTrue((bool)$after['is_active']);
        $this->assertNull($after['detached_at']);
        $this->assertNotSame($before['attached_at'],$after['attached_at']);
        $history = json_decode(DB::table(Requests::TABLE)->where('id',$id)->value('previous_membership'),true,512,JSON_THROW_ON_ERROR);
        $this->assertFalse($history['is_active']);
        $this->assertSame($before['detached_at'],$history['detached_at']);
        $this->assertSame($appointment,(array)DB::table('registry_records')->where('id',$record->id)->first());
        $this->assertSame(1,DB::table('patient_clinics')->where('patient_id',$patient->id)->where('clinic_id',$b->id)->count());
    }

    public function test_change_treating_doctor_requires_patient_request_and_keeps_primary_and_attachment_date(): void
    {
        [$clinic,$admin,$old] = $this->clinic();
        $new = $this->doctor($clinic);
        [$user,$patient] = $this->patient($clinic,$old);
        $before = $this->snapshot($patient,$clinic);
        $identity = $this->identity($patient);
        $service = app(Requests::class);
        $id = $service->submit($user,$clinic->id,$new->id);
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $service->approve($admin,$id);
        $after = $this->snapshot($patient,$clinic);
        $this->assertSame((int)$new->id,(int)$after['doctor_id']);
        $this->assertTrue((bool)$after['is_primary']);
        $this->assertSame($before['attached_at'],$after['attached_at']);
        $this->assertSame($identity,$this->identity($patient));
        $this->denied(404,fn()=>app(RegisteredClinicalAccess::class)->patient(['clinicId'=>(int)$clinic->id,'doctor'=>$old],$patient->id));
        $this->denied(409,fn()=>$service->submit($user,$clinic->id,$new->id));
    }

    public function test_foreign_clinic_platform_admin_and_registrar_cannot_decide(): void
    {
        [$a,$adminA,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $platform = $this->account('admins','clinic_admin');
        $this->grant($platform,$b);
        $registrar = $this->account('registrar');
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$b->id,'user_id'=>$registrar->id,'role'=>'registrar',
            'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $this->denied(404,fn()=>$service->approve($adminA,$id));
        $this->denied(403,fn()=>$service->approve($platform,$id));
        $this->denied(403,fn()=>$service->approve($registrar,$id));
        $this->denied(403,fn()=>$service->approve($user,$id));
        DB::table('clinic_user_memberships')->where('clinic_id',$b->id)->where('user_id',$adminB->id)->update(['status'=>'suspended']);
        $this->denied(404,fn()=>$service->approve($adminB,$id));
        $this->assertNull($this->snapshot($patient,$b));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending','decided_at'=>null]);
    }

    public function test_patient_cannot_select_foreign_doctor_or_private_system_clinic(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $service = app(Requests::class);
        $this->denied(404,fn()=>$service->submit($user,$b->id,$doctorA->id));
        $this->denied(404,fn()=>$service->submit($user,0,$doctorB->id));
        $this->assertDatabaseMissing(Requests::TABLE,['patient_id'=>$patient->id]);
        $this->assertNull($this->snapshot($patient,$b));
    }

    public function test_duplicate_pending_request_is_idempotent_and_terminal_decisions_cannot_be_replayed(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        $another = $this->doctor($b);
        [$user,$patient] = $this->patient($a,$doctorA);
        [$otherUser] = $this->patient($a,$doctorA);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $this->assertSame($id,$service->submit($user,$b->id,$doctorB->id));
        $this->denied(409,fn()=>$service->submit($user,$b->id,$another->id));
        $this->denied(404,fn()=>$service->withdraw($otherUser,$id));
        $service->reject($adminB,$id);
        $this->denied(409,fn()=>$service->approve($adminB,$id));
        $second = $service->submit($user,$b->id,$another->id);
        $this->assertNotSame($id,$second);
        $service->withdraw($user,$second);
        $this->denied(409,fn()=>$service->approve($adminB,$second));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'rejected','decided_by_user_id'=>$adminB->id]);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$second,'status'=>'withdrawn','decided_by_user_id'=>$user->id]);
        $this->assertSame(2,DB::table(Requests::TABLE)->where('patient_id',$patient->id)->count());
        $this->assertNull($this->snapshot($patient,$b));
    }

    public function test_stale_request_cannot_overwrite_new_membership_state(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        // Simulate another authorized workflow establishing a different link.
        $this->link($patient,$b,null,true);
        $before = $this->snapshot($patient,$b);
        $this->denied(409,fn()=>$service->approve($adminB,$id));
        $this->assertSame($before,$this->snapshot($patient,$b));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending','decided_at'=>null]);
        $service->withdraw($user,$id);
        $id2 = $service->submit($user,$b->id,$doctorB->id);
        $service->approve($adminB,$id2);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id,'doctor_id'=>$doctorB->id]);
    }

    public function test_doctor_membership_and_active_ban_are_rechecked_at_approval(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $link = DB::table('clinic_doctors')->where('clinic_id',$b->id)->where('doctor_id',$doctorB->id);
        $link->update(['is_primary'=>false,'status'=>'suspended']);
        $this->denied(404,fn()=>$service->approve($adminB,$id));
        $link->update(['status'=>'active','is_primary'=>true]);
        $admin = $this->account('admins');
        $reason = DB::table('rules')->insertGetId(['point'=>'ATTACH-TEST','text'=>'Проверка блокировки',
            'created_at'=>now(),'updated_at'=>now()]);
        $ban = Banned::query()->forceCreate(['user_id'=>$doctorB->user_id,'admin_id'=>$admin->id,'rule_id'=>$reason,
            'from'=>now()->subHour(),'to'=>null]);
        $this->denied(403,fn()=>$service->approve($adminB,$id));
        $this->assertNull($this->snapshot($patient,$b));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending']);
        $ban->delete();
        $service->approve($adminB,$id);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'approved']);
    }

    public function test_patient_identity_and_verified_account_are_rechecked_before_approval(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,$adminB,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        $service = app(Requests::class);
        $id = $service->submit($user,$b->id,$doctorB->id);
        $user->forceFill(['email_verified_at'=>null])->save();
        $this->denied(403,fn()=>$service->approve($adminB,$id));
        $this->denied(403,fn()=>$service->submit($user,$b->id,$doctorB->id));
        $user->forceFill(['email_verified_at'=>now()])->save();
        $replacement = $this->account('patients');
        DB::table('patients')->where('id',$patient->id)->update(['user_id'=>$replacement->id]);
        $this->denied(403,fn()=>$service->approve($adminB,$id));
        $this->assertNull($this->snapshot($patient,$b));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$id,'status'=>'pending']);
    }

    public function test_pending_registration_and_missing_card_cannot_request_attachment(): void
    {
        [$a,,$doctorA] = $this->clinic();
        [$b,,$doctorB] = $this->clinic();
        [$user,$patient] = $this->patient($a,$doctorA);
        RegistrationRequest::query()->create(['user_id'=>$user->id,'request_type'=>'patient',
            'status'=>'pending','payload'=>[],'submitted_at'=>now()]);
        $service = app(Requests::class);
        $this->denied(403,fn()=>$service->submit($user,$b->id,$doctorB->id));
        $withoutCard = $this->account('patients');
        $this->denied(409,fn()=>$service->submit($withoutCard,$b->id,$doctorB->id));
        $this->assertDatabaseMissing(Requests::TABLE,['patient_id'=>$patient->id]);
    }
}
