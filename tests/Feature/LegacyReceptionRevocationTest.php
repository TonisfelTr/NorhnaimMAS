<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Doctors\ReceptionController;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyReceptionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(): array
    {
        $clinic = Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC',
            'services'=>['in_person']]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor = Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        return [$clinic, $user, $doctor];
    }

    private function fixture(): array
    {
        [$clinic, $user, $doctor] = $this->clinic();
        $patientId = DB::table('patients')->insertGetId(['surname'=>'ПроверкаОткрепления','name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        $record = $this->record($clinic, $doctor, $patientId);
        return [$clinic, $user, $doctor, $patientId, $record];
    }

    private function record(Clinic $clinic, Doctor $doctor, int $patientId): RegistryRecord
    {
        $record = new RegistryRecord(['patient_id'=>$patientId,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,
            'appointment_format'=>'in_person','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record, ClinicAppointmentTime::parseLocal(
            now('UTC')->subDay()->toDateString().'T09:00', $clinic), (int)$clinic->id);
        $record->save();
        return $record;
    }

    private function revoke(int $clinicId, int $patientId): void
    {
        $this->assertSame(1, DB::table('patient_clinics')->where('clinic_id',$clinicId)
            ->where('patient_id',$patientId)->update(['is_active'=>false,'detached_at'=>now(),'updated_at'=>now()]));
    }

    private function patients(int $clinicId, bool $debug = false)
    {
        return (new ReflectionMethod(ReceptionController::class,'receptionVisiblePatients'))
            ->invoke(app(ReceptionController::class),$clinicId,null,$debug);
    }

    private function records(int $clinicId, bool $debug = false)
    {
        return (new ReflectionMethod(ReceptionController::class,'scopeReceptionRecords'))
            ->invoke(app(ReceptionController::class),RegistryRecord::query(),$clinicId,null,$debug);
    }

    public function test_explicit_revocation_overrides_legacy_patient_and_record_scopes_even_in_debug(): void
    {
        [$clinic,$user,,$patientId,$record] = $this->fixture();
        $this->actingAs($user);
        $this->assertTrue($this->patients($clinic->id)->whereKey($patientId)->exists());
        $this->assertTrue($this->records($clinic->id)->whereKey($record->id)->exists());
        $this->revoke($clinic->id,$patientId);
        config(['app.debug'=>true]);
        $this->assertFalse($this->patients($clinic->id,true)->whereKey($patientId)->exists());
        $this->assertFalse($this->records($clinic->id,true)->whereKey($record->id)->exists());
        $this->assertDatabaseHas('patients',['id'=>$patientId,'clinic_id'=>$clinic->id]);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
    }

    public function test_revocation_does_not_remove_access_to_another_active_clinic(): void
    {
        [$a,$userA,,$patientId,$recordA] = $this->fixture();
        [$b,$userB,$doctorB] = $this->clinic();
        $recordB = $this->record($b,$doctorB,$patientId);
        $this->revoke($a->id,$patientId);
        $this->actingAs($userA);
        $this->assertFalse($this->records($a->id)->whereKey($recordA->id)->exists());
        $this->assertFalse($this->records($a->id)->whereKey($recordB->id)->exists());
        $this->actingAs($userB);
        $this->assertTrue($this->patients($b->id)->whereKey($patientId)->exists());
        $this->assertTrue($this->records($b->id)->whereKey($recordB->id)->exists());
        $this->assertDatabaseHas('patient_clinics',['clinic_id'=>$b->id,'patient_id'=>$patientId,'is_active'=>true]);
    }

    public function test_archive_search_does_not_disclose_revoked_patient(): void
    {
        [$clinic,$user,,$patientId] = $this->fixture();
        $url = route('doctors.reception.archives',['_lookup'=>'patient','q'=>'ПроверкаОткрепления']);
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonCount(1,'results');
        $this->revoke($clinic->id,$patientId);
        $this->getJson($url)->assertOk()->assertExactJson(['results'=>[]]);
    }

    public function test_direct_edit_arrival_and_cancel_are_denied_without_changing_history(): void
    {
        [$clinic,$user,,$patientId,$record] = $this->fixture();
        $this->revoke($clinic->id,$patientId);
        $before = (array)DB::table('registry_records')->where('id',$record->id)->first();
        $this->actingAs($user)->getJson(route('doctors.reception.edit',$record->id))->assertNotFound();
        $this->postJson(route('doctors.reception.arrival.confirm',$record->id))->assertNotFound();
        $this->postJson(route('doctors.reception.destroy',$record->id))->assertNotFound();
        $this->assertSame($before,(array)DB::table('registry_records')->where('id',$record->id)->first());
        $this->assertDatabaseHas('patient_clinics',['clinic_id'=>$clinic->id,'patient_id'=>$patientId,'is_active'=>false]);
    }

    public function test_missing_link_keeps_existing_legacy_scope_but_does_not_grant_foreign_scope(): void
    {
        [$a,$userA,,$patientId,$record] = $this->fixture();
        [$b,$userB] = $this->clinic();
        // Synthetic legacy fixture, not a production detachment.
        DB::table('patient_clinics')->where('clinic_id',$a->id)->where('patient_id',$patientId)->delete();
        $this->actingAs($userA);
        $this->assertTrue($this->patients($a->id)->whereKey($patientId)->exists());
        $this->assertTrue($this->records($a->id)->whereKey($record->id)->exists());
        $this->actingAs($userB);
        $this->assertFalse($this->patients($b->id)->whereKey($patientId)->exists());
        $this->assertFalse($this->records($b->id)->whereKey($record->id)->exists());
    }
}
