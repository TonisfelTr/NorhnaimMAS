<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** One successful HTTP authorization grants one subscribe on one socket. */
final class RealtimeSubscriptionGrant
{
    public static function validSocket(string $socket): bool
    {
        return preg_match('/^[0-9]{1,20}\.[0-9]{1,20}$/D', $socket) === 1;
    }

    private static function key(string $app, string $socket, string $channel): string
    {
        return hash('sha256', json_encode([$app, $socket, $channel], JSON_THROW_ON_ERROR));
    }

    public static function issue(string $app, string $socket, string $channel, string $userId): bool
    {
        if ($app === '' || !self::validSocket($socket) || RealtimeSubscriptionAccess::owner($channel) !== $userId) return false;
        $snapshot = RealtimeSubscriptionAccess::snapshot($channel);
        if ($snapshot === null) return false;
        $now = now()->getTimestamp();
        if ($snapshot['valid_before'] !== null && $snapshot['valid_before'] <= $now) return false;
        DB::table('realtime_subscription_grants')->where('expires_at', '<=', $now)->delete();
        DB::table('realtime_subscription_grants')->upsert([[
            'grant_key' => self::key($app, $socket, $channel),
            'revision' => $snapshot['revision'],
            'valid_before' => $snapshot['valid_before'],
            'expires_at' => $now + 90,
        ]], ['grant_key'], ['revision', 'valid_before', 'expires_at']);
        return true;
    }

    /** Atomic consumption: a captured Pusher signature cannot be replayed without a new HTTP grant. */
    public static function consume(string $app, string $socket, string $channel): ?array
    {
        if ($app === '' || !self::validSocket($socket)) return null;
        $row = DB::transaction(static function () use ($app, $socket, $channel) {
            $key = self::key($app, $socket, $channel);
            $row = DB::table('realtime_subscription_grants')->where('grant_key', $key)->lockForUpdate()->first();
            if ($row) DB::table('realtime_subscription_grants')->where('grant_key', $key)->delete();
            return $row;
        });
        if (!$row || (int) $row->expires_at <= now()->getTimestamp()) return null;
        $snapshot = ['revision' => (string) $row->revision, 'valid_before' => $row->valid_before === null ? null : (int) $row->valid_before];
        return RealtimeSubscriptionAccess::isCurrent($channel, $snapshot) ? $snapshot : null;
    }
}
