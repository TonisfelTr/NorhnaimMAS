<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return $user instanceof \App\Models\User
        && \App\Support\RealtimeChannelAccess::personal($user, $id);
});

require __DIR__ . '/laboratory-channels.php';
