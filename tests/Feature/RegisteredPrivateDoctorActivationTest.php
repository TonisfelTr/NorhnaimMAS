<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\PrivatePracticeRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegisteredPrivateDoctorActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('clinics')->updateOrInsert(['id'=>0], [
            'name'=>'Частная практика','address'=>'Системный контекст','clinic_type'=>'outpatient',
            'registration_status'=>'active','system_code'=>'private_practice','medical_organization_id'=>null,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        Notification::fake();
    }

    private function platform(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admins','web'));
        return $user;
    }

    private function application(int $index=0, array $overrides=[]): array
    {
        $user = User::factory()->create();
        $ids = [
            ['11223344595','123456789047','326770000000016'],
            ['11223344696','223456789000','326770000000027'],
            ['11223344797','323456789074','326770000000038'],
        ][$index];
        $fields = array_replace([
            'surname'=>'Тестов','name'=>'Доктор','phone'=>'+70000000000','profession'=>'Психиатрия',
            'birth_at'=>'1990-01-01','snils'=>$ids[0],'accreditation_number'=>'TEST-'.$index,
            'accreditation_valid_until'=>today()->addYear()->toDateString(),
            'inn'=>$ids[1],'ogrn'=>$ids[2],'license_number'=>'TEST-LICENSE-'.$index,
            'practice_address'=>'Тестовый адрес приёма','practice_timezone'=>'Asia/Tomsk',
            'license_valid_until'=>today()->addYear()->toDateString(),
        ],$overrides);
        $a = RegistrationRequest::query()->create([
            'user_id'=>$user->id,'clinic_id'=>null,'request_type'=>'private_doctor','status'=>'manual_review',
            'payload'=>['private'=>Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR))],'submitted_at'=>now(),
        ]);
        return [$user,$a];
    }

    private function approve(User $actor, RegistrationRequest $a, ?string $version = null)
    {
        return $this->actingAs($actor)->post(route('registration.review.decide',$a->id),[
            'decision'=>'confirm','checked'=>'1','review_version'=>$version ?? PrivatePracticeRegistration::reviewVersion($a),
        ]);
    }

    private function week(string $start='09:00',string $end='17:00'): array
    {
        $days=[];
        for ($d=1;$d<=7;$d++) $days[$d]=['enabled'=>$d<=5?'1':'0','start'=>$start,'end'=>$end];
        return $days;
    }

    public function test_only_platform_can_activate_private_doctor_and_creates_no_real_clinic(): void
    {
        [$user,$a] = $this->application();
        $clinic=Clinic::query()->create(['name'=>'Клиника','address'=>'Адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
        $admin=User::factory()->create();
        $admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->approve($admin,$a)->assertForbidden();
        $this->actingAs($user)->getJson(route('registration.private.index'))->assertForbidden();
        $clinicCount=DB::table('clinics')->count();
        $this->approve($this->platform(),$a)->assertRedirect()->assertSessionHasNoErrors();
        $a->refresh(); $user->refresh();
        $this->assertSame('approved',$a->status);
        $this->assertNull($a->clinic_id);
        $this->assertNotNull($user->doctor);
        $this->assertNull($user->doctor->clinic_id);
        $this->assertTrue($user->hasRole('doctors'));
        $this->assertFalse($user->hasRole('clinic_admin'));
        $this->assertSame($clinicCount,DB::table('clinics')->count());
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>0,'doctor_id'=>$user->doctor->id,'status'=>'active']);
        $this->assertDatabaseHas('medical_organizations',['id'=>$a->payload['activation']['medical_organization_id'],'organization_type'=>'individual_entrepreneur','status'=>'active']);
        $this->assertDatabaseHas('medical_organization_licenses',['id'=>$a->payload['activation']['license_id'],'status'=>'active','verification_source'=>'manual']);
        $this->assertDatabaseHas('organization_memberships',['medical_organization_id'=>$a->payload['activation']['medical_organization_id'],'user_id'=>$user->id,'role'=>'owner','status'=>'active']);
        $this->assertFalse(Doctor::query()->legacyDirectory()->whereKey($user->doctor->id)->exists());
        $this->actingAs($user)->get(route('registration.private.index'))->assertOk()->assertSee('Моё расписание');
        $this->get(route('doctors.main'))->assertRedirect(route('registration.private.index'));
        $this->getJson('/api/patients')->assertForbidden();
        $this->getJson(route('registration.doctor.index'))->assertForbidden();
    }

    public function test_incomplete_details_and_stale_review_do_not_activate_profile(): void
    {
        [$user,$a]=$this->application(0,['practice_address'=>null]);
        $platform=$this->platform();
        $oldVersion=PrivatePracticeRegistration::reviewVersion($a);
        $this->approve($platform,$a)->assertSessionHasErrors('practice_address');
        $this->assertSame('manual_review',$a->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
        $this->actingAs($user)->post(route('registration.private.details'),[
            'inn'=>'123456789047','ogrn'=>'326770000000016','license_number'=>'TEST-LICENSE-0',
            'practice_address'=>'Новый тестовый адрес','practice_timezone'=>'Asia/Tomsk',
        ])->assertRedirect(route('registration.status'))->assertSessionHasNoErrors();
        $this->approve($platform,$a->fresh(),$oldVersion)->assertSessionHasErrors('checked');
        $this->assertFalse($user->fresh()->hasRole('doctors'));
        $this->approve($platform,$a->fresh())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$a->fresh()->status);
    }

    public function test_duplicate_ip_cannot_be_claimed_by_another_doctor(): void
    {
        $platform=$this->platform();
        [$first,$a]=$this->application();
        $this->approve($platform,$a)->assertRedirect()->assertSessionHasNoErrors();
        [$second,$b]=$this->application(1,['inn'=>'123456789047']);
        $this->approve($platform,$b)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$b->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$second->id]);
        $this->assertFalse($second->fresh()->hasRole('doctors'));
    }

    public function test_own_schedule_patients_and_appointments_are_isolated(): void
    {
        $platform=$this->platform();
        [$first,$a]=$this->application(); [$second,$b]=$this->application(1);
        $this->approve($platform,$a)->assertRedirect()->assertSessionHasNoErrors();
        $this->approve($platform,$b)->assertRedirect()->assertSessionHasNoErrors();
        $first->refresh(); $second->refresh();
        foreach ([[$first,'СвойПациент'],[$second,'ЧужойПациент']] as [$user,$surname]) {
            $patientId=DB::table('patients')->insertGetId(['surname'=>$surname,'name'=>'Тест','birth_at'=>'1990-01-01','clinic_id'=>0,'doctor_id'=>$user->doctor->id,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('patient_clinics')->insert(['patient_id'=>$patientId,'clinic_id'=>0,'doctor_id'=>$user->doctor->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('private_practice_patients')->insert(['patient_id'=>$patientId,'doctor_id'=>$user->doctor->id,'is_active'=>true,'source'=>'legacy','created_at'=>now(),'updated_at'=>now()]);
            DB::table('registry_records')->insert(['patient_id'=>$patientId,'clinic_id'=>0,'doctor_id'=>$user->doctor->id,'for_datetime'=>now()->addDay(),'appointment_starts_at_utc'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $this->actingAs($second)->put(route('registration.private.schedule'),['days'=>$this->week('10:00','14:00')])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($first)->put(route('registration.private.schedule'),['days'=>$this->week(),'doctor_id'=>$second->doctor->id,'clinic_id'=>999])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_work_schedules',['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$first->doctor->id,'day_number'=>1,'start_time'=>'09:00:00']);
        $this->assertDatabaseHas('employee_work_schedules',['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$second->doctor->id,'day_number'=>1,'start_time'=>'10:00:00']);
        $this->assertSame(14,DB::table('employee_work_schedules')->where('clinic_id',0)->where('employee_type','doctor')->whereIn('employee_id',[$first->doctor->id,$second->doctor->id])->count());
        $this->get(route('registration.private.index',['doctor_id'=>$second->doctor->id]))->assertOk()->assertSee('СвойПациент')->assertDontSee('ЧужойПациент');
        $this->put(route('registration.private.schedule'),['days'=>$this->week('18:00','09:00')])->assertSessionHasErrors('days.1.start');
    }

    public function test_suspended_license_or_membership_and_expired_accreditation_deny_access(): void
    {
        [$user,$a]=$this->application();
        $this->approve($this->platform(),$a)->assertRedirect()->assertSessionHasNoErrors();
        $user->refresh(); $a->refresh();
        $licenseId=$a->payload['activation']['license_id'];
        $this->actingAs($user)->get(route('registration.private.index'))->assertOk();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'suspended']);
        $this->getJson(route('registration.private.index'))->assertForbidden();
        $this->putJson(route('registration.private.schedule'),['days'=>$this->week()])->assertForbidden();
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['status'=>'active']);
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$user->doctor->id)->update(['status'=>'suspended','is_primary'=>false]);
        $this->getJson(route('registration.private.index'))->assertForbidden();
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$user->doctor->id)->update(['status'=>'active','is_primary'=>true]);
        DB::table('doctors')->where('id',$user->doctor->id)->update(['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $this->getJson(route('registration.private.index'))->assertForbidden();
    }

    private function bookingDoctor(int $index = 0, bool $publish = true): User
    {
        [$user,$application]=$this->application($index);
        $this->approve($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $user->refresh();
        $days=$this->week('09:00','17:00');
        foreach ($days as &$day) $day['enabled']='1';
        unset($day);
        $this->actingAs($user)->put(route('registration.private.schedule'),['days'=>$days])->assertRedirect()->assertSessionHasNoErrors();
        if ($publish) {
            $this->put(route('registration.private.booking-settings'),['enabled'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        }
        return $user->refresh();
    }

    private function bookingPatient(Doctor $doctor, string $surname='ПациентЗаписи'): array
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('patients','web'));
        $id=DB::table('patients')->insertGetId(['user_id'=>$user->id,'surname'=>$surname,'name'=>'Тест','birth_at'=>'1990-01-01',
            'clinic_id'=>0,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        return [$user,$id];
    }

    private function bookingPayload(string $clock='09:00'): array
    {
        return ['appointment_datetime'=>now('Asia/Tomsk')->addDay()->toDateString().'T'.$clock,'accept_attachment'=>'1'];
    }

    public function test_private_booking_attaches_one_patient_to_multiple_doctors_without_changing_legacy_pointers(): void
    {
        $one=$this->bookingDoctor(); $two=$this->bookingDoctor(1);
        [$patient,$id]=$this->bookingPatient($one->doctor);
        $legacyBefore=DB::table('patient_clinics')->where('patient_id',$id)->count();
        $this->actingAs($patient)->get(route('patients.private-booking.show',['doctor'=>$one->doctor->id,'date'=>now('Asia/Tomsk')->addDay()->toDateString()]))
            ->assertOk()->assertSee('09:00');
        $this->post(route('patients.private-booking.store',$one->doctor->id),$this->bookingPayload())->assertRedirect(route('patients.private-booking.index'))->assertSessionHasNoErrors();
        $this->post(route('patients.private-booking.store',$two->doctor->id),$this->bookingPayload('14:00'))->assertRedirect(route('patients.private-booking.index'))->assertSessionHasNoErrors();
        $this->assertSame(2,DB::table('private_practice_patients')->where('patient_id',$id)->where('is_active',true)->count());
        $this->assertSame($legacyBefore,DB::table('patient_clinics')->where('patient_id',$id)->count());
        $this->assertDatabaseHas('patients',['id'=>$id,'doctor_id'=>$one->doctor->id,'clinic_id'=>0]);
        $this->assertDatabaseHas('registry_records',['patient_id'=>$id,'doctor_id'=>$one->doctor->id,'clinic_id'=>0,'private_online_booking'=>true,'appointment_timezone'=>'Asia/Tomsk']);
        $this->assertDatabaseHas('registry_records',['patient_id'=>$id,'doctor_id'=>$two->doctor->id,'clinic_id'=>0,'private_online_booking'=>true]);
        $this->assertSame(2,DB::table('registry_records')->where('patient_id',$id)->count());
        $this->actingAs($one)->get(route('registration.private.index'))->assertOk()->assertSee('ПациентЗаписи')->assertSee('09:00')->assertDontSee(now('Asia/Tomsk')->addDay()->format('d.m.Y').' 14:00');
        $this->actingAs($two)->get(route('registration.private.index'))->assertOk()->assertSee('ПациентЗаписи')->assertSee('14:00')->assertDontSee(now('Asia/Tomsk')->addDay()->format('d.m.Y').' 09:00');
    }

    public function test_private_booking_is_opt_in_and_rechecks_live_license(): void
    {
        $doctor=$this->bookingDoctor(0,false);
        [$patient,$id]=$this->bookingPatient($doctor->doctor);
        $this->assertDatabaseHas('doctors',['id'=>$doctor->doctor->id,'private_booking_enabled'=>false]);
        $this->actingAs($patient)->getJson(route('patients.private-booking.show',$doctor->doctor->id))->assertNotFound();
        $this->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertNotFound();
        $this->actingAs($doctor)->put(route('registration.private.booking-settings'),['enabled'=>'1'])->assertRedirect();
        $this->actingAs($patient)->get(route('patients.private-booking.index'))->assertOk()->assertSee('Тестов');
        $application=RegistrationRequest::where('user_id',$doctor->id)->firstOrFail();
        DB::table('medical_organization_licenses')->where('id',$application->payload['activation']['license_id'])->update(['status'=>'suspended']);
        $this->get(route('patients.private-booking.index'))->assertOk()->assertDontSee('Тестов');
        $this->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertNotFound();
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$id]);
    }

    public function test_private_booking_uses_only_own_verified_patient_and_explicit_consent(): void
    {
        $doctor=$this->bookingDoctor();
        [$patient,$id]=$this->bookingPatient($doctor->doctor);
        $other=User::factory()->create(); $other->assignRole(Role::findOrCreate('patients','web'));
        $this->actingAs($other)->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload()+['patient_id'=>$id])->assertForbidden();
        $this->actingAs($patient)->postJson(route('patients.private-booking.store',$doctor->doctor->id),['appointment_datetime'=>$this->bookingPayload()['appointment_datetime']])->assertUnprocessable()->assertJsonValidationErrors('accept_attachment');
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$id]);
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$id,'private_online_booking'=>true]);
        $this->actingAs($doctor)->getJson(route('patients.private-booking.index'))->assertForbidden();
    }

    public function test_private_booking_rejects_conflicts_and_cancellation_is_patient_scoped(): void
    {
        $doctor=$this->bookingDoctor();
        [$first,$firstId]=$this->bookingPatient($doctor->doctor,'ПервыйПациент');
        [$second,$secondId]=$this->bookingPatient($doctor->doctor,'ВторойПациент');
        $this->actingAs($first)->post(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $record=DB::table('registry_records')->where('patient_id',$firstId)->first();
        $this->actingAs($second)->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$secondId]);
        $this->deleteJson(route('patients.private-booking.cancel',$record->id))->assertNotFound();
        $this->actingAs($first)->delete(route('patients.private-booking.cancel',$record->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        $this->actingAs($second)->post(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('private_practice_patients',['patient_id'=>$secondId,'doctor_id'=>$doctor->doctor->id,'is_active'=>true]);
    }

    public function test_private_booking_respects_monthly_limit_and_does_not_allow_visit_after_license_expiry(): void
    {
        // Set the clock before activation so membership dates remain valid.
        $this->travelTo(now('Asia/Tomsk')->addMonthNoOverflow()->startOfMonth()->addDays(9)->setTime(8,0));
        try {
            $doctor=$this->bookingDoctor();
            [$patient,$id]=$this->bookingPatient($doctor->doctor);
            $date=now('Asia/Tomsk')->addDay()->toDateString();
            for ($i=0;$i<4;$i++) {
                $instant=now('Asia/Tomsk')->addDays(3+$i)->setTime(10,0);
                DB::table('registry_records')->insert(['patient_id'=>$id,'doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,
                    'for_datetime'=>$instant,'appointment_starts_at_utc'=>$instant,'appointment_timezone'=>'Asia/Tomsk','created_at'=>now(),'updated_at'=>now()]);
            }
            $this->actingAs($patient)->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->bookingPayload())->assertUnprocessable();
            DB::table('registry_records')->where('patient_id',$id)->delete();
            $application=RegistrationRequest::where('user_id',$doctor->id)->firstOrFail();
            DB::table('medical_organization_licenses')->where('id',$application->payload['activation']['license_id'])->update(['valid_until'=>today()->toDateString()]);
            $this->postJson(route('patients.private-booking.store',$doctor->doctor->id),['appointment_datetime'=>$date.'T09:00','accept_attachment'=>'1'])->assertUnprocessable();
            $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$id]);
        } finally { $this->travelBack(); }
    }

    private function enableRemotePilot(User $doctor): void
    {
        config(['private_telemedicine.booking_enabled'=>true]);
        $this->actingAs($this->platform())->post(route('registration.review.private-telemedicine.decide',$doctor->doctor->id),$this->permissionInput($doctor))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($doctor)->put(route('registration.private.booking-settings'),['enabled'=>'1','telemedicine_enabled'=>'1'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function privateCompletedVisit(User $doctor,int $patientId,array $changes=[]): int
    {
        DB::table('private_practice_patients')->updateOrInsert(['patient_id'=>$patientId,'doctor_id'=>$doctor->doctor->id],
            ['is_active'=>true,'source'=>'legacy','created_at'=>now(),'updated_at'=>now()]);
        $start=now('UTC')->subDays(2);
        $id=DB::table('registry_records')->insertGetId(['patient_id'=>$patientId,'doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,
            'appointment_format'=>'in_person','for_datetime'=>$start->format('Y-m-d H:i:sP'),
            'appointment_starts_at_utc'=>$start->format('Y-m-d H:i:sP'),'appointment_timezone'=>'Asia/Tomsk','created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_encounters')->insert(array_replace(['registry_record_id'=>$id,'attendance_status'=>'present',
            'consultation_status'=>'completed','visit_type'=>'initial','conclusion'=>'Тестовый протокол',
            'created_by_user_id'=>$doctor->id,'updated_by_user_id'=>$doctor->id,'completed_at'=>now()->subDay(),
            'created_at'=>now(),'updated_at'=>now()],$changes));
        return $id;
    }

    private function remoteBookingPayload(string $clock='09:00'): array
    {
        return $this->bookingPayload($clock)+['appointment_format'=>'telemedicine','accept_telemedicine'=>'1'];
    }

    public function test_remote_booking_pilot_is_disabled_and_permission_cannot_be_self_granted(): void
    {
        $doctor=$this->bookingDoctor(); [$patient,$id]=$this->bookingPatient($doctor->doctor);
        $this->privateCompletedVisit($doctor,$id);
        config(['private_telemedicine.booking_enabled'=>false]);
        $this->actingAs($doctor)->putJson(route('registration.private.booking-settings'),['enabled'=>true,'telemedicine_enabled'=>true])->assertForbidden();
        config(['private_telemedicine.booking_enabled'=>true]);
        $this->putJson(route('registration.private.booking-settings'),['enabled'=>true,'telemedicine_enabled'=>true])->assertForbidden();
        $this->assertDatabaseHas('doctors',['id'=>$doctor->doctor->id,'private_telemedicine_booking_enabled'=>false]);
        $this->actingAs($patient)->postJson(route('patients.private-booking.store',$doctor->doctor->id),$this->remoteBookingPayload())->assertUnprocessable();
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$id,'appointment_format'=>'telemedicine']);
    }

    public function test_remote_booking_requires_completed_own_visit_and_explicit_confirmation(): void
    {
        $doctor=$this->bookingDoctor(); $other=$this->bookingDoctor(1); $this->enableRemotePilot($doctor);
        [$patient,$id]=$this->bookingPatient($doctor->doctor);
        $this->privateCompletedVisit($other,$id);
        $url=route('patients.private-booking.store',$doctor->doctor->id);
        $this->actingAs($patient)->postJson($url,$this->remoteBookingPayload())->assertUnprocessable();
        $r=$this->privateCompletedVisit($doctor,$id,['consultation_status'=>'not_held']);
        $this->postJson($url,$this->remoteBookingPayload())->assertUnprocessable();
        DB::table('medical_encounters')->where('registry_record_id',$r)->update(['consultation_status'=>'completed']);
        $p=$this->remoteBookingPayload();unset($p['accept_telemedicine']);
        $this->postJson($url,$p)->assertUnprocessable()->assertJsonValidationErrors('accept_telemedicine');
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$id,'appointment_format'=>'telemedicine']);
        $this->get(route('patients.private-booking.show',['doctor'=>$doctor->doctor->id,'appointment_format'=>'telemedicine','date'=>now('Asia/Tomsk')->addDay()->toDateString()]))
            ->assertOk()->assertSee('Видеосвязь и дистанционный протокол ещё не подключены');
        $this->post($url,$this->remoteBookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('registry_records',['patient_id'=>$id,'doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,'appointment_format'=>'telemedicine','private_online_booking'=>true]);
    }

    public function test_remote_booking_reserves_same_slots_and_can_only_be_cancelled_by_own_patient(): void
    {
        $doctor=$this->bookingDoctor(); $this->enableRemotePilot($doctor);
        [$one,$oneId]=$this->bookingPatient($doctor->doctor); [$two,$twoId]=$this->bookingPatient($doctor->doctor,'ДругойПациент');
        $this->privateCompletedVisit($doctor,$oneId);$this->privateCompletedVisit($doctor,$twoId);
        $url=route('patients.private-booking.store',$doctor->doctor->id);
        $this->actingAs($one)->post($url,$this->remoteBookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $record=DB::table('registry_records')->where('patient_id',$oneId)->where('appointment_format','telemedicine')->first();
        $this->assertNotNull($record);
        $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,'actor_user_id'=>$one->id,'action'=>'created']);
        $this->actingAs($two)->postJson($url,$this->bookingPayload())->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->deleteJson(route('patients.private-booking.cancel',$record->id))->assertNotFound();
        $this->actingAs($one)->get(route('patients.private-booking.index'))->assertOk()->assertSee('дистанционная запись (пилот, без подключения)');
        $this->delete(route('patients.private-booking.cancel',$record->id))->assertRedirect();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,'actor_user_id'=>$one->id,'action'=>'cancelled']);
        $this->actingAs($two)->post($url,$this->bookingPayload())->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_remote_booking_rechecks_permission_attachment_and_publication(): void
    {
        $doctor=$this->bookingDoctor();$this->enableRemotePilot($doctor);
        [$patient,$id]=$this->bookingPatient($doctor->doctor);$this->privateCompletedVisit($doctor,$id);
        $url=route('patients.private-booking.store',$doctor->doctor->id);
        $this->actingAs($patient);
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->doctor->id)->update(['ready_for_telemedicine'=>false]);
        $this->postJson($url,$this->remoteBookingPayload())->assertUnprocessable();
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->doctor->id)->update(['ready_for_telemedicine'=>true]);
        DB::table('private_practice_patients')->where('doctor_id',$doctor->doctor->id)->where('patient_id',$id)->update(['is_active'=>false]);
        $this->postJson($url,$this->remoteBookingPayload())->assertUnprocessable();
        DB::table('private_practice_patients')->where('doctor_id',$doctor->doctor->id)->where('patient_id',$id)->update(['is_active'=>true]);
        $this->actingAs($doctor)->put(route('registration.private.booking-settings'),['enabled'=>true,'telemedicine_enabled'=>false])->assertRedirect();
        $this->actingAs($patient)->postJson($url,$this->remoteBookingPayload())->assertUnprocessable();
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$id,'appointment_format'=>'telemedicine']);
    }

    public function test_remote_pilot_rows_are_excluded_from_legacy_provider_scope(): void
    {
        $doctor=$this->bookingDoctor();$this->enableRemotePilot($doctor);
        [$patient,$id]=$this->bookingPatient($doctor->doctor);$visit=$this->privateCompletedVisit($doctor,$id);
        $this->actingAs($patient)->post(route('patients.private-booking.store',$doctor->doctor->id),$this->remoteBookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $query=\App\Models\RegistryRecord::query()->where('patient_id',$id);
        $this->assertSame([$visit],\App\Services\PrivatePracticeBooking::excludePilotRecords($query)->pluck('id')->map(fn($id)=>(int)$id)->all());
    }

    private function videoFixture(): array
    {
        $doctor=$this->bookingDoctor(); $this->enableRemotePilot($doctor);
        [$patient,$patientId]=$this->bookingPatient($doctor->doctor);
        $this->privateCompletedVisit($doctor,$patientId);
        config([
            'private_telemedicine.video_enabled'=>true,
            'private_telemedicine.webrtc_gate_verified'=>true,
            'clinic_telemedicine.webrtc_url'=>'https://video.example.test/call',
            'clinic_telemedicine.signaling_secret'=>str_repeat('a',64),
            'medical_visit_audit.secret'=>str_repeat('b',48),
        ]);
        \Illuminate\Support\Facades\Cache::put('telemedicine_audit:signaling_heartbeat',time(),600);
        $start=now('UTC')->addMinutes(5)->format('Y-m-d H:i:sP');
        $record=DB::table('registry_records')->insertGetId(['patient_id'=>$patientId,'doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,
            'appointment_format'=>'telemedicine','private_online_booking'=>true,'appointment'=>false,
            'for_datetime'=>$start,'appointment_starts_at_utc'=>$start,'appointment_timezone'=>'Asia/Tomsk',
            'appointment_duration_minutes'=>30,'created_at'=>now(),'updated_at'=>now()]);
        return [$doctor,$patient,$record,$patientId];
    }

    private function privateGate(int $record, ?string $room, ?int $start, bool $signed=true)
    {
        $data=['audience'=>'telemedicine-journal-v1','registry_record_id'=>$record,'room'=>$room,'appointment_start'=>$start];
        $stamp=(string)time();
        $signature=hash_hmac('sha256','telemedicine-journal-v1'."\n".$stamp.'.'.json_encode($data),config('medical_visit_audit.secret'));
        // Real signaling calls are unauthenticated except for the bridge HMAC.
        $this->app['auth']->guard('web')->logout();
        return $this->postJson(route('internal.telemedicine.journal.authorize'),$data,[
            'X-Telemedicine-Timestamp'=>$stamp,'X-Telemedicine-Signature'=>$signed?$signature:str_repeat('0',64),
        ]);
    }

    public function test_private_video_disabled_unverified_bridge_or_missing_heartbeat_fails_closed(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $url=route('registration.private.video.prepare',$record);
        config(['private_telemedicine.video_enabled'=>false]);
        $this->actingAs($doctor)->postJson($url)->assertStatus(503);
        config(['private_telemedicine.video_enabled'=>true,'private_telemedicine.webrtc_gate_verified'=>false]);
        $this->postJson($url)->assertStatus(503);
        config(['private_telemedicine.webrtc_gate_verified'=>true]);
        \Illuminate\Support\Facades\Cache::forget('telemedicine_audit:signaling_heartbeat');
        $this->postJson($url)->assertStatus(503);
        $this->privateGate($record,'private_'.str_repeat('1',48),time())->assertOk()->assertJsonPath('allowed',false);
        $this->assertDatabaseCount('private_telemedicine_sessions',0);
    }

    public function test_private_video_get_is_read_only_prepare_is_idempotent_and_each_role_gets_signed_token(): void
    {
        [$doctor,$patient,$record,$patientId]=$this->videoFixture();
        $this->actingAs($doctor)->get(route('registration.private.video.show',$record))->assertOk()->assertSee('Подготовить видеосеанс');
        $this->actingAs($patient)->get(route('patients.private-booking.video.show',$record))->assertOk()->assertSee('Врач ещё не подготовил видеосеанс');
        $this->postJson(route('patients.private-booking.video.join',$record))->assertStatus(409);
        $this->assertDatabaseCount('private_telemedicine_sessions',0);
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $this->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $this->assertDatabaseCount('private_telemedicine_sessions',1);
        $this->assertDatabaseHas('telemedicine_room_bindings',['room_id'=>$session->room_id,'registry_record_id'=>$record,'patient_id'=>$patientId]);
        foreach ([[$doctor,'doctor','registration.private.video.join'],[$patient,'patient','patients.private-booking.video.join']] as [$actor,$role,$route]) {
            $response=$this->actingAs($actor)->post(route($route,$record),['role'=>$role==='doctor'?'patient':'doctor'])->assertStatus(303);
            $url=$response->headers->get('Location');
            $this->assertStringStartsWith('https://video.example.test/call#token=',$url);
            $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
            [$encoded,$signature]=explode('.',substr($url,strpos($url,'#token=')+7));
            $this->assertSame(hash_hmac('sha256',$encoded,hex2bin(str_repeat('a',64)),true),base64_decode(strtr($signature,'-_','+/'),true));
            $claims=json_decode(base64_decode(strtr($encoded,'-_','+/'),true),true,512,JSON_THROW_ON_ERROR);
            $this->assertSame($role,$claims['role']);
            $this->assertSame($session->room_id,$claims['room']);
            $this->assertSame($record,$claims['registry_record_id']);
            $this->assertSame((int)$session->appointment_start_epoch,$claims['appointment_start']);
            $this->assertArrayNotHasKey('patient_id',$claims);
            $this->assertLessThanOrEqual((int)$session->appointment_start_epoch+45*60,$claims['exp']);
        }
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$record,'event_type'=>'provider_opened','participant_role'=>'doctor','actor_user_id'=>$doctor->id]);
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$record,'event_type'=>'provider_opened','participant_role'=>'patient','actor_user_id'=>$patient->id]);
    }

    public function test_private_video_isolated_from_other_doctors_patients_and_legacy_invitation(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $otherDoctor=$this->bookingDoctor(1); [$otherPatient]=$this->bookingPatient($doctor->doctor);
        $this->actingAs($otherDoctor)->getJson(route('registration.private.video.show',$record))->assertNotFound();
        $this->postJson(route('registration.private.video.prepare',$record))->assertNotFound();
        $this->actingAs($otherPatient)->getJson(route('patients.private-booking.video.show',$record))->assertNotFound();
        $this->postJson(route('patients.private-booking.video.join',$record))->assertNotFound();
        $this->actingAs($patient)->postJson(route('registration.private.video.prepare',$record))->assertForbidden();
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $this->assertDatabaseMissing('telemedicine_provider_sessions',['registry_record_id'=>$record]);
        $this->actingAs($this->platform())->postJson(route('registration.private.video.prepare',$record))->assertForbidden();
    }

    public function test_private_gate_denies_unprepared_wrong_room_wrong_start_and_unsigned_calls(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $start=\App\Support\ClinicAppointmentTime::startInstant(\App\Models\RegistryRecord::findOrFail($record))->getTimestamp();
        $this->privateGate($record,'private_'.str_repeat('0',48),$start)->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $this->privateGate($record,$session->room_id,$start,false)->assertUnauthorized();
        $this->privateGate($record,null,$start)->assertOk()->assertJsonPath('allowed',false);
        $this->privateGate($record,$session->room_id,$start+60)->assertOk()->assertJsonPath('allowed',false);
        $this->privateGate($record,'private_'.str_repeat('2',48),$start)->assertOk()->assertJsonPath('allowed',false);
        $this->privateGate($record,$session->room_id,$start)->assertOk()->assertJsonPath('allowed',true);
    }

    public function test_private_gate_rechecks_permission_attachment_license_and_patient_account(): void
    {
        [$doctor,$patient,$record,$patientId]=$this->videoFixture();
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $gate=fn()=>$this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk();
        $gate()->assertJsonPath('allowed',true);
        $membership=DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$doctor->doctor->id);
        $membership->update(['ready_for_telemedicine'=>false]); $gate()->assertJsonPath('allowed',false);
        $membership->update(['ready_for_telemedicine'=>true]);
        $attachment=DB::table('private_practice_patients')->where('patient_id',$patientId)->where('doctor_id',$doctor->doctor->id);
        $attachment->update(['is_active'=>false]);$gate()->assertJsonPath('allowed',false);
        $attachment->update(['is_active'=>true]);
        $license=DB::table('medical_organization_licenses')->where('id',$session->license_id);
        $valid=$license->value('valid_until');$license->update(['valid_until'=>today()->subDay()->toDateString()]);$gate()->assertJsonPath('allowed',false);
        $license->update(['valid_until'=>$valid]);
        $patient->forceFill(['email_verified_at'=>null])->save();$gate()->assertJsonPath('allowed',false);
        $this->assertDatabaseCount('private_telemedicine_sessions',1);
    }

    public function test_private_video_closes_when_rescheduled_cancelled_or_visit_confirmed(): void
    {
        [$doctor,$patient,$record,$patientId]=$this->videoFixture();
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $row=DB::table('registry_records')->where('id',$record);$old=$row->value('appointment_starts_at_utc');
        $row->update(['appointment_starts_at_utc'=>now('UTC')->addMinutes(10)->format('Y-m-d H:i:sP')]);
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($doctor)->postJson(route('registration.private.video.join',$record))->assertStatus(409);
        $row->update(['appointment_starts_at_utc'=>$old]);
        DB::table('medical_visit_confirmations')->insert(['registry_record_id'=>$record,'patient_id'=>$patientId,'doctor_id'=>$doctor->doctor->id,
            'outcome'=>'not_held','confirmed_by_user_id'=>$doctor->id,'confirmed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',false);
        DB::table('medical_visit_confirmations')->where('registry_record_id',$record)->delete();
        $this->actingAs($patient)->delete(route('patients.private-booking.cancel',$record))->assertRedirect();
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',false);
        $this->assertDatabaseCount('private_telemedicine_sessions',1);
    }

    public function test_private_signaling_events_require_existing_room_and_do_not_confirm_medical_visit(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $this->app['auth']->guard('web')->logout();
        $event=function (string $room,string $uid) use ($record) {
            $data=['event_id'=>$uid,'event'=>'participant_joined','role'=>'patient','registry_record_id'=>$record,'room_id'=>$room];
            $stamp=(string)time();
            $signature=hash_hmac('sha256',$stamp.'.'.json_encode($data),config('medical_visit_audit.secret'));
            return $this->postJson(route('internal.telemedicine.audit.events'),$data,['X-Telemedicine-Timestamp'=>$stamp,'X-Telemedicine-Signature'=>$signature]);
        };
        $event('private_'.str_repeat('3',48),'private-test-wrong')->assertStatus(403);
        $event($session->room_id,'private-test-valid')->assertCreated();
        $event($session->room_id,'private-test-valid')->assertOk()->assertJsonPath('duplicate',true);
        $this->assertDatabaseMissing('medical_visit_confirmations',['registry_record_id'=>$record]);
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$record]);
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$record,'event_uid'=>'private-test-valid']);
        $this->assertDatabaseMissing('medical_visit_events',['registry_record_id'=>$record,'event_uid'=>'private-test-wrong']);
    }

    private function protocolFixture(): array
    {
        [$doctor,$patient,$record,$patientId]=$this->videoFixture();
        config(['private_telemedicine.protocol_enabled'=>true]);
        $start=now('UTC')->subMinutes(2)->format('Y-m-d H:i:sP');
        DB::table('registry_records')->where('id',$record)->update(['for_datetime'=>$start,'appointment_starts_at_utc'=>$start]);
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        return [$doctor,$patient,$record,$patientId,$session];
    }

    private function protocolPayload(): array
    {
        return ['outcome'=>'completed','attested'=>'1','identity_confirmed'=>'1','consent_confirmed'=>'1',
            'complaints'=>'Синтетические жалобы','consultation_summary'=>'Синтетический протокол','recommendations'=>'Тестовая рекомендация'];
    }

    public function test_private_protocol_requires_enabled_prepared_started_session_and_owner(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $url=route('registration.private.protocol.store',$record);
        $show=route('registration.private.protocol.show',$record);
        $this->actingAs($doctor)->get($show)->assertStatus(503);
        config(['private_telemedicine.protocol_enabled'=>true]);
        $this->get($show)->assertStatus(409);
        $this->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $this->postJson($url,$this->protocolPayload())->assertStatus(409);
        $this->actingAs($patient)->postJson($url,$this->protocolPayload())->assertForbidden();
        $other=$this->bookingDoctor(1);
        $this->actingAs($other)->get($show)->assertNotFound();
        $this->postJson($url,$this->protocolPayload())->assertNotFound();
        $this->assertDatabaseCount('private_telemedicine_protocols',0);
    }

    public function test_private_protocol_is_encrypted_bound_to_session_and_closes_new_connections(): void
    {
        [$doctor,$patient,$record,$patientId,$session]=$this->protocolFixture();
        $show=route('registration.private.protocol.show',$record);
        $store=route('registration.private.protocol.store',$record);
        $this->get($show)->assertOk()->assertSee('Зафиксировать протокол');
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',true);
        $this->actingAs($doctor)->post($store,$this->protocolPayload()+['doctor_id'=>987654,'patient_id'=>987654])->assertStatus(303);
        $row=DB::table('private_telemedicine_protocols')->where('registry_record_id',$record)->first();
        $this->assertNotNull($row);
        $this->assertSame((int)$session->id,(int)$row->private_telemedicine_session_id);
        $this->assertSame((int)$doctor->id,(int)$row->doctor_user_id);
        $this->assertStringNotContainsString('Синтетический протокол',$row->encrypted_payload);
        $snapshot=json_decode(Crypt::decryptString($row->encrypted_payload),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame((int)$patientId,$snapshot['identity']['patient_id']);
        $this->assertSame((int)$doctor->doctor->id,$snapshot['identity']['doctor_id']);
        $this->assertSame('completed',$snapshot['outcome']);
        $this->assertSame('Синтетический протокол',$snapshot['fields']['consultation_summary']);
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$record,'event_type'=>'private_protocol_recorded','actor_user_id'=>$doctor->id]);
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$record]);
        $this->assertDatabaseMissing('medical_visit_confirmations',['registry_record_id'=>$record]);
        $this->assertDatabaseHas('registry_records',['id'=>$record,'appointment'=>false]);
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($patient)->postJson(route('patients.private-booking.video.join',$record))->assertStatus(409);
        // Historical read must not depend on a live signaling heartbeat.
        \Illuminate\Support\Facades\Cache::forget('telemedicine_audit:signaling_heartbeat');
        $this->actingAs($doctor)->get($show)->assertOk()->assertSee('Синтетический протокол')->assertHeader('Referrer-Policy','no-referrer');
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$record,'event_type'=>'private_protocol_viewed','actor_user_id'=>$doctor->id]);
        $this->get(route('registration.private.protocol.index'))->assertOk()->assertSee('Просмотреть протокол');
        $this->postJson($store,array_replace($this->protocolPayload(),['consultation_summary'=>'Подмена']))->assertStatus(409);
        $this->assertSame($row->encrypted_payload,DB::table('private_telemedicine_protocols')->where('id',$row->id)->value('encrypted_payload'));
        $this->assertDatabaseCount('private_telemedicine_protocols',1);
    }

    public function test_private_protocol_requires_manual_attestation_and_distinguishes_not_held(): void
    {
        [$doctor,$patient,$record]=$this->protocolFixture();
        $url=route('registration.private.protocol.store',$record);
        $bad=$this->protocolPayload(); unset($bad['attested'],$bad['consent_confirmed'],$bad['consultation_summary']);
        $this->postJson($url,$bad)->assertUnprocessable()->assertJsonValidationErrors(['attested','consent_confirmed','consultation_summary']);
        $this->postJson($url,['outcome'=>'not_held','attested'=>'1'])->assertUnprocessable()->assertJsonValidationErrors('noncompletion_reason');
        $this->postJson($url,['outcome'=>'not_held','attested'=>'1','noncompletion_reason'=>'Сбой связи','consultation_summary'=>'Не должно сохраняться'])
            ->assertUnprocessable()->assertJsonValidationErrors('consultation_summary');
        $this->assertDatabaseCount('private_telemedicine_protocols',0);
        $this->post($url,['outcome'=>'not_held','attested'=>'1','noncompletion_reason'=>'Сбой связи'])->assertStatus(303);
        $this->get(route('registration.private.protocol.show',$record))->assertOk()->assertSee('Консультация не состоялась')->assertSee('Сбой связи');
        $snapshot=json_decode(Crypt::decryptString(DB::table('private_telemedicine_protocols')->where('registry_record_id',$record)->value('encrypted_payload')),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('not_held',$snapshot['outcome']);$this->assertNull($snapshot['fields']['consultation_summary']);
        $this->assertDatabaseMissing('medical_encounters',['registry_record_id'=>$record]);
    }

    public function test_private_protocol_rejects_rescheduled_or_revoked_context_and_hides_history(): void
    {
        [$doctor,$patient,$record,$patientId,$session]=$this->protocolFixture();
        $url=route('registration.private.protocol.store',$record);
        $show=route('registration.private.protocol.show',$record);
        $booking=DB::table('registry_records')->where('id',$record);
        $start=$booking->value('appointment_starts_at_utc');
        $booking->update(['appointment_starts_at_utc'=>now('UTC')->subMinutes(3)->format('Y-m-d H:i:sP')]);
        $this->postJson($url,$this->protocolPayload())->assertStatus(409);
        $booking->update(['appointment_starts_at_utc'=>$start]);
        $this->post($url,$this->protocolPayload())->assertStatus(303);
        $attachment=DB::table('private_practice_patients')->where('doctor_id',$doctor->doctor->id)->where('patient_id',$patientId);
        $attachment->update(['is_active'=>false]);
        $this->get($show)->assertForbidden();
        $this->get(route('registration.private.protocol.index'))->assertOk()->assertDontSee('Просмотреть протокол');
        $attachment->update(['is_active'=>true]);
        $other=$this->bookingDoctor(1);
        $this->actingAs($other)->get($show)->assertNotFound();
        $this->get(route('registration.private.protocol.index'))->assertOk()->assertDontSee('Просмотреть протокол');
        $this->assertDatabaseCount('private_telemedicine_protocols',1);
    }

    public function test_private_protocol_corruption_fails_closed_and_disabled_ui_does_not_reopen_room(): void
    {
        [$doctor,$patient,$record,$patientId,$session]=$this->protocolFixture();
        $url=route('registration.private.protocol.store',$record);
        $this->post($url,$this->protocolPayload())->assertStatus(303);
        DB::table('private_telemedicine_protocols')->where('registry_record_id',$record)->update(['encrypted_payload'=>'invalid-ciphertext']);
        $this->get(route('registration.private.protocol.show',$record))->assertStatus(409);
        config(['private_telemedicine.protocol_enabled'=>false]);
        $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch)->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($doctor)->get(route('registration.private.protocol.show',$record))->assertStatus(503);
    }


    private function permissionInput(User $doctor, string $decision = 'grant'): array
    {
        $state=app(\App\Services\PrivateTelemedicinePermissions::class)->inspect($doctor->doctor()->firstOrFail());
        return ['decision'=>$decision,'version'=>$state['version']]+($decision==='grant'
            ? ['checked'=>'1','evidence_reference'=>'TEST-REVIEW-001'] : ['reason_code'=>'security']);
    }

    public function test_private_telemedicine_permission_requires_audited_grant_and_does_not_publish_automatically(): void
    {
        $doctor=$this->bookingDoctor();$id=$doctor->doctor->id;$admin=$this->platform();
        $url=route('registration.review.private-telemedicine.decide',$id);
        config(['private_telemedicine.booking_enabled'=>true]);
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$id)->update(['ready_for_telemedicine'=>true]);
        $this->actingAs($doctor)->putJson(route('registration.private.booking-settings'),['enabled'=>true,'telemedicine_enabled'=>true])->assertForbidden();
        config(['private_telemedicine.booking_enabled'=>false]);
        $this->actingAs($admin)->get(route('registration.review.private-telemedicine.index'))->assertOk()->assertSee('Предоставить разрешение')->assertSee('старый флаг');
        $input=$this->permissionInput($doctor);$unchecked=$input;unset($unchecked['checked']);
        $this->postJson($url,$unchecked)->assertUnprocessable()->assertJsonValidationErrors('checked');
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('private_telemedicine_permission_events',['doctor_id'=>$id,'actor_user_id'=>$admin->id,'decision'=>'grant','evidence_reference'=>'TEST-REVIEW-001']);
        $this->assertDatabaseHas('doctors',['id'=>$id,'private_booking_enabled'=>true,'private_telemedicine_booking_enabled'=>false]);
        $this->postJson($url,$input)->assertStatus(409);
        $this->assertDatabaseCount('private_telemedicine_permission_events',1);
        $this->actingAs($doctor)->putJson(route('registration.private.booking-settings'),['enabled'=>true,'telemedicine_enabled'=>true])->assertForbidden();
        config(['private_telemedicine.booking_enabled'=>true]);
        $this->put(route('registration.private.booking-settings'),['enabled'=>'1','telemedicine_enabled'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctors',['id'=>$id,'private_telemedicine_booking_enabled'=>true]);
    }

    public function test_private_telemedicine_permission_routes_are_platform_only(): void
    {
        $doctor=$this->bookingDoctor();$input=$this->permissionInput($doctor);
        $local=User::factory()->create();$local->assignRole(Role::findOrCreate('clinic_admin','web'));
        $unverified=User::factory()->create(['email_verified_at'=>null]);$unverified->assignRole(Role::findOrCreate('admins','web'));
        [$patient]=$this->bookingPatient($doctor->doctor);
        $url=route('registration.review.private-telemedicine.decide',$doctor->doctor->id);
        foreach ([$local,$unverified,$patient,$doctor] as $actor) {
            $this->actingAs($actor)->getJson(route('registration.review.private-telemedicine.index'))->assertForbidden();
            $this->postJson($url,$input)->assertForbidden();
        }
        $this->assertDatabaseCount('private_telemedicine_permission_events',0);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,'ready_for_telemedicine'=>false]);
    }

    public function test_private_telemedicine_permission_checks_current_credentials_and_rejects_stale_forms(): void
    {
        $doctor=$this->bookingDoctor();$admin=$this->platform();$url=route('registration.review.private-telemedicine.decide',$doctor->doctor->id);
        $input=$this->permissionInput($doctor);
        $a=RegistrationRequest::query()->where('user_id',$doctor->id)->firstOrFail();
        $license=DB::table('medical_organization_licenses')->where('id',$a->payload['activation']['license_id']);
        $license->update(['status'=>'suspended']);
        $this->actingAs($admin)->postJson($url,$input)->assertStatus(409);
        $this->postJson($url,$this->permissionInput($doctor))->assertForbidden();
        $license->update(['status'=>'active']);
        $this->post($url,$this->permissionInput($doctor))->assertRedirect()->assertSessionHasNoErrors();
        $license->update(['status'=>'suspended']);
        // Revocation must not require a currently valid clinical license.
        $this->post($url,$this->permissionInput($doctor,'revoke'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('private_telemedicine_permission_events',['doctor_id'=>$doctor->doctor->id,'decision'=>'revoke','actor_user_id'=>$admin->id,'reason_code'=>'security']);
        $this->assertDatabaseCount('private_telemedicine_permission_events',2);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$doctor->doctor->id,'clinic_id'=>0,'ready_for_telemedicine'=>false]);
    }

    public function test_private_telemedicine_revocation_does_not_affect_other_memberships_or_erase_appointments(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();
        $id=$doctor->doctor->id;$other=$this->bookingDoctor(1);$this->enableRemotePilot($other);
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
        DB::table('clinic_doctors')->insert(['clinic_id'=>$clinic->id,'doctor_id'=>$id,'status'=>'active','is_primary'=>false,
            'ready_for_telemedicine'=>true,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        $admin=$this->platform();
        $this->actingAs($admin)->post(route('registration.review.private-telemedicine.decide',$id),$this->permissionInput($doctor,'revoke'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctors',['id'=>$id,'private_booking_enabled'=>true,'private_telemedicine_booking_enabled'=>false]);
        $this->assertDatabaseHas('doctors',['id'=>$other->doctor->id,'private_telemedicine_booking_enabled'=>true]);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$id,'clinic_id'=>$clinic->id,'ready_for_telemedicine'=>true]);
        $this->assertDatabaseHas('registry_records',['id'=>$record,'appointment_format'=>'telemedicine','deleted_at'=>null]);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$other->doctor->id,'clinic_id'=>0,'ready_for_telemedicine'=>true]);
    }

    public function test_private_telemedicine_revoked_grant_never_reopens_old_room_after_regrant(): void
    {
        [$doctor,$patient,$record]=$this->videoFixture();$id=$doctor->doctor->id;$admin=$this->platform();
        $this->actingAs($doctor)->post(route('registration.private.video.prepare',$record))->assertStatus(303);
        $session=DB::table('private_telemedicine_sessions')->where('registry_record_id',$record)->first();
        $this->assertNotNull($session->permission_grant_id);
        $gate=fn()=> $this->privateGate($record,$session->room_id,(int)$session->appointment_start_epoch);
        $gate()->assertOk()->assertJsonPath('allowed',true);
        $url=route('registration.review.private-telemedicine.decide',$id);
        $this->actingAs($admin)->post($url,$this->permissionInput($doctor,'revoke'))->assertRedirect()->assertSessionHasNoErrors();
        $gate()->assertOk()->assertJsonPath('allowed',false);
        // Even a stale legacy importer must not grant access again.
        DB::table('clinic_doctors')->where('clinic_id',0)->where('doctor_id',$id)->update(['ready_for_telemedicine'=>true]);
        DB::table('doctors')->where('id',$id)->update(['private_telemedicine_booking_enabled'=>true]);
        $gate()->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($admin)->post($url,$this->permissionInput($doctor))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctors',['id'=>$id,'private_telemedicine_booking_enabled'=>false]);
        $this->actingAs($doctor)->put(route('registration.private.booking-settings'),['enabled'=>'1','telemedicine_enabled'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $gate()->assertOk()->assertJsonPath('allowed',false);
        $this->actingAs($doctor)->postJson(route('registration.private.video.join',$record))->assertStatus(409);
        $this->postJson(route('registration.private.video.prepare',$record))->assertStatus(409);
        $this->assertDatabaseCount('private_telemedicine_sessions',1);
        $this->assertDatabaseHas('private_telemedicine_sessions',['id'=>$session->id,'permission_grant_id'=>$session->permission_grant_id]);
    }


    public function test_strict_private_booking_rechecks_matching_document_without_preventing_patient_cancellation(): void
    {
        config(['registration_registry.booking_eligibility_required'=>true]);
        $doctor=$this->bookingDoctor(); [$first,$firstId]=$this->bookingPatient($doctor->doctor,'СтрогаяЗапись');
        [$second,$secondId]=$this->bookingPatient($doctor->doctor,'СтрогаяЗаписьДва');
        $url=route('patients.private-booking.store',$doctor->doctor->id);
        $this->actingAs($first)->post($url,$this->bookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $record=DB::table('registry_records')->where('patient_id',$firstId)->first();
        DB::table('doctor_credentials')->where('doctor_id',$doctor->doctor->id)->where('kind','accreditation')
            ->update(['verification_status'=>'mismatch']);
        $this->actingAs($second)->postJson($url,$this->bookingPayload('10:00'))->assertNotFound();
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$secondId]);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->actingAs($first)->delete(route('patients.private-booking.cancel',$record->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
    }

    public function test_private_booking_hold_is_scoped_to_real_organization_and_keeps_cancellation(): void
    {
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.booking_hold_management_enabled'=>true,'registration_registry.booking_eligibility_required'=>false]);
        $one=$this->bookingDoctor(); $two=$this->bookingDoctor(1); $admin=$this->platform();
        $booking=app(\App\Services\PrivatePracticeBooking::class);
        $first=$booking->provider((int)$one->doctor->id);
        $orgId=(int)$first['organization']->id;
        [$patient,$id]=$this->bookingPatient($one->doctor);
        $url=route('patients.private-booking.store',$one->doctor->id);
        $this->actingAs($patient)->post($url,$this->bookingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $record=\App\Models\RegistryRecord::query()->where('patient_id',$id)->sole();
        $holds=app(\App\Services\RegistrationBookingHolds::class);
        $decide=function(string $type,int $target,string $decision) use ($holds,$admin): void {
            $holds->decide($admin,$type,$target,['version'=>$holds->inspect($admin,$type,$target)['version'],
                'decision'=>$decision,'reference'=>'Тестовое решение','checked'=>'1']);
        };
        $decide('organization',$orgId,'hold');
        $this->get(route('patients.private-booking.show',$one->doctor->id))->assertNotFound();
        $this->post($url,$this->bookingPayload('10:00'))->assertNotFound();
        $this->assertSame([],$booking->slots($first,$booking->patient($patient),now('Asia/Tomsk')->addDay()->toDateString()));
        // Provider context for existing pilot appointments remains available; this is a NEW-booking restriction.
        $this->assertSame($orgId,(int)$booking->provider((int)$one->doctor->id)['organization']->id);
        $this->assertSame((int)$two->doctor->id,(int)$booking->newBookingProvider((int)$two->doctor->id)['doctor']->id);
        $other=$booking->book($patient,(int)$two->doctor->id,$this->bookingPayload('14:00')['appointment_datetime']);
        $this->assertDatabaseHas('registry_records',['id'=>$other->id,'doctor_id'=>$two->doctor->id]);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->delete(route('patients.private-booking.cancel',$record->id))->assertRedirect();
        $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
        $decide('doctor',(int)$one->doctor->id,'hold');
        $decide('organization',$orgId,'release');
        try {
            $booking->book($patient,(int)$one->doctor->id,$this->bookingPayload('10:00')['appointment_datetime']);
            $this->fail('The independent doctor hold must remain.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $this->assertSame(404,$e->getStatusCode());
        }
        $decide('doctor',(int)$one->doctor->id,'release');
        $new=$booking->book($patient,(int)$one->doctor->id,$this->bookingPayload('10:00')['appointment_datetime']);
        $this->assertDatabaseHas('registry_records',['id'=>$new->id,'doctor_id'=>$one->doctor->id]);
        $this->assertTrue((bool)$one->doctor()->firstOrFail()->private_booking_enabled);
    }

    public function test_clinical_hold_blocks_private_booking_and_video_and_release_does_not_revive_room(): void
    {
        [$doctor,$patient,$record,$patientId,$session]=$this->protocolFixture();
        $admin=$this->platform();
        config(['registration_registry.enabled'=>true,'registration_registry.monitoring_enabled'=>true,
            'registration_registry.clinical_hold_management_enabled'=>true]);
        $provider=app(\App\Services\PrivatePracticeBooking::class)->provider((int)$doctor->doctor->id);
        $org=(int)$provider['organization']->id;
        $holds=app(\App\Services\RegistrationClinicalHolds::class);
        $decide=function(string $decision) use ($holds,$admin,$org): void {
            $holds->decide($admin,'organization',$org,['version'=>$holds->inspect($admin,'organization',$org)['version'],
                'decision'=>$decision,'reference'=>'Тестовый акт','checked'=>'1']);
        };
        $this->assertSame('0:0',$session->clinical_hold_revision);
        $decide('hold');
        $this->actingAs($patient)->get(route('patients.private-booking.show',$doctor->doctor->id))->assertNotFound();
        $this->postJson(route('patients.private-booking.video.join',$record))->assertForbidden();
        $this->actingAs($doctor)->get(route('registration.private.protocol.show',$record))->assertOk()->assertViewHas('canWrite',false);
        $this->postJson(route('registration.private.protocol.store',$record),$this->protocolPayload())->assertForbidden();
        $this->assertFalse(app(\App\Services\PrivateTelemedicineSessions::class)->signalingAllowed(\App\Models\RegistryRecord::findOrFail($record),$session->room_id,(int)$session->appointment_start_epoch));
        $this->assertDatabaseCount('private_telemedicine_protocols',0);
        $decide('release');
        $this->assertFalse($holds::held('organization',$org));
        $this->assertNotSame($session->clinical_hold_revision,$holds::revision((int)$doctor->doctor->id,$org));
        $this->assertFalse(app(\App\Services\PrivateTelemedicineSessions::class)->signalingAllowed(\App\Models\RegistryRecord::findOrFail($record),$session->room_id,(int)$session->appointment_start_epoch));
        $this->actingAs($patient)->get(route('patients.private-booking.show',$doctor->doctor->id))->assertOk();
        $this->postJson(route('patients.private-booking.video.join',$record))->assertStatus(409);
        $this->assertDatabaseHas('registry_records',['id'=>$record,'deleted_at'=>null]);
        $this->assertDatabaseCount('private_telemedicine_sessions',1);
    }

    public function test_private_registration_cannot_claim_existing_registry_alias(): void
    {
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Другая организация','status'=>'pending_review']);
        DB::table('medical_organization_licenses')->insert(['medical_organization_id'=>$org->id,'license_number'=>'OTHER-LICENSE','registry_number'=>'test-license-0','status'=>'pending_review','created_at'=>now(),'updated_at'=>now()]);
        [$user,$application]=$this->application();
        $this->approve($this->platform(),$application)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$application->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$user->id]);
    }

    public function test_private_workspace_rejects_blank_license_even_without_optional_registry_gate(): void
    {
        config(['registration_registry.booking_eligibility_required'=>false]);
        [$user,$application]=$this->application();
        $this->approve($this->platform(),$application)->assertRedirect()->assertSessionHasNoErrors();
        $licenseId=$application->fresh()->payload['activation']['license_id'];
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['license_number'=>' ']);
        $this->actingAs($user->fresh())->getJson(route('registration.private.index'))->assertForbidden();
        $this->putJson(route('registration.private.schedule'),['days'=>$this->week()])->assertForbidden();
    }


    public function test_private_doctor_can_join_licensed_clinic_without_moving_private_patients_or_schedule(): void
    {
        config(['registration.additional_clinics_enabled'=>true]);
        $user=$this->bookingDoctor(0,false);
        $doctor=$user->doctor;
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Дополнительная организация','status'=>'active']);
        $clinic=Clinic::query()->create(['medical_organization_id'=>$org->id,'name'=>'Дополнительная клиника','address'=>'Тестовый адрес','timezone'=>'UTC','clinic_type'=>'outpatient','registration_status'=>'active']);
        $license=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$org->id,'license_number'=>'TEST-HYBRID-LICENSE','status'=>'active','verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id'=>$org->id,'medical_organization_license_id'=>$license,'clinic_id'=>$clinic->id,'activity_address'=>'Тестовый адрес','activity_types'=>'["Психиатрия"]','created_at'=>now(),'updated_at'=>now()]);
        $admin=User::factory()->create();$admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $patientId=DB::table('patients')->insertGetId(['surname'=>'ТолькоЧастныйПациент','name'=>'Тест','birth_at'=>'1990-01-01','clinic_id'=>0,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('private_practice_patients')->insert(['patient_id'=>$patientId,'doctor_id'=>$doctor->id,'is_active'=>true,'source'=>'legacy','created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($user)->get(route('registration.doctor.index',['clinic_id'=>$clinic->id]))->assertForbidden();
        $this->get(route('registration.memberships.index'))->assertOk();
        $service=app(\App\Services\DoctorClinicMembershipService::class);
        $id=$service->submit($user,$clinic->id);
        $row=DB::table('doctor_clinic_membership_requests')->where('id',$id)->first();
        $this->actingAs($admin)->post(route('registration.memberships.decide',$id),['decision'=>'approve','checked'=>'1','version'=>$service->version($row)])->assertRedirect();
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>0,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>true]);
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>false]);
        $this->assertDatabaseMissing('patient_clinics',['clinic_id'=>$clinic->id,'patient_id'=>$patientId]);
        $this->assertDatabaseHas('employee_work_schedules',['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$doctor->id]);
        $this->assertDatabaseMissing('employee_work_schedules',['clinic_id'=>$clinic->id,'employee_type'=>'doctor','employee_id'=>$doctor->id]);
        $this->actingAs($user)->get(route('registration.doctor.index',['clinic_id'=>$clinic->id]))->assertOk()->assertDontSee('ТолькоЧастныйПациент');
        $this->get(route('registration.private.index'))->assertOk()->assertSee('ТолькоЧастныйПациент');
        // Clinical scope still requires an explicit patient link to this doctor in the selected real clinic.
        $this->get(route('registration.clinical.patients.show',['clinic'=>$clinic->id,'patient'=>$patientId]))->assertNotFound();
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'suspended']);
        $this->get(route('registration.doctor.index',['clinic_id'=>$clinic->id]))->assertForbidden();
        $this->get(route('registration.private.index'))->assertOk();
        // Ending the unused additional clinic does not touch the independently active private context.
        DB::table('medical_organization_licenses')->where('id',$license)->update(['status'=>'active']);
        config(['registration.membership_end_enabled'=>true]);
        $row=DB::table('doctor_clinic_membership_requests')->where('id',$id)->first();
        $this->post(route('registration.memberships.end',$id),['checked'=>'1','version'=>app(\App\Services\DoctorClinicMembershipEnd::class)->version($row)])->assertRedirect();
        $this->get(route('registration.doctor.index',['clinic_id'=>$clinic->id]))->assertForbidden();
        $this->get(route('registration.private.index'))->assertOk()->assertSee('ТолькоЧастныйПациент');
        $this->assertDatabaseHas('private_practice_patients',['patient_id'=>$patientId,'doctor_id'=>$doctor->id,'is_active'=>true]);
        $this->assertDatabaseHas('clinic_doctors',['clinic_id'=>0,'doctor_id'=>$doctor->id,'status'=>'active','is_primary'=>true]);
    }


    public function test_hybrid_doctor_registrar_booking_shares_busy_intervals_with_private_practice(): void
    {
        config(['registration.additional_clinics_enabled'=>true,'registration_registry.booking_eligibility_required'=>false,
            'doctor_appointment_availability.default_duration_minutes'=>30,'doctor_appointment_availability.slot_step_minutes'=>15]);
        $doctorUser=$this->bookingDoctor(); $doctor=$doctorUser->doctor;
        $org=\App\Models\MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Гибридная площадка','status'=>'active']);
        $clinic=Clinic::query()->create(['medical_organization_id'=>$org->id,'name'=>'Клиника UTC','address'=>'Тестовый адрес','timezone'=>'UTC','clinic_type'=>'outpatient','registration_status'=>'active']);
        $license=DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id'=>$org->id,'license_number'=>'TEST-HYBRID-CALENDAR','status'=>'active','verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id'=>$org->id,'medical_organization_license_id'=>$license,'clinic_id'=>$clinic->id,'activity_address'=>$clinic->address,'activity_types'=>'["Психиатрия"]','created_at'=>now(),'updated_at'=>now()]);
        $admin=User::factory()->create();$admin->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$admin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $memberships=app(\App\Services\DoctorClinicMembershipService::class);
        $requestId=$memberships->submit($doctorUser,$clinic->id);
        $row=DB::table('doctor_clinic_membership_requests')->where('id',$requestId)->first();
        $this->actingAs($admin)->post(route('registration.memberships.decide',$requestId),['decision'=>'approve','checked'=>'1','version'=>$memberships->version($row)])->assertRedirect();
        $registrar=User::factory()->create();
        $application=RegistrationRequest::query()->create(['user_id'=>$registrar->id,'clinic_id'=>$clinic->id,'request_type'=>'registrar','status'=>'awaiting_clinic',
            'payload'=>['private'=>Crypt::encryptString(json_encode(['surname'=>'Тестов','name'=>'Регистратор','phone'=>'+70000000000'],JSON_THROW_ON_ERROR))],'submitted_at'=>now()]);
        $this->actingAs($admin)->post(route('registration.review.decide',$application->id),['decision'=>'confirm','checked'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $registrar->refresh();
        $date=now('Asia/Tomsk')->addWeek()->startOfWeek()->addWeek()->toDateString();
        $day=(int)\Carbon\CarbonImmutable::parse($date,'UTC')->format('N');
        $building=DB::table('clinic_buildings')->insertGetId(['clinic_id'=>$clinic->id,'number'=>'1','name'=>'Корпус','address'=>$clinic->address,'enabled'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('clinic_cabinets')->insert(['clinic_id'=>$clinic->id,'building_id'=>$building,'doctor_id'=>$doctor->id,'cabinet'=>'101','cabinet_type'=>'doctor','enabled'=>true,'count_107'=>0,'count_148'=>0,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('employee_work_schedules')->insert(['clinic_id'=>$clinic->id,'employee_type'=>'doctor','employee_id'=>$doctor->id,'day_number'=>$day,'enabled'=>true,'start_time'=>'08:00:00','end_time'=>'12:00:00','created_at'=>now(),'updated_at'=>now()]);
        [$privatePatient,$privateId]=$this->bookingPatient($doctor,'ЧастныйКонтроль');
        $clinicPatient=DB::table('patients')->insertGetId(['surname'=>'КлиническийКонтроль','name'=>'Тест','birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->insert(['clinic_id'=>$clinic->id,'patient_id'=>$clinicPatient,'doctor_id'=>$doctor->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $privateUrl=route('patients.private-booking.store',$doctor->id);
        $regUrl=route('registration.registrar.store');
        $this->actingAs($privatePatient)->post($privateUrl,['appointment_datetime'=>$date.'T15:00','accept_attachment'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $book=['clinic_id'=>$clinic->id,'patient_id'=>$clinicPatient,'doctor_id'=>$doctor->id];
        $slots=app(\App\Services\RegistrarScheduling::class)->slots($clinic,$clinicPatient,(int)$doctor->id,$date)['slots'];
        $this->assertNotContains('08:00',$slots);
        $this->assertContains('09:00',$slots);
        $this->actingAs($registrar)->get(route('registration.registrar.index',['clinic_id'=>$clinic->id,'date'=>$date]))->assertOk()->assertDontSee('ЧастныйКонтроль');
        $this->postJson($regUrl,$book+['appointment_datetime'=>$date.'T08:00'])->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime');
        $this->post($regUrl,$book+['appointment_datetime'=>$date.'T09:00'])->assertRedirect()->assertSessionHasNoErrors();
        $booking=app(\App\Services\PrivatePracticeBooking::class);
        $privateSlots=$booking->slots($booking->provider((int)$doctor->id),$booking->patient($privatePatient),$date);
        $this->assertNotContains('16:00',$privateSlots);
        $this->assertContains('16:30',$privateSlots);
        $this->actingAs($privatePatient)->postJson($privateUrl,['appointment_datetime'=>$date.'T16:00','accept_attachment'=>'1'])->assertUnprocessable();
        $this->assertDatabaseHas('registry_records',['doctor_id'=>$doctor->id,'clinic_id'=>0,'patient_id'=>$privateId,'private_online_booking'=>true]);
        $this->assertDatabaseHas('registry_records',['doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id,'patient_id'=>$clinicPatient]);
        $this->assertDatabaseMissing('patient_clinics',['clinic_id'=>$clinic->id,'patient_id'=>$privateId]);
        $this->assertDatabaseMissing('private_practice_patients',['doctor_id'=>$doctor->id,'patient_id'=>$clinicPatient]);
        config(['registration.additional_clinics_enabled'=>false]);
        $this->actingAs($registrar)->postJson($regUrl,$book+['appointment_datetime'=>$date.'T10:00'])->assertNotFound();
    }
    public function test_approved_private_doctor_can_manage_own_pricelist(): void
    {
        [$user, $application] = $this->application();
        $this->approve($this->platform(), $application)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $doctor = $user->fresh()->doctor;
        $this->assertNotNull($doctor);
        $this->assertNull($doctor->clinic_id);

        $privateContext = app(\App\Services\RegisteredPrivateDoctorAccess::class)->context($user);
        $this->assertSame((int) $doctor->id, (int) $privateContext['doctor']->id);

        $this->actingAs($user)
            ->get(route('doctors.settings.pricelist'))
            ->assertOk()
            ->assertSee('Прайс-лист частной практики')
            ->assertSee(route('doctors.settings.pricelist'), false);

        // The global registration gate allows only the exact price-list routes;
        // unrelated legacy clinic settings remain forbidden for private doctors.
        $this->get(route('doctors.settings.index'))->assertForbidden();

        $this->actingAs($user)
            ->post(route('doctors.settings.pricelist.save'), [
                'items' => [[
                    'group' => 'Консультации',
                    'name' => 'Первичная консультация',
                    'price' => 3000,
                    'discount_price' => 0,
                ]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('doctor_pricelists', [
            'doctor_id' => $doctor->id,
            'clinic_id' => null,
            'name' => 'Первичная консультация',
            'price' => 3000,
        ]);
    }

}
