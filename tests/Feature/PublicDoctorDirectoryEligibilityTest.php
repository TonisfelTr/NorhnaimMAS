<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\PublicDoctorDirectoryProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PublicDoctorDirectoryEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_only_registration_does_not_publish_a_guest_profile(): void
    {
        $user = User::factory()->create();
        $doctor = Doctor::factory()->create([
            'clinic_id' => null, 'user_id' => $user->id, 'registration_status' => 'approved', 'private_booking_enabled' => true,
        ]);
        RegistrationRequest::query()->create(['request_type' => 'private_doctor', 'status' => 'approved', 'user_id' => $user->id]);
        $this->assertFalse(app(PublicDoctorDirectoryProfile::class)->query()->whereKey($doctor->id)->exists());
    }

    public function test_legacy_private_details_read_the_existing_doctor_phone_prices_and_week(): void
    {
        DB::table('clinics')->updateOrInsert(['id' => 0], [
            'name' => 'Частная практика', 'address' => 'Технический адрес', 'clinic_type' => 'outpatient',
            'system_code' => 'private_practice', 'registration_status' => 'active', 'medical_organization_id' => null,
        ]);
        $doctor = Doctor::factory()->create([
            'clinic_id' => null, 'city' => 'Томск', 'address_job' => 'ул. Врачебная, 1',
            'appointment_timezone'=>'Asia/Tomsk', 'phone'=>'+7 (900) 123-45-67',
        ]);
        $another = Doctor::factory()->create(['clinic_id' => 0]);
        $foreign = $this->clinic('Посторонняя площадка');
        DB::table('employee_work_schedules')->insert([
            ['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$doctor->id,'day_number'=>1,'enabled'=>true,'start_time'=>'08:30','end_time'=>'17:10'],
            ['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$another->id,'day_number'=>2,'enabled'=>true,'start_time'=>'10:00','end_time'=>'11:00'],
            ['clinic_id'=>$foreign->id,'employee_type'=>'doctor','employee_id'=>$doctor->id,'day_number'=>3,'enabled'=>true,'start_time'=>'12:00','end_time'=>'13:00'],
        ]);
        $this->price($doctor, null, 'Общий прайс');
        $this->price($doctor, 0, 'Частная консультация');
        $this->price($doctor, $foreign->id, 'Чужой филиал');
        $this->price($another, null, 'Чужой прайс');
        $profiles = app(PublicDoctorDirectoryProfile::class);
        $detail = $profiles->data($profiles->find($doctor->id));
        $this->assertTrue($detail['isPrivate']);
        $this->assertSame('Томск, ул. Врачебная, 1', $detail['address']);
        $this->assertSame(['label'=>'Телефон частной практики','number'=>'+7 (900) 123-45-67','href'=>'tel:+79001234567'], $detail['contacts']->sole());
        $this->assertEqualsCanonicalizing(['Общий прайс','Частная консультация'], $detail['prices']->pluck('name')->all());
        $this->assertSame([[
            'label'=>'Частная практика', 'timezone'=>'Asia/Tomsk', 'days'=>[['day'=>'ПН','hours'=>'08:30–17:10']],
        ]], $detail['schedules']->all());
        DB::table('doctors')->where('id',$doctor->id)->update(['clinic_id'=>0]);
        $detail = $profiles->data($profiles->find($doctor->id));
        $this->assertSame('Томск, ул. Врачебная, 1', $detail['address']);

        DB::table('clinic_doctors')->insert([
            'clinic_id'=>0, 'doctor_id'=>$doctor->id, 'status'=>'active', 'is_primary'=>true,
        ]);
        $foreign->doctors()->attach($doctor, ['status'=>'active','is_primary'=>false]);
        $detail = $profiles->data($profiles->find($doctor->id));
        $this->assertSame([$foreign->id], $detail['workplaces']->pluck('id')->all());
        $this->assertTrue($detail['isPrivate']);
        $this->assertSame('Томск, ул. Врачебная, 1', $detail['address']);
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',0)->update(['is_primary'=>false]);
        DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',$foreign->id)->update(['is_primary'=>true]);
        $this->assertSame('ул. Тестовая, 3', $profiles->data($profiles->find($doctor->id))['address']);
    }

    public function test_only_current_workplaces_supply_clinic_prices_and_office_numbers(): void
    {
        $clinic = $this->clinic('Текущее место работы');
        $old = $this->clinic('Прежняя площадка');
        $future = $this->clinic('Будущая площадка');
        $doctor = Doctor::factory()->create(['clinic_id' => $old->id, 'phone' => '+79991112233']);
        $clinic->doctors()->attach($doctor, ['status' => 'active']);
        $old->doctors()->attach($doctor, ['status' => 'active', 'ended_at' => today()->subDays(2)->toDateString()]);
        $future->doctors()->attach($doctor, ['status' => 'active', 'started_at' => today()->addDays(2)->toDateString()]);
        foreach ([[$clinic->id, 'А', true], [$clinic->id, 'Б', false], [$old->id, 'В', true], [$future->id, 'Г', true]] as [$id, $cabinet, $enabled]) {
            $buildingId = DB::table('clinic_buildings')->where('clinic_id', $id)->value('id')
                ?? DB::table('clinic_buildings')->insertGetId([
                    'clinic_id' => $id, 'number' => '1', 'name' => 'Основной корпус',
                    'address' => 'ул. Тестовая, 3', 'enabled' => true,
                ]);
            DB::table('clinic_cabinets')->insert([
                'building_id' => $buildingId, 'clinic_id' => $id, 'doctor_id' => $doctor->id, 'cabinet_type' => 'doctor', 'cabinet' => $cabinet,
                'count_107' => 0, 'count_148' => 0, 'enabled' => $enabled, 'phone' => '+7 900 222 11 00',
            ]);
        }
        $this->price($doctor, null, 'Общий прайс', 1200);
        $this->price($doctor, $clinic->id, 'По месту работы', 800);
        $this->price($doctor, $old->id, 'Снятая услуга', 1);
        $this->price($doctor, $future->id, 'Будущая услуга', 5);
        $profiles = app(PublicDoctorDirectoryProfile::class);
        $detail = $profiles->data($profiles->find($doctor->id));
        $phone = $detail['contacts']->sole();
        $this->assertStringContainsString('Кабинет №А', $phone['label']);
        $this->assertSame('tel:+79002221100', $phone['href']);
        $this->assertEqualsCanonicalizing(['Общий прайс','По месту работы'], $detail['prices']->pluck('name')->all());
        $this->assertSame([$clinic->id], $detail['workplaces']->pluck('id')->all());
        $listed = $profiles->query()->whereKey($doctor->id)->get();
        $profiles->fillDirectoryPrices($listed);
        $this->assertEquals(800, $listed->sole()->directory_low_price);
        $this->assertEquals(1200, $listed->sole()->directory_high_price);
        $this->assertFalse($profiles->atClinic($old)->whereKey($doctor->id)->exists());
        $this->assertFalse($profiles->atClinic($future)->whereKey($doctor->id)->exists());
        $this->assertTrue($profiles->atClinic($clinic)->whereKey($doctor->id)->exists());
        $this->assertSame('ул. Тестовая, 3', $detail['address']);
    }

    public function test_old_public_professional_photo_is_resolved_only_from_a_supported_image_source(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('portraits/work.jpg', 'fixture');
        $doctor = new Doctor();
        $doctor->setRelation('media', $doctor->newCollection());
        $profiles = app(PublicDoctorDirectoryProfile::class);
        $doctor->setRawAttributes(['photo' => 'portraits/work.jpg'], true);
        $this->assertSame(Storage::disk('public')->url('portraits/work.jpg'), $profiles->photo($doctor));
        $doctor->setRawAttributes(['photo' => 'portraits/absent.jpg'], true);
        $this->assertNull($profiles->photo($doctor));
    }

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create(['name' => $name, 'address' => 'ул. Тестовая, 3', 'clinic_type' => 'outpatient', 'registration_status' => 'active']);
    }

    private function price(Doctor $doctor, ?int $clinicId, string $name, int $price = 1000): void
    {
        DB::table('doctor_pricelists')->insert([
            'doctor_id' => $doctor->id, 'clinic_id' => $clinicId, 'name' => $name, 'price' => $price, 'discount_price' => 0,
        ]);
    }
}
