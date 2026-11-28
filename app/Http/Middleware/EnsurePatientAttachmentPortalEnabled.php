<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePatientAttachmentPortalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('patient_attachments.enabled') === true, 404);
        abort_unless($request->user() && !$request->user()->hasRole('admins'), 403);
        foreach (['patient_clinic_attachment_requests','patient_clinic_revocation_events','patient_clinic_revoked_visits'] as $table) {
            abort_unless(Schema::hasTable($table), 503, 'Раздел пока недоступен.');
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
