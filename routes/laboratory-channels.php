<?php

use App\Models\User;
use App\Support\RealtimeChannelAccess;
use Illuminate\Support\Facades\Broadcast;

// Never authorize the obsolete shared channel, including stale clients.
Broadcast::channel(
    'laboratory.clinic.{clinicId}',
    static function (User $user, string $clinicId): bool {
        return false;
    },
    ['guards' => ['web']]
);

// A user may subscribe only to their own channel in the assigned clinic.
Broadcast::channel(
    'laboratory.clinic.{clinicId}.user.{userId}',
    static function (User $user, string $clinicId, string $userId): bool {
        return RealtimeChannelAccess::laboratoryRecipient($user, $clinicId, $userId);
    },
    ['guards' => ['web']]
);
