<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Services\ClinicSettingsEntry;
use Illuminate\View\View;

abstract class SettingsBaseController extends Controller
{
    protected function settingsLayoutData(): array
    {
        $doctor = auth()->user()?->doctor;
        $clinic = request()->attributes->get(ClinicSettingsEntry::REQUEST_CLINIC);
        $isPrivatePractice = !$clinic && $doctor && !$doctor->clinic_id;
        $clinic ??= $doctor?->clinic;
        $clinicType = (string) ($clinic?->clinic_type ?: 'outpatient');
        $isInpatient = !$isPrivatePractice && $clinicType === 'inpatient';

        if ($isPrivatePractice) {
            $contextLabel = 'Частная практика';
            $contextIcon = 'bi-person-badge';
        } elseif ($isInpatient) {
            $contextLabel = 'Стационар';
            $contextIcon = 'bi-hospital';
        } else {
            $contextLabel = 'Амбулатория';
            $contextIcon = 'bi-hospital';
        }

        return [
            'settingsDoctor' => $doctor,
            'settingsIsPrivatePractice' => $isPrivatePractice,
            'settingsClinicType' => $clinicType,
            'settingsIsInpatient' => $isInpatient,
            'settingsContextLabel' => $contextLabel,
            'settingsContextIcon' => $contextIcon,
            'showPricelistNavigation' => $isPrivatePractice
                || auth()->user()?->hasAnyRole(['clinic_admin', 'admins']),
            'pricelistNavigationParameters' => $clinic instanceof \App\Models\Clinic
                ? ['clinic_id' => (int) $clinic->getKey()]
                : ((int) ($doctor?->clinic_id ?? 0) > 0 ? ['clinic_id' => (int) $doctor->clinic_id] : []),
        ];
    }

    protected function settingsView(
        string $view,
        array $data = []
    ): View {
        return view(
            $view,
            array_merge(
                $this->settingsLayoutData(),
                $data
            )
        );
    }
}
