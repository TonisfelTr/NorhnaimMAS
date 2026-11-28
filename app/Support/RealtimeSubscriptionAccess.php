<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Banned;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Exact wire channel names and a durable authorization version shared by HTTP and Reverb. */
final class RealtimeSubscriptionAccess
{
    public static function protects(string $channel): bool
    {
        return str_starts_with($channel, 'private-patient.notifications.')
            || str_starts_with($channel, 'private-laboratory.clinic.')
            || str_starts_with($channel, 'private-App.Models.User.');
    }

    public static function owner(string $channel): ?string
    {
        if (preg_match('/^private-(?:patient\.notifications\.|App\.Models\.User\.)([1-9][0-9]{0,18})$/D', $channel, $m)) {
            return $m[1];
        }
        if (preg_match('/^private-laboratory\.clinic\.([1-9][0-9]{0,18})\.user\.([1-9][0-9]{0,18})$/D', $channel, $m)) {
            return $m[2];
        }
        return null;
    }

    private static function revision(string $id): string
    {
        return (string) (DB::table('realtime_access_revisions')->where('user_id', $id)->value('revision') ?? 0);
    }

    /** @return array{revision: string, valid_before: ?int}|null */
    public static function snapshot(string $channel): ?array
    {
        $id = self::owner($channel);
        if ($id === null || (strlen($id) === 19 && strcmp($id, '9223372036854775807') > 0)) return null;
        $now = Carbon::now(config('app.timezone'));
        $revision = self::revision($id);
        $user = User::query()->with('roles')->find($id);
        if (!$user) return null;

        $allowed = match (true) {
            str_starts_with($channel, 'private-patient.notifications.') => RealtimeChannelAccess::patient($user, $id),
            str_starts_with($channel, 'private-App.Models.User.') => RealtimeChannelAccess::personal($user, $id),
            preg_match('/^private-laboratory\.clinic\.([1-9][0-9]{0,18})\.user\./', $channel, $m) === 1
                => RealtimeChannelAccess::laboratoryRecipient($user, $m[1], $id),
            default => false,
        };
        if (!$allowed) return null;

        // A scheduled ban must invalidate the old subscription even when it
        // begins AND expires between two deliveries or periodic inspections.
        $start = Banned::query()->where('user_id', $id)
            ->where('from', '>', $now->toDateTimeString())->min('from');
        $before = $start === null ? null : Carbon::parse($start, config('app.timezone'))->getTimestamp();
        if ($revision !== self::revision($id)) return null;
        return ['revision' => $revision, 'valid_before' => $before];
    }

    public static function isCurrent(string $channel, array $snapshot): bool
    {
        if (!isset($snapshot['revision']) || !array_key_exists('valid_before', $snapshot)) return false;
        if ($snapshot['valid_before'] !== null && now()->getTimestamp() >= (int) $snapshot['valid_before']) return false;
        $current = self::snapshot($channel);
        return $current !== null && $current['revision'] === (string) $snapshot['revision'];
    }
}
