<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Clinic;
use App\Services\ClinicSettingsEntry;

/** Reuse the installed clinic form rules with the clinic authorized by the route. */
class ScopedClinicSettingsUpdateRequest extends ClinicSettingsUpdateRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get(ClinicSettingsEntry::REQUEST_CLINIC) instanceof Clinic;
    }
}
