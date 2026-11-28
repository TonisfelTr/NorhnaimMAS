<?php

namespace App\Events;

use App\Models\User;
use App\Support\RealtimeChannelAccess;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A deliberately small notification. Never broadcast patient names, diagnoses,
 * laboratory values or other protected medical information.
 *
 * Resolve recipients at broadcast execution time, not at dispatch time.
 */
final class LaboratoryResearchChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    // Independent fast queue: slow LLM jobs in the RabbitMQ default queue
    // must not delay laboratory notifications.
    public string $connection = 'redis';
    public string $queue = 'laboratory-broadcasts';

    public function __construct(
        private readonly int $clinicId,
        private readonly int $researchId,
        private readonly string $change,
    ) {
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        if ($this->clinicId <= 0) {
            return [];
        }

        $clinicId = (string) $this->clinicId;
        $channels = [];

        // The queued event retains its original serialized fields. Resolve all
        // recipients afresh when the broadcast job runs, including old jobs.
        $users = User::query()
            ->where('laboratory_clinic_id', $this->clinicId)
            ->with('roles')
            ->lazyById(100);

        foreach ($users as $user) {
            $userId = (string) $user->getKey();
            if (RealtimeChannelAccess::laboratoryRecipient($user, $clinicId, $userId)) {
                $channels[] = new PrivateChannel('laboratory.clinic.' . $clinicId . '.user.' . $userId);
            }
        }

        // Laravel BroadcastEvent skips the broadcaster when channels is empty.
        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'laboratory.research.changed';
    }

    /** @return array{change: string} */
    public function broadcastWith(): array
    {
        // The client fetches the authorized list over HTTP. The research ID
        // is intentionally not sent; retain the constructor field for queue compatibility.
        return ['change' => $this->change];
    }
}
