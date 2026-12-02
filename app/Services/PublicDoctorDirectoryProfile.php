<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\ClinicBuilding;
use App\Models\ClinicCabinet;
use App\Models\Doctor;
use App\Models\EmployeeWorkSchedule;
use App\Support\ClinicAppointmentTime;
use App\Support\DirectoryPhone;
use App\Support\DoctorAppointmentIntervals;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PublicDoctorDirectoryProfile
{
    /** A public read query. Booking and workspace entry points keep their own eligibility checks. */
    public function query(): Builder
    {
        return Doctor::query()->legacyDirectory();
    }

    public function atClinic(Clinic $clinic): Builder
    {
        $id = $clinic->getKey();
        $day = now(ClinicAppointmentTime::timezone($clinic))->toDateString();
        return $this->query()->where(function ($query) use ($id, $day): void {
            $query->whereHas('activeClinicLinks', static fn ($link) => $link->where('clinic_id', $id)
                ->where(fn ($q) => $q->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day)))
                ->orWhere(fn ($legacy) => $legacy->where('doctors.clinic_id', $id)->doesntHave('clinicLinks'));
        });
    }

    /** Populate effective price ranges in batches, respecting each workplace's pricing mode. */
    public function fillDirectoryPrices(ModelCollection $doctors): void
    {
        if ($doctors->isEmpty()) {
            return;
        }

        $this->loadWorkplaces($doctors);
        $contexts = [];
        $doctorIds = [];
        $commonClinicIds = [];
        $individualClinicIds = [];
        $privateDoctorIds = [];

        foreach ($doctors as $doctor) {
            [$workplaces, $isPrivate] = $this->workplaces($doctor);
            $context = ['common' => [], 'individual' => [], 'private' => $isPrivate];
            foreach ($workplaces as $workplace) {
                if ($workplace->pricelist_mode === Clinic::PRICELIST_MODE_COMMON) {
                    $context['common'][] = (int) $workplace->getKey();
                    $commonClinicIds[] = (int) $workplace->getKey();
                } else {
                    $context['individual'][] = (int) $workplace->getKey();
                    $individualClinicIds[] = (int) $workplace->getKey();
                }
            }
            $id = (int) $doctor->getKey();
            $contexts[$id] = $context;
            $doctorIds[] = $id;
            if ($isPrivate) {
                $privateDoctorIds[] = $id;
            }
        }

        $commonRows = $commonClinicIds === [] ? collect() : DB::table('clinic_pricelists')
            ->whereIn('clinic_id', array_values(array_unique($commonClinicIds)))
            ->get(['clinic_id', 'price'])->groupBy('clinic_id');
        $individualRows = $individualClinicIds === [] ? collect() : DB::table('doctor_pricelists')
            ->whereIn('doctor_id', $doctorIds)
            ->whereIn('clinic_id', array_values(array_unique($individualClinicIds)))
            ->get(['doctor_id', 'clinic_id', 'price'])->groupBy('doctor_id');
        $legacyRows = DB::table('doctor_pricelists')->whereIn('doctor_id', $doctorIds)
            ->whereNull('clinic_id')->get(['doctor_id', 'price'])->groupBy('doctor_id');
        $privateRows = $privateDoctorIds === [] ? collect() : $legacyRows->only($privateDoctorIds);

        foreach ($doctors as $doctor) {
            $id = (int) $doctor->getKey();
            $context = $contexts[$id] ?? ['common' => [], 'individual' => [], 'private' => false];
            $values = collect();
            foreach ($context['common'] as $clinicId) {
                $values = $values->merge($commonRows->get($clinicId, collect())->pluck('price'));
            }
            $doctorRows = $individualRows->get($id, collect());
            if ($context['individual'] !== []) {
                $values = $values->merge($doctorRows->whereIn('clinic_id', $context['individual'])->pluck('price'));
            }
            if ($context['private']) {
                $values = $values->merge($privateRows->get($id, collect())->pluck('price'));
            } elseif ($values->isEmpty() && $context['individual'] !== []) {
                // Keep legacy global doctor prices as a fallback for old individual-mode profiles.
                $values = $values->merge($legacyRows->get($id, collect())->pluck('price'));
            }
            $values = $values->map(static fn ($value): float => (float) $value);
            $doctor->directory_low_price = $values->isNotEmpty() ? $values->min() : null;
            $doctor->directory_high_price = $values->isNotEmpty() ? $values->max() : null;
        }
    }

    public function find(int $id, bool $lock = false): Doctor
    {
        $query = $this->query()->with(['media' => static fn ($media) => $media->where('collection_name', 'photos')]);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    /** Also exposes the selected clinical workplace to callers that need its map coordinates. */
    public function data(Doctor $doctor, ?Clinic &$primary = null): array
    {
        $this->loadWorkplaces($doctor->newCollection([$doctor]));
        [$workplaces, $isPrivate] = $this->workplaces($doctor);
        $schedules = $this->schedules($doctor, $workplaces, $isPrivate);
        $prices = $this->prices($doctor, $workplaces, $isPrivate);
        $photoUrl = $this->photo($doctor);
        $initials = $doctor->initials;
        $primary = null;
        foreach ($doctor->clinicLinks as $link) {
            if ($link->is_primary && ($primary = $workplaces->firstWhere('id', $link->clinic_id))) {
                break;
            }
        }
        if (!$primary && !$isPrivate) {
            $primary = $workplaces->firstWhere('id', $doctor->clinic_id) ?? $workplaces->first();
        }
        [$locations, $contacts, $workPhone] = $this->practiceContacts($doctor, $workplaces, $isPrivate);
        $primaryId = (int) ($primary?->getKey() ?? 0);
        $address = $locations[$primaryId]['address'] ?? '';
        if (isset($locations[$primaryId])) {
            $locations = [$primaryId => $locations[$primaryId]] + $locations;
        }
        $practiceLocations = collect(array_values($locations));

        return compact('isPrivate', 'workplaces', 'contacts', 'schedules', 'prices', 'photoUrl', 'address', 'initials', 'practiceLocations', 'workPhone');
    }

    private function loadWorkplaces(ModelCollection $doctors): void
    {
        $site = static fn ($q) => $q->select(['id', 'name', 'city', 'address', 'timezone', 'pricelist_mode'])->whereNull('deleted_at');
        $doctors->load([
            'clinic' => $site,
            'clinicLinks' => static fn ($q) => $q->select(['id','doctor_id','clinic_id','status','is_primary','started_at','ended_at'])
                ->orderByDesc('is_primary')->orderBy('id'),
            'clinicLinks.clinic' => $site,
        ]);
    }

    private function workplaces(Doctor $doctor): array
    {
        $workplaces = collect();
        $private = false;
        if ($doctor->clinicLinks->isEmpty()) {
            if ((int) $doctor->clinic_id > 0) {
                if ($doctor->clinic) {
                    $workplaces->push($doctor->clinic);
                }
            } else {
                // The existing physician's profile calls a legacy doctor without a clinic a private practice.
                $private = true;
            }
        } else {
            foreach ($doctor->clinicLinks as $link) {
                $site = $link->clinic;
                if ($link->status !== 'active' || !$site) {
                    continue;
                }
                $zone = (int) $site->id === 0
                    ? (trim((string) $doctor->appointment_timezone) ?: config('app.timezone', 'UTC'))
                    : ClinicAppointmentTime::timezone($site);
                if (!in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                    continue;
                }
                if ($this->currentOn($link, now($zone)->toDateString())) {
                    if ((int) $site->id === 0) {
                        $private = true;
                    } else {
                        $workplaces->push($site);
                    }
                }
            }
        }
        return [$workplaces->unique('id')->values(), $private];
    }

    public function photo(Doctor $doctor): ?string
    {
        if ($media = $doctor->getFirstMedia('photos')) {
            return $media->hasGeneratedConversion('webp') ? $media->getUrl('webp') : $media->getUrl();
        }

        // Older public physician cards stored the image directly on doctors.photo.
        $stored = trim((string) $doctor->getRawOriginal('photo'));
        if ($stored === '' || str_starts_with($stored, '//') || preg_match('~[\\\\\x00-\x1f]~', $stored)) {
            return null;
        }
        $parts = parse_url($stored);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
            || !preg_match('~\.(jpe?g|png|webp|avif|gif)$~iD', $parts['path'] ?? '')) {
            return null;
        }
        if (isset($parts['scheme'])) {
            return in_array(strtolower($parts['scheme']), ['http', 'https'], true) && !empty($parts['host']) ? $stored : null;
        }

        $path = ltrim(rawurldecode($parts['path']), '/');
        if (str_contains($path, '\\') || in_array('..', explode('/', $path), true) || preg_match('~[\x00-\x1f]~', $path)) {
            return null;
        }
        if (is_file(public_path($path))) {
            return asset($path);
        }

        $disk = Storage::disk('public');
        $path = preg_replace('~^storage/~', '', $path);

        return $disk->exists($path) ? $disk->url($path) : null;
    }

    private function currentOn($link, string $day): bool
    {
        $start = $link->getRawOriginal('started_at');
        $end = $link->getRawOriginal('ended_at');
        return ($start === null || $start <= $day) && ($end === null || $end >= $day);
    }

    private function practiceContacts(Doctor $doctor, Collection $workplaces, bool $isPrivate): array
    {
        $locations = [];
        foreach ($workplaces as $site) {
            $locations[(int) $site->getKey()] = $this->practiceLocation((int) $site->getKey(), $site->name, $site->city, $site->address);
        }
        if ($isPrivate) {
            $locations[0] = $this->practiceLocation(null, 'Частная практика', $doctor->city, $doctor->address_job);
        }

        $contacts = collect();
        $workPhone = null;
        if ($locations === []) {
            return [$locations, $contacts, $workPhone];
        }

        $offices = ClinicCabinet::query()->whereIn('clinic_id', array_keys($locations))
            ->where('doctor_id', $doctor->getKey())->where('cabinet_type', ClinicCabinet::TYPE_DOCTOR)
            ->with('building:id,clinic_id,number,name,enabled')->orderBy('id')
            ->get(['clinic_id', 'building_id', 'cabinet', 'phone', 'enabled']);
        foreach ($offices as $office) {
            if (!$office->enabled) {
                continue;
            }
            $siteId = (int) $office->clinic_id;
            $building = $office->building;
            if ($office->building_id !== null && (!$building || !$building->enabled || (int) $building->clinic_id !== $siteId)) {
                continue;
            }

            $room = trim((string) $office->cabinet);
            $phone = DirectoryPhone::format($office->phone);
            $locations[$siteId]['offices'][] = [
                'number' => $room,
                'building' => $this->buildingLabel($building),
                'phone' => $siteId === 0 ? null : $phone,
            ];
            if ($phone === null) {
                continue;
            }
            if ($siteId === 0) {
                $locations[0]['privatePhone'] ??= $phone;
            }

            // Preserve the flat phone list for consumers of the earlier directory profile.
            $caption = $room === '' ? 'Телефон кабинета' : 'Кабинет №' . $room;
            $label = $siteId === 0 ? 'Телефон частной практики' : $locations[$siteId]['name'] . ' · ' . $caption;
            $contacts->push($this->phoneRow($label, trim((string) $office->phone)));
        }

        $profileNumber = trim((string) $doctor->phone);
        if ($offices->isEmpty() && $profileNumber !== '') {
            // Match the profile editor: an assigned cabinet takes ownership of the phone field.
            $assignment = ClinicCabinet::query()->where('doctor_id', $doctor->getKey());
            if ((int) $doctor->clinic_id > 0) {
                $assignment->where('clinic_id', $doctor->clinic_id);
            }
            if (!$assignment->exists()) {
                $phone = DirectoryPhone::format($profileNumber);
                if ($isPrivate) {
                    $locations[0]['privatePhone'] = $phone;
                } else {
                    $workPhone = $phone;
                }
                $contacts->push($this->phoneRow($isPrivate ? 'Телефон частной практики' : 'Рабочий телефон', $profileNumber));
            }
        }

        return [$locations, $contacts->unique(fn ($phone) => $phone['label'] . '|' . $phone['number'])->values(), $workPhone];
    }

    private function practiceLocation(?int $id, ?string $name, ?string $city, ?string $address): array
    {
        $address = trim((string) $address);
        $city = trim((string) $city);
        if ($address !== '' && $city !== '' && mb_stripos($address, $city) === false) {
            $address = $city . ', ' . $address;
        }
        return ['clinic_id' => $id, 'name' => (string) $name, 'address' => $address, 'offices' => [], 'privatePhone' => null];
    }

    private function buildingLabel(?ClinicBuilding $building): ?string
    {
        if (!$building) {
            return null;
        }
        $number = trim((string) $building->number);
        $name = trim((string) $building->name);
        if ($number === '') {
            return $name === '' ? null : $name;
        }
        $label = 'Корпус №' . $number;
        return $name !== '' && mb_strtolower($name) !== mb_strtolower($label) ? $label . ' — ' . $name : $label;
    }

    private function phoneRow(string $label, string $number): array
    {
        $digits = preg_replace('/\D+/', '', $number);
        $href = preg_match('/^\+?[\d\s().-]+$/D', $number) && strlen($digits) >= 3 && strlen($digits) <= 15
            ? 'tel:' . (str_starts_with($number, '+') ? '+' : '') . $digits : null;

        return compact('label', 'number', 'href');
    }

    private function schedules(Doctor $doctor, Collection $workplaces, bool $isPrivate): Collection
    {
        $sites = $workplaces->keyBy('id');
        $ids = $sites->keys();
        if ($isPrivate) {
            $ids->push(0);
        }
        $groups = EmployeeWorkSchedule::query()->forDoctor((int) $doctor->getKey())->whereIn('clinic_id', $ids)
            ->where('enabled', true)->whereBetween('day_number', [1, 7])->orderBy('day_number')
            ->get(['clinic_id', 'day_number', 'start_time', 'end_time'])->groupBy('clinic_id');
        $result = collect();
        foreach ($ids as $id) {
            $days = [];
            foreach ($groups->get($id, collect()) as $period) {
                $start = DoctorAppointmentIntervals::parseClock($period->start_time);
                $end = DoctorAppointmentIntervals::parseClock($period->end_time);
                if ($start === null || $end === null || $start >= $end) {
                    continue;
                }
                $days[] = [
                    'day' => EmployeeWorkSchedule::DAYS[(int) $period->day_number]['label'],
                    'hours' => DoctorAppointmentIntervals::formatClock($start) . '–' . DoctorAppointmentIntervals::formatClock($end),
                ];
            }
            if ($days !== []) {
                $site = $sites->get($id);
                $result->push([
                    'label' => $site?->name ?? 'Частная практика',
                    'timezone' => $site ? ClinicAppointmentTime::timezone($site) : DoctorAppointmentTimezone::resolve($doctor),
                    'days' => $days,
                ]);
            }
        }
        return $result;
    }

    private function prices(Doctor $doctor, Collection $workplaces, bool $isPrivate): Collection
    {
        $result = collect();

        if ($isPrivate) {
            $privateRows = $doctor->pricelists()
                ->whereNull('clinic_id')
                ->orderBy('group')->orderBy('name')->orderBy('id')
                ->get(['group', 'name', 'price', 'discount_price']);
            $result = $result->concat($this->mapPriceRows($privateRows, 'Частная практика'));
        }

        $hasIndividualWorkplace = false;
        foreach ($workplaces as $workplace) {
            if ($workplace->pricelist_mode === Clinic::PRICELIST_MODE_COMMON) {
                $rows = $workplace->pricelists()
                    ->orderBy('group')->orderBy('name')->orderBy('id')
                    ->get(['group', 'name', 'price', 'discount_price']);
            } else {
                $hasIndividualWorkplace = true;
                $rows = $doctor->pricelists()
                    ->where('clinic_id', $workplace->getKey())
                    ->orderBy('group')->orderBy('name')->orderBy('id')
                    ->get(['group', 'name', 'price', 'discount_price']);
            }

            $result = $result->concat($this->mapPriceRows($rows, (string) $workplace->name));
        }

        // Preserve old global doctor prices as a fallback only for legacy individual-mode profiles.
        // A clinic in common mode controls its own active prices and must not expose stale doctor prices.
        if (!$isPrivate && $result->isEmpty() && $hasIndividualWorkplace) {
            $legacyRows = $doctor->pricelists()
                ->whereNull('clinic_id')
                ->orderBy('group')->orderBy('name')->orderBy('id')
                ->get(['group', 'name', 'price', 'discount_price']);
            $result = $result->concat($this->mapPriceRows($legacyRows, null));
        }

        return $result->values();
    }

    private function mapPriceRows(Collection $rows, ?string $workplace): Collection
    {
        return $rows->map(static fn ($item): array => [
            'workplace' => $workplace,
            'group' => $item->group,
            'name' => $item->name,
            'price' => (int) $item->price,
            'discount_price' => (int) $item->discount_price,
        ]);
    }
}
