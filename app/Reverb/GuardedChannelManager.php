<?php

declare(strict_types=1);

namespace App\Reverb;

use App\Support\RealtimeSubscriptionAccess;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Events\ChannelCreated;
use Laravel\Reverb\Protocols\Pusher\Channels\Channel;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;

/** Keep unprotected Reverb channels on the original implementation. */
final class GuardedChannelManager extends ArrayChannelManager
{
    public function findOrCreate(string $channelName): Channel
    {
        if (!RealtimeSubscriptionAccess::protects($channelName)) return parent::findOrCreate($channelName);
        $existing = $this->find($channelName);
        if ($existing !== null) return $existing;
        $guarded = new GuardedPrivateChannel($channelName);
        $this->applications[$this->app()->id()][$channelName] = $guarded;
        ChannelCreated::dispatch($guarded);
        return $guarded;
    }

    public function sweep(): void
    {
        foreach (app(ApplicationProvider::class)->all() as $application) {
            foreach ($this->for($application)->all() as $channel) {
                if ($channel instanceof GuardedPrivateChannel) $channel->pruneRevoked();
            }
        }
    }
}
