<?php

return [
    // Never enable on a deployment accessible to untrusted clients.
    'dusk_enabled' => env('DUSK_HTTP_AUTH_ENABLED', false),
];
