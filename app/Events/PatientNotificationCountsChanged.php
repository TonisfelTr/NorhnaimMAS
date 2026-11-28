<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\User;
use App\Support\RealtimeChannelAccess;
use Illuminate\Broadcasting\InteractsWithBroadcasting;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** Only numeric counters are broadcast; never send medical data in WS events. */
final class PatientNotificationCountsChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets;
    use InteractsWithBroadcasting;

    public function __construct(
        public readonly int $userId,
        public readonly int $unreadCount,
        public readonly int $readCount,
    ) {
        // Existing NORHNAIM Reverb server, independent from the default broadcast driver.
        $this->broadcastVia('reverb');
    }

    public function broadcastOn(): array
    {
        // Re-check at actual broadcast time, including direct event dispatch.
        // Returning no channels stops Laravel before it invokes the broadcaster.
        $user = $this->userId > 0 ? User::query()->find($this->userId) : null;

        if (!$user || !RealtimeChannelAccess::patient($user, $this->userId)) {
            return [];
        }

        return [new PrivateChannel('patient.notifications.' . $this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'patient.notifications.counts.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'unread' => $this->unreadCount,
            'read' => $this->readCount,
        ];
    }
}
