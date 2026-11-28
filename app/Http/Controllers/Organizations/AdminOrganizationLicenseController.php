<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AdminOrganizationLicenseController extends Controller
{
    public function __invoke(
        Request $request,
        MedicalOrganization $organization,
        MedicalOrganizationLicense $license
    ): BinaryFileResponse {
        abort_unless($request->user() && \App\Services\RegistrationRegistryReview::canAdmin($request->user()),403);
        abort_unless(
            (int) $license->medical_organization_id === (int) $organization->id,
            404
        );

        $media = $license->licenseDocument();

        abort_unless($media && is_file($media->getPath()), 404);

        $downloadName = $media->getCustomProperty('original_name')
            ?: ($media->name . '.' . pathinfo($media->file_name, PATHINFO_EXTENSION));

        return response()->download($media->getPath(), $downloadName, [
            'Content-Type' => $media->mime_type ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
