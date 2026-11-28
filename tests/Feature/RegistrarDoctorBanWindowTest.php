<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use App\Services\RegistrarScheduling;
use App\Support\ClinicAppointmentTime;
use App\Support\RegistrarDoctorBanWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegistrarDoctorBanWindowTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $zone = 'UTC'): array
    {
        config(['app.timezone'=>'UTC']);
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00', 'UTC'));
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>$zone,'services'=>['in_person']]);
        $actor=User::factory()->create();
        $actor->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$actor->id,'clinic_id'=>$clinic->id,
            'appointment_timezone'=>$zone,'registration_status'=>null]);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id],
            ['status'=>'active','started_at'=>null,'ended_at'=>null,'created_at'=>now(),'updated_at'=>now()]);
        return [$doctor,$clinic];
    }

    private function ban(Doctor $doctor, string $from, ?string $to): Banned
    {
        $id=DB::table('rules')->insertGetId(['point'=>'1','text'=>'Тест доступности врача',
            'created_at'=>now(),'updated_at'=>now()]);
        return Banned::query()->forceCreate(['user_id'=>$doctor->user_id,'admin_id'=>$doctor->user_id,
            'rule_id'=>$id,'from'=>$from,'to'=>$to]);
    }

    private function listed(Doctor $doctor, Clinic $clinic, string $date): bool
    {
        return app(RegistrarScheduling::class)->doctors((int)$clinic->id,$date)->whereKey($doctor->id)->exists();
    }

    private function slots(Doctor $doctor, string $date='2026-11-24', string $zone='UTC'): array
    {
        return RegistrarDoctorBanWindow::filterSlots($doctor,$date,$zone,['09:00','09:30','10:00','10:30','11:00'],30);
    }

    private function assertDenied(Doctor $doctor, string $local, string $zone='UTC'): void
    {
        try {
            RegistrarDoctorBanWindow::assertAllowed($doctor,ClinicAppointmentTime::parseLocalInTimezone($local,$zone),30);
            $this->fail('A blocked appointment interval must not be bookable.');
        } catch (ValidationException $e) {
            $this->assertSame([RegistrarDoctorBanWindow::UNAVAILABLE],$e->errors()['appointment_datetime']);
        }
    }

    public function test_expired_bans_do_not_hide_doctor_or_slots(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->ban($doctor,'2026-11-20 00:00:00','2026-11-23 07:59:59');
        $this->assertFalse(Banned::isActiveFor($doctor->user_id));
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertSame(['09:00','09:30','10:00','10:30','11:00'],$this->slots($doctor));
        RegistrarDoctorBanWindow::assertAllowed($doctor,ClinicAppointmentTime::parseLocalInTimezone('2026-11-24T09:00','UTC'),30);
    }

    public function test_current_ban_disables_booking_even_for_a_later_date_and_expiry_restores_it(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $this->ban($doctor,'2026-11-23 00:00:00','2026-11-23 08:00:00');
        $this->assertFalse($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertSame([],$this->slots($doctor));
        $this->assertDenied($doctor,'2026-11-24T09:00');
        $this->travel(1)->seconds();
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertCount(5,$this->slots($doctor));
    }

    public function test_indefinite_and_revoked_bans(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $ban=$this->ban($doctor,'2026-11-22 00:00:00',null);
        $this->assertFalse($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertDenied($doctor,'2026-11-24T09:00');
        $ban->delete();
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertCount(5,$this->slots($doctor));
        $this->assertSoftDeleted('banned',['id'=>$ban->id]);
    }

    public function test_future_full_day_ban_only_hides_affected_days(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $this->ban($doctor,'2026-11-24 00:00:00','2026-11-24 23:59:59');
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-23'));
        $this->assertFalse($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-25'));
        $this->assertDenied($doctor,'2026-11-24T09:00');
        $this->assertCount(5,$this->slots($doctor,'2026-11-25'));
    }

    public function test_future_partial_ban_respects_entire_appointment_interval_and_inclusive_end(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $this->ban($doctor,'2026-11-24 09:45:00','2026-11-24 10:30:00');
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertSame(['09:00','11:00'],$this->slots($doctor));
        foreach (['09:30','10:00','10:30'] as $clock) $this->assertDenied($doctor,'2026-11-24T'.$clock);
        // Appointment ending exactly at the beginning of a ban is allowed.
        RegistrarDoctorBanWindow::assertAllowed($doctor,ClinicAppointmentTime::parseLocalInTimezone('2026-11-24T09:15','UTC'),30);
    }

    public function test_clinic_timezone_is_converted_to_platform_ban_storage_timezone(): void
    {
        [$doctor,$clinic]=$this->fixture('Asia/Tomsk');
        $this->ban($doctor,'2026-11-24 02:45:00','2026-11-24 03:30:00');
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertSame(['09:00','11:00'],$this->slots($doctor,'2026-11-24','Asia/Tomsk'));
        $this->assertDenied($doctor,'2026-11-24T09:30','Asia/Tomsk');
    }

    public function test_another_doctors_ban_and_revoked_future_bans_do_not_affect_availability(): void
    {
        [$doctor,$clinic]=$this->fixture();
        $other=User::factory()->create();
        $otherDoctor=Doctor::factory()->create(['user_id'=>$other->id,'clinic_id'=>$clinic->id]);
        $this->ban($otherDoctor,'2026-11-22 00:00:00',null);
        $own=$this->ban($doctor,'2026-11-24 00:00:00',null);
        $this->assertFalse($this->listed($doctor,$clinic,'2026-11-24'));
        $own->delete();
        $this->assertTrue($this->listed($doctor,$clinic,'2026-11-24'));
        $this->assertCount(5,$this->slots($doctor));
        $this->assertTrue(Banned::isActiveFor($otherDoctor->user_id));
    }
}
