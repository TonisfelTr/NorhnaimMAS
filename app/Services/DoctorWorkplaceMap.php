<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\ClinicCabinet;
use App\Models\Doctor;
use Illuminate\Support\Facades\DB;

final class DoctorWorkplaceMap
{
    public function __construct(private readonly DirectoryWorkplaceMap $maps)
    {
    }

    /** @return array{address:string,url:?string} */
    public function forProfile(Doctor $doctor, ?Clinic $clinic, string $address): array
    {
        if ($clinic === null) {
            $address = DirectoryWorkplaceMap::qualifiedAddress($address, (string) ($doctor->city ?? ''));
            return ['address' => $address, 'url' => $this->maps->url($address)];
        }

        // The directory loads a short list of workplace columns. Read this clinic's
        // complete record so installations with optional coordinates can use them.
        $site = Clinic::query()->whereNull('deleted_at')->find($clinic->getKey());
        if ($site === null) {
            return ['address' => '', 'url' => null];
        }

        $address = DirectoryWorkplaceMap::qualifiedAddress((string) $site->address, (string) $site->city);
        $lat = $site->getRawOriginal('latitude');
        $lon = $site->getRawOriginal('longitude');
        $buildingAddress = $this->assignedBuildingAddress((int) $doctor->getKey(), (int) $site->getKey());
        if ($buildingAddress !== null) {
            $workAddress = DirectoryWorkplaceMap::qualifiedAddress($buildingAddress, (string) $site->city);
            if (!DirectoryWorkplaceMap::sameAddress($address, $workAddress)) {
                // Coordinates saved for the clinic's main address do not locate a different building.
                return ['address' => $workAddress, 'url' => $this->maps->url($workAddress)];
            }
        }

        return ['address' => $address, 'url' => $this->maps->url($address, $lat, $lon)];
    }

    private function assignedBuildingAddress(int $doctorId, int $clinicId): ?string
    {
        // One doctor can have several rooms in the same building. For ambiguous
        // older assignments use the profile's primary clinic instead of picking a room at random.
        $addresses = DB::table('clinic_cabinets as rooms')
            ->join('clinic_buildings as buildings', 'buildings.id', '=', 'rooms.building_id')
            ->where('rooms.doctor_id', $doctorId)->where('rooms.clinic_id', $clinicId)
            ->where('rooms.cabinet_type', ClinicCabinet::TYPE_DOCTOR)->where('rooms.enabled', true)
            ->where('buildings.clinic_id', $clinicId)->where('buildings.enabled', true)
            ->pluck('buildings.address');

        $address = null;
        foreach ($addresses as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '' || ($address !== null && !DirectoryWorkplaceMap::sameAddress($address, $candidate))) {
                return null;
            }
            $address = $candidate;
        }

        return $address;
    }
}
