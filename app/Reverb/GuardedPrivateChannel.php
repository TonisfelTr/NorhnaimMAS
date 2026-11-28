<?php

declare(strict_types=1);

namespace App\Reverb;

use App\Support\RealtimeSubscriptionAccess;
use App\Support\RealtimeSubscriptionGrant;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Channels\PrivateChannel;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Exceptions\ConnectionUnauthorized;
use Throwable;

/** Reverb 1.12.0 extension: gate before any application data reaches a protected socket. */
final class GuardedPrivateChannel extends PrivateChannel
{
    private array $snapshots = [];

    public function subscribe(Connection $connection, ?string $auth = null, ?string $data = null): void
    {
        if ($auth === null || $data !== null && $data !== '') throw new ConnectionUnauthorized;
        // Validate the native signature before consuming a server-side grant.
        $this->verify($connection, $auth, null);
        try {
            $snapshot = RealtimeSubscriptionGrant::consume($connection->app()->id(), $connection->id(), $this->name());
        } catch (Throwable $e) {
            report($e);
            $snapshot = null;
        }
        if ($snapshot === null) {
            $this->revoke($connection);
            throw new ConnectionUnauthorized;
        }
        parent::subscribe($connection, $auth, null);
        $this->snapshots[$connection->id()] = $snapshot;
    }

    public function unsubscribe(Connection $connection): void
    {
        unset($this->snapshots[$connection->id()]);
        parent::unsubscribe($connection);
    }

    private function current(Connection $connection): bool
    {
        try {
            $snapshot = $this->snapshots[$connection->id()] ?? null;
            return is_array($snapshot) && RealtimeSubscriptionAccess::isCurrent($this->name(), $snapshot);
        } catch (Throwable $e) {
            // Database unavailable or schema missing: fail closed, never send payload.
            report($e);
            return false;
        }
    }

    private function revoke(Connection $connection): void
    {
        try {
            app(ChannelManager::class)->for($connection->app())->unsubscribeFromAll($connection);
        } finally {
            $connection->disconnect();
        }
    }

    public function pruneRevoked(): void
    {
        foreach ($this->connections() as $subscription) {
            $connection = $subscription->connection();
            if (!$this->current($connection)) $this->revoke($connection);
        }
    }

    public function broadcast(array $payload, ?Connection $except = null): void
    {
        $message = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($this->connections() as $subscription) {
            $connection = $subscription->connection();
            if (!$this->current($connection)) {
                $this->revoke($connection);
                continue;
            }
            if ($except?->id() !== $connection->id()) $subscription->send($message);
        }
    }

    public function broadcastToAll(array $payload): void
    {
        $this->broadcast($payload);
    }
}
