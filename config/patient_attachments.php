<?php

return [
    // Do not publish the workflow before migrations, full regression and UI review.
    'enabled' => env('PATIENT_ATTACHMENTS_ENABLED', false),
    // Independent gate: self-detachment requires a separate operational review.
    'detachment_enabled' => env('PATIENT_ATTACHMENTS_DETACHMENT_ENABLED', false),
];
