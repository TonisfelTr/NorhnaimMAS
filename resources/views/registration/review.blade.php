@include('registration.staff-review-workspace', app(\App\View\RegistrationReviewPresentation::class)->present(
    $applications,
    $fields,
    $platform,
    $managedClinics->isNotEmpty(),
    $platformRechecks ?? [],
    $clinicDecisions ?? [],
    $laboratories,
    auth()->user()
))
