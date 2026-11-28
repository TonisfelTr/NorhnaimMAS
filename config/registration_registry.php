<?php

return [
    // Local comparison and documented manual review only. No external API call.
    'enabled' => env('REGISTRATION_REGISTRY_REVIEW_ENABLED', false),
    // Enable only after the registry review interface and staff process have been tested.
    'approval_required' => env('REGISTRATION_REGISTRY_APPROVAL_REQUIRED', false),
    // Strict local-document gate for new bookings through the covered scheduling services.
    'booking_eligibility_required' => env('REGISTRATION_REGISTRY_BOOKING_ELIGIBILITY_REQUIRED', false),
    // Controls administrative UI only. Persisted booking holds are enforced independently.
    'booking_hold_management_enabled' => env('REGISTRATION_REGISTRY_BOOKING_HOLD_MANAGEMENT_ENABLED', false),
    // Management UI only; existing clinical holds remain enforced.
    'clinical_hold_management_enabled' => env('REGISTRATION_REGISTRY_CLINICAL_HOLD_MANAGEMENT_ENABLED', false),
    'accreditation_renewal_enabled' => env('REGISTRATION_REGISTRY_ACCREDITATION_RENEWAL_ENABLED', false),
    'license_renewal_enabled' => env('REGISTRATION_REGISTRY_LICENSE_RENEWAL_ENABLED', false),
    'monitoring_enabled' => env('REGISTRATION_REGISTRY_MONITORING_ENABLED', false),
    'monitoring_notifications_enabled' => env('REGISTRATION_REGISTRY_MONITORING_NOTIFICATIONS_ENABLED', false),
    'archive_enabled' => env('REGISTRATION_REGISTRY_SERVER_ARCHIVE_ENABLED', false),
    // Server-provisioned files only; never configure this in a public or upload directory.
    'archive_directory' => storage_path('app/private/fns-registry'),
];
