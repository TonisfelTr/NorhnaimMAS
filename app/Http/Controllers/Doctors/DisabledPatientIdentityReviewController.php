<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;

/** Deny-only compatibility endpoints. No model binding, lookup or rendering. */
final class DisabledPatientIdentityReviewController extends Controller
{
    public function index(): void { abort(403); }
    public function approve(): void { abort(403); }
    public function reject(): void { abort(403); }
    public function approveLink(): void { abort(403); }
    public function rejectLink(): void { abort(403); }
}
