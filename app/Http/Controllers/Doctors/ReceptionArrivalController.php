<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Models\RegistryRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReceptionArrivalController extends Controller
{
    public function confirm(Request $request, int $registryRecord): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 403);

        $record = RegistryRecord::query()->withTrashed()->findOrFail($registryRecord);
        \App\Support\ReceptionRecordAccess::assertAllowed($user, $record);

        if ($record->deleted_at !== null) {
            throw ValidationException::withMessages([
                'appointment' => 'Нельзя подтвердить явку по отменённой записи.',
            ]);
        }

        if (($record->appointment_format ?: 'in_person') === 'telemedicine') {
            throw ValidationException::withMessages([
                'appointment' => 'Для телемедицинской записи используется факт подключения, а не физическая явка.',
            ]);
        }

        $rawDate = $record->getRawOriginal('for_datetime') ?: $record->for_datetime;
        if (!$rawDate) {
            throw ValidationException::withMessages([
                'appointment' => 'У записи не указаны дата и время приёма.',
            ]);
        }

        try {
            $appointmentDate = Carbon::parse($rawDate);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'appointment' => 'Не удалось определить дату записи.',
            ]);
        }

        $arrivalAvailableAt = $appointmentDate->copy()->subHour();

        if (now()->lt($arrivalAvailableAt)) {
            throw ValidationException::withMessages([
                'appointment' => sprintf(
                    'Подтвердить явку можно не раньше чем за 1 час до приёма (%s).',
                    $arrivalAvailableAt->format('d.m.Y H:i')
                ),
            ]);
        }

        if (!$record->appointment) {
            $record->appointment = true;
            $record->save();
        }

        return back()->with(
            'success',
            'Пациент пришёл. Консультация отмечена как состоявшаяся.'
        );
    }
}
