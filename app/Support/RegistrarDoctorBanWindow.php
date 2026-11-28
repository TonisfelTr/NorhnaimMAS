<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Banned;
use App\Models\Doctor;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Booking availability only. The account authorization rules remain in Banned. */
final class RegistrarDoctorBanWindow
{
    public const UNAVAILABLE = 'Этот интервал уже недоступен. Обновите расписание.';

    public static function eligibleDoctors(Builder $query, int $clinicId, string $date): Builder
    {
        $zone = ClinicAppointmentTime::timezone($clinicId);
        $start = self::localStart($date, '00:00', $zone);
        $lastSecond = $start->modify('+1 day')->modify('-1 second');

        // An active account ban forbids creating a new booking now, even for
        // a later date. Soft-deleted bans are excluded by the model scope.
        $active = Banned::query()->active()->whereColumn('banned.user_id', 'doctors.user_id');
        // Only hide a future day when one ban covers the entire clinic-local
        // day. Partially covered days are handled at the slot level below.
        $wholeDay = Banned::query()->whereColumn('banned.user_id', 'doctors.user_id')
            ->where('from', '<=', self::storageTime($start))
            ->where(static fn (Builder $q) => $q->whereNull('to')
                ->orWhere('to', '>=', self::storageTime($lastSecond)));

        return $query->whereNotExists($active->toBase())->whereNotExists($wholeDay->toBase());
    }

    /** @param list<string> $slots Local H:i strings, as returned by availability. */
    public static function filterSlots(Doctor $doctor, string $date, string $timezone, array $slots, int $duration): array
    {
        if ($slots === [] || $doctor->user_id === null) {
            return $slots;
        }
        if (Banned::isActiveFor($doctor->user_id)) {
            return [];
        }

        $windows = [];
        foreach ($slots as $slot) {
            try {
                $start = self::localStart($date, $slot, $timezone);
            } catch (ValidationException) {
                // Never offer an invalid local time (e.g. a DST gap).
                continue;
            }
            $windows[] = [$slot, self::storageTime($start), self::storageTime(self::end($start, $duration))];
        }
        if ($windows === []) {
            return [];
        }
        // One bounded query instead of an additional query per slot.
        $bans = self::overlapping((int) $doctor->user_id,
            min(array_column($windows, 1)), max(array_column($windows, 2)))
            ->get(['from', 'to']);
        $available = [];
        foreach ($windows as [$slot, $from, $until]) {
            $blocked = $bans->contains(static function (Banned $ban) use ($from, $until): bool {
                // Compare normalized wall-clock strings in the same timezone
                // as Banned::scopeActive and moderation date storage.
                $banFrom = (string) $ban->getRawOriginal('from');
                $banTo = $ban->getRawOriginal('to');
                return $banFrom < $until && ($banTo === null || (string) $banTo >= $from);
            });
            if (!$blocked) {
                $available[] = $slot;
            }
        }
        return $available;
    }

    public static function assertAllowed(Doctor $doctor, DateTimeInterface $start, int $duration): void
    {
        if ($doctor->user_id === null) {
            return;
        }
        if (Banned::isActiveFor($doctor->user_id) || self::overlapping((int) $doctor->user_id,
            self::storageTime($start), self::storageTime(self::end($start, $duration)))->exists()) {
            throw ValidationException::withMessages(['appointment_datetime' => self::UNAVAILABLE]);
        }
    }

    private static function overlapping(int $userId, string $from, string $until): Builder
    {
        // Booking intervals are half-open; ban endpoints are inclusive.
        return Banned::query()->where('user_id', $userId)->where('from', '<', $until)
            ->where(static fn (Builder $q) => $q->whereNull('to')->orWhere('to', '>=', $from));
    }

    private static function localStart(string $date, string $clock, string $timezone): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface(
            ClinicAppointmentTime::parseLocalInTimezone($date.'T'.$clock, $timezone)
        );
    }

    private static function end(DateTimeInterface $start, int $duration): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($start)->setTimestamp($start->getTimestamp() + $duration * 60);
    }

    private static function storageTime(DateTimeInterface $instant): string
    {
        return DateTimeImmutable::createFromInterface($instant)
            ->setTimezone(new DateTimeZone((string) config('app.timezone')))->format('Y-m-d H:i:s');
    }
}
