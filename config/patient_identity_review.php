<?php

return [
    // Separate opt-in. Do not assign new permissions implicitly.
    'enabled' => env('PATIENT_IDENTITY_REVIEW_ENABLED', false),
    'management_enabled' => env('PATIENT_IDENTITY_REVIEW_MANAGEMENT_ENABLED', false),
];
