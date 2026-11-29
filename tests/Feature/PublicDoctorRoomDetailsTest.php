<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicDoctorRoomDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_clinic_shows_its_own_assigned_room_even_when_it_has_no_phone(): void
    {
        $first = $this->clinic('Клиника на Лесной', 'ул. Лесная, 10');
        $second = $this->clinic('Клиника на Речной', 'ул. Речная, 15');
        $past = $this->clinic('Прежняя клиника', 'ул. Старая, 3');
        $doctor = Doctor::factory()->create(['clinic_id' => $first->id]);
        $other = Doctor::factory()->create(['clinic_id' => $second->id]);
        $first->doctors()->attach($doctor, ['status' => 'active', 'is_primary' => true]);
        $second->doctors()->attach($doctor, ['status' => 'active']);
        $past->doctors()->attach($doctor, ['status' => 'active', 'ended_at' => today()->subDays(3)->toDateString()]);

        $office = $this->office($first->id, $doctor, '204-Б', '8 (3833) 22-33-55');
        $this->office($second->id, $doctor, '07А', null);
        $this->office($second->id, $other, 'ЧУЖОЙ', '+7 3822 000001');
        $this->office($past->id, $doctor, 'ПРЕЖНИЙ', '+7 3822 000002');

        $xpath = $this->profile($doctor);
        $firstSite = "//*[@data-practice-location='{$first->id}']";
        $secondSite = "//*[@data-practice-location='{$second->id}']";
        $this->assertSame(2, $xpath->query('//*[@data-practice-location]')->length);
        $this->assertStringContainsString('204-Б', $xpath->evaluate("string($firstSite//*[@data-room-number])"));
        $this->assertSame('+7 (3833) 22-33-55', $xpath->evaluate("normalize-space($firstSite//*[@data-room-phone]//a)"));
        $this->assertSame('tel:+73833223355', $xpath->evaluate("string($firstSite//*[@data-room-phone]//a/@href)"));
        $this->assertStringContainsString('07А', $xpath->evaluate("string($secondSite//*[@data-room-number])"));
        $this->assertSame(0, $xpath->query("$secondSite//*[@data-room-phone]//a")->length);
        $this->assertStringNotContainsString('ЧУЖОЙ', $xpath->evaluate('string(//*[@id="contacts"])'));
        $this->assertStringNotContainsString('ПРЕЖНИЙ', $xpath->evaluate('string(//*[@id="contacts"])'));

        DB::table('clinic_cabinets')->where('id', $office)->update(['cabinet' => '305', 'phone' => '+7 3822 721111']);
        $updated = $this->profile($doctor);
        $this->assertStringContainsString('305', $updated->evaluate("string($firstSite//*[@data-room-number])"));
        $this->assertSame('tel:+73822721111', $updated->evaluate("string($firstSite//*[@data-room-phone]//a/@href)"));
        $this->assertStringNotContainsString('204-Б', $updated->evaluate("string($firstSite)"));
        DB::table('clinic_cabinets')->where('id', $office)->update(['enabled' => false]);
        $closed = $this->profile($doctor);
        $this->assertStringNotContainsString('305', $closed->evaluate("string($firstSite)"));
        $this->assertSame(0, $closed->query("$firstSite//*[@data-room-phone]//a")->length);
    }

    public function test_a_general_phone_does_not_become_a_clinic_room_phone(): void
    {
        $clinic = $this->clinic('Клиника', 'ул. Тестовая, 8');
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'phone' => '9001002030']);
        $xpath = $this->profile($doctor);
        $this->assertSame('+7 (900) 100 20-30', $xpath->evaluate('normalize-space(//*[@data-work-phone]//a)'));
        $this->assertSame('tel:+79001002030', $xpath->evaluate('string(//*[@data-work-phone]//a/@href)'));
        $this->assertSame(0, $xpath->query('//*[@data-room-phone]//a')->length);
    }

    public function test_private_office_number_and_private_phone_have_separate_labels(): void
    {
        DB::table('clinics')->updateOrInsert(['id' => 0], [
            'name' => 'Частная практика', 'address' => 'Служебный адрес',
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
            'system_code' => 'private_practice', 'medical_organization_id' => null,
        ]);
        $doctor = Doctor::factory()->create(['clinic_id' => null, 'address_job' => 'ул. Озёрная, 7']);
        $this->office(0, $doctor, '11-В', '+7 900 100 20 40');
        $xpath = $this->profile($doctor);
        $private = "//*[@data-practice-location='private']";
        $this->assertStringContainsString('11-В', $xpath->evaluate("string($private//*[@data-room-number])"));
        $this->assertSame('+7 (900) 100 20-40', $xpath->evaluate("normalize-space($private//*[@data-private-phone]//a)"));
        $this->assertSame('tel:+79001002040', $xpath->evaluate("string($private//*[@data-private-phone]//a/@href)"));
        $this->assertSame(0, $xpath->query("$private//*[@data-room-phone]")->length);
    }

    private function profile(Doctor $doctor): DOMXPath
    {
        $this->withoutVite();
        $response = $this->get(route('main.doctors.form', $doctor->id))->assertOk();
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);

        return new DOMXPath($document);
    }

    private function clinic(string $name, string $address): Clinic
    {
        return Clinic::query()->create([
            'name' => $name, 'address' => $address,
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
        ]);
    }

    private function office(int $site, Doctor $doctor, string $number, ?string $phone): int
    {
        $building = DB::table('clinic_buildings')->where('clinic_id', $site)->value('id')
            ?? DB::table('clinic_buildings')->insertGetId([
                'clinic_id' => $site, 'number' => '1', 'name' => 'Основной корпус',
                'address' => 'ул. Корпусная, 1', 'enabled' => true,
            ]);
        return DB::table('clinic_cabinets')->insertGetId([
            'clinic_id' => $site, 'building_id' => $building, 'doctor_id' => $doctor->id,
            'cabinet_type' => 'doctor', 'cabinet' => $number, 'phone' => $phone,
            'enabled' => true, 'count_107' => 0, 'count_148' => 0,
        ]);
    }
}
