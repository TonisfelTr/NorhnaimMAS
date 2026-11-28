<?php

namespace App\Filament\Support;

use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ModerationFormData
{
    public static function forCreate(array $data): array
    {
        abort_unless(RegistrationDirectoryAccess::isPlatformAdmin(), 403);

        $validated = Validator::make($data, [
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'rule_id' => ['required', 'integer', Rule::exists((new \App\Models\Rule())->getTable(), 'id')],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        $validated['admin_id'] = Filament::auth()->id();
        $validated = self::normalizePeriod($validated);

        return $validated;
    }

    public static function forUpdate(array $data): array
    {
        abort_unless(RegistrationDirectoryAccess::isPlatformAdmin(), 403);

        // Target and original author are immutable, regardless of form state.
        $validated = Validator::make($data, [
            'rule_id' => ['required', 'integer', Rule::exists((new \App\Models\Rule())->getTable(), 'id')],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        $validated = self::normalizePeriod($validated);

        return $validated;
    }

    private static function normalizePeriod(array $data): array
    {
        $zone = config('app.timezone');
        $data['from'] = Carbon::parse($data['from'], $zone)->startOfDay()->toDateTimeString();
        $data['to'] = empty($data['to']) ? null
            : Carbon::parse($data['to'], $zone)->endOfDay()->toDateTimeString();

        return $data;
    }
}
