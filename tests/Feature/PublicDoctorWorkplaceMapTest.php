<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicDoctorWorkplaceMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function test_the_first_render_loads_the_assigned_building_in_its_own_city(): void
    {
        $clinic = $this->clinic();
        $this->hydrateCoordinates($clinic);
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id]);
        $address = 'Томская обл, г Северск, ул 40 лет Октября, д 12';
        $building = DB::table('clinic_buildings')->insertGetId([
            'clinic_id' => $clinic->id, 'number' => '2', 'name' => 'Поликлиника',
            'enabled' => true, 'address' => $address,
        ]);
        DB::table('clinic_cabinets')->insert([
            'clinic_id' => $clinic->id, 'building_id' => $building, 'doctor_id' => $doctor->id,
            'cabinet' => '204', 'cabinet_type' => 'doctor', 'count_107' => 0, 'count_148' => 0, 'enabled' => true,
        ]);

        $this->assertSame(['mode' => 'search', 'text' => $address, 'z' => '17'], $this->map($doctor, $address));

        DB::table('clinic_buildings')->where('id', $building)->update(['enabled' => false]);
        $this->assertSame($this->coordinates(), $this->map($doctor, 'Томск, проспект Мира, 1'));
        Http::assertNothingSent();
    }

    public function test_the_selected_current_clinic_supplies_the_point_instead_of_a_previous_clinic(): void
    {
        $old = $this->clinic();
        $site = Clinic::query()->create([
            'name' => 'Действующее место приёма', 'city' => 'Северск', 'address' => 'ул. Новая, 12',
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
        ]);
        $this->hydrateCoordinates($site);
        $doctor = Doctor::factory()->create(['clinic_id' => $old->id]);
        $old->doctors()->attach($doctor, ['status' => 'active', 'ended_at' => today()->subDays(2)->toDateString()]);
        $site->doctors()->attach($doctor, ['status' => 'active', 'is_primary' => true]);

        $this->assertSame($this->coordinates(), $this->map($doctor, 'Северск, ул. Новая, 12'));
        Http::assertNothingSent();
    }

    public function test_private_practice_uses_its_public_work_address_and_omits_an_empty_map(): void
    {
        $doctor = Doctor::factory()->create(['clinic_id' => null, 'city' => 'Томск', 'address_job' => 'проспект Ленина, 30']);
        $address = 'Томск, проспект Ленина, 30';
        $this->assertSame(['mode' => 'search', 'text' => $address, 'z' => '17'], $this->map($doctor, $address));

        DB::table('doctors')->where('id', $doctor->id)->update(['address_job' => 'ул. Томская, 14']);
        $this->assertSame('Томск, ул. Томская, 14', $this->map($doctor, 'Томск, ул. Томская, 14')['text']);

        DB::table('doctors')->where('id', $doctor->id)->update(['address_job' => '']);
        $this->get(route('main.doctors.form', $doctor->id))->assertOk()
            ->assertViewHas('mapEmbedUrl', static fn ($url) => $url === null)
            ->assertDontSee('title="Карта места приёма врача"', false);
        Http::assertNothingSent();
    }

    private function clinic(): Clinic
    {
        return Clinic::query()->create([
            'name' => 'Клиника', 'city' => 'Томск', 'address' => 'проспект Мира, 1',
            'clinic_type' => 'outpatient', 'registration_status' => 'active',
        ]);
    }

    private function hydrateCoordinates(Clinic $clinic): void
    {
        // Some installations predate the optional latitude/longitude columns.
        Clinic::retrieved(static function (Clinic $row) use ($clinic): void {
            if ($row->is($clinic)) {
                $row->setRawAttributes(array_merge($row->getAttributes(), [
                    'latitude' => '56.501001', 'longitude' => '84.912002',
                ]), true);
            }
        });
    }

    private function coordinates(): array
    {
        return [
            'll' => '84.912002,56.501001', 'z' => '17',
            'whatshere' => ['point' => '84.912002,56.501001', 'zoom' => '17'],
        ];
    }

    private function map(Doctor $doctor, string $address): array
    {
        $page = $this->get(route('main.doctors.form', $doctor->id))->assertOk()->assertViewHas('mapAddress', $address);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $frames = $xpath->query('//*[@id="map"]//iframe');
        $this->assertSame(1, $frames->length);
        $node = $frames->item(0);
        $this->assertSame('eager', $node->getAttribute('loading'));
        $this->assertSame($address, $xpath->evaluate('normalize-space(//*[@id="map"]/p)'));
        $url = $node->getAttribute('src');
        $this->assertSame($page->viewData('mapEmbedUrl'), $url);
        $this->assertSame('yandex.ru', parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        return $params;
    }
}
