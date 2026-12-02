<?php

declare(strict_types=1);

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ClinicPricelist;
use App\Models\DoctorPricelist;
use App\Services\DoctorPricelistAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DoctorPricelistController extends SettingsBaseController
{
    public function index(Request $request, DoctorPricelistAccess $access): View
    {
        $context = $access->context($request);
        $items = $this->scopeQuery($context)
            ->orderBy('group')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $navigationParameters = $this->navigationParameters($context);
        $showDoctorWorkspaceLinks = $request->user()->hasRole('doctors')
            || ($context['canManageAll']
                && $request->user()->doctor !== null
                && $request->user()->hasRole('admins'));

        return $this->settingsView('doctors.settings.pricelist', [
            ...$context,
            'items' => $items,
            'showDoctorWorkspaceLinks' => $showDoctorWorkspaceLinks,
            'showPricelistNavigation' => $context['isPrivatePractice'] || $context['canManageAll'],
            'pricelistNavigationParameters' => $navigationParameters,
            'pricelistTitle' => $context['isPrivatePractice']
                ? 'Прайс-лист частной практики'
                : ($context['mode'] === Clinic::PRICELIST_MODE_COMMON
                    ? 'Общий прайс-лист клиники'
                    : 'Индивидуальный прайс врача'),
        ]);
    }

    public function save(Request $request, DoctorPricelistAccess $access): RedirectResponse
    {
        $context = $access->context($request);
        abort_unless($context['canEdit'], 403);

        $data = $request->validate([
            'clinic_id' => ['nullable', 'integer', 'min:1'],
            'doctor_id' => ['nullable', 'integer', 'min:1'],
            'items' => ['sometimes', 'array', 'max:300'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.group' => ['nullable', 'string', 'max:120'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.price' => ['required', 'integer', 'min:0', 'max:999999999'],
            'items.*.discount_price' => ['nullable', 'integer', 'min:0', 'max:999999999'],
        ], [
            'items.*.name.required' => 'Укажите название каждой услуги или удалите пустую строку.',
            'items.*.price.required' => 'Укажите стоимость каждой услуги.',
            'items.*.price.integer' => 'Стоимость должна быть целым числом в рублях.',
            'items.*.discount_price.integer' => 'Цена со скидкой должна быть целым числом в рублях.',
        ]);

        $rows = $data['items'] ?? [];
        $submittedIds = collect($rows)
            ->pluck('id')
            ->filter(static fn ($id): bool => $id !== null && $id !== '')
            ->map(static fn ($id): int => (int) $id);

        abort_if($submittedIds->count() !== $submittedIds->unique()->count(), 422, 'Одна и та же строка прайса передана несколько раз.');

        DB::transaction(function () use ($context, $rows): void {
            $existing = $this->scopeQuery($context)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $modelClass = $context['scope'] === 'clinic_common'
                ? ClinicPricelist::class
                : DoctorPricelist::class;

            $savedIds = [];

            foreach ($rows as $row) {
                $id = isset($row['id']) && $row['id'] !== '' ? (int) $row['id'] : null;
                if ($id !== null) {
                    $item = $existing->get($id);
                    abort_unless($item instanceof $modelClass, 404);
                } else {
                    $item = new $modelClass();
                }

                if ($context['scope'] === 'clinic_common') {
                    $item->clinic_id = (int) $context['clinic']->getKey();
                } else {
                    $item->doctor_id = (int) $context['selectedDoctor']->getKey();
                    $item->clinic_id = $context['clinic'] instanceof Clinic
                        ? (int) $context['clinic']->getKey()
                        : null;
                }

                $group = trim((string) ($row['group'] ?? ''));
                $item->group = $group !== '' ? $group : null;
                $item->name = trim((string) $row['name']);
                $item->price = (int) $row['price'];
                $item->discount_price = (int) ($row['discount_price'] ?? 0);
                $item->save();

                $savedIds[] = (int) $item->getKey();
            }

            $deleteQuery = $this->scopeQuery($context);
            if ($savedIds !== []) {
                $deleteQuery->whereNotIn('id', $savedIds)->delete();
            } else {
                $deleteQuery->delete();
            }
        }, 3);

        return redirect()
            ->route('doctors.settings.pricelist', $this->navigationParameters($context))
            ->with('success', 'Прайс-лист сохранён.');
    }

    public function updateMode(Request $request, DoctorPricelistAccess $access): RedirectResponse
    {
        $context = $access->context($request);
        abort_unless($context['clinic'] instanceof Clinic && $context['canManageAll'], 403);

        $data = $request->validate([
            'clinic_id' => ['required', 'integer', 'min:1'],
            'pricelist_mode' => [
                'required',
                Rule::in([
                    Clinic::PRICELIST_MODE_COMMON,
                    Clinic::PRICELIST_MODE_INDIVIDUAL,
                ]),
            ],
        ]);

        DB::transaction(function () use ($context, $data): void {
            $clinic = Clinic::query()
                ->whereKey($context['clinic']->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Switching the active mode never deletes or rewrites either price list.
            $clinic->pricelist_mode = $data['pricelist_mode'];
            $clinic->save();
        }, 3);

        $parameters = ['clinic_id' => (int) $context['clinic']->getKey()];

        return redirect()
            ->route('doctors.settings.pricelist', $parameters)
            ->with('success', 'Режим формирования прайса изменён. Сохранённые цены обоих режимов сохранены.');
    }

    private function scopeQuery(array $context): Builder
    {
        if ($context['scope'] === 'clinic_common') {
            return ClinicPricelist::query()
                ->where('clinic_id', $context['clinic']->getKey());
        }

        $query = DoctorPricelist::query()
            ->where('doctor_id', $context['selectedDoctor']->getKey());

        if ($context['clinic'] instanceof Clinic) {
            return $query->where('clinic_id', $context['clinic']->getKey());
        }

        return $query->whereNull('clinic_id');
    }

    private function navigationParameters(array $context): array
    {
        $parameters = [];
        if ($context['clinic'] instanceof Clinic) {
            $parameters['clinic_id'] = (int) $context['clinic']->getKey();
        }
        if (
            $context['mode'] === Clinic::PRICELIST_MODE_INDIVIDUAL
            && $context['canManageAll']
            && $context['selectedDoctor'] !== null
        ) {
            $parameters['doctor_id'] = (int) $context['selectedDoctor']->getKey();
        }

        return $parameters;
    }
}
