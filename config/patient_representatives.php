<?php

return [
    // Enables the separate verification service, not access to a child's medical records.
    'verification_enabled' => env('PATIENT_REPRESENTATIVE_VERIFICATION_ENABLED', false),
    // Separate opt-in pilot; no medical access and no support for other authority types.
    'guardianship_enabled' => env('PATIENT_REPRESENTATIVE_GUARDIANSHIP_ENABLED', false),
    // Neutral parent verification, only with the current birth certificate naming the parent.
    'adoption_enabled' => env('PATIENT_REPRESENTATIVE_ADOPTION_ENABLED', false),
    'passport_renewal_enabled' => env('PATIENT_REPRESENTATIVE_PASSPORT_RENEWAL_ENABLED', false),
    'hold_review_enabled' => env('PATIENT_REPRESENTATIVE_HOLD_REVIEW_ENABLED', false),
    // Minimal identity summary only; no clinical disclosure, booking or impersonation.
    'cabinet_enabled' => env('PATIENT_REPRESENTATIVE_CABINET_ENABLED', false),
];
