<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Models\Banned;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\ClinicSettingsEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** Compatibility links, not a second organization workspace. */
final class OrganizationController extends Controller
{
    private function user(Request $request): User
    {
        $user=$request->user();
        abort_unless($user && $user->hasVerifiedEmail() && !Banned::isActiveFor($user->id),403);
        return $user;
    }

    private function application(User $user): ?RegistrationRequest
    {
        return RegistrationRequest::query()->where('user_id',$user->id)->where('request_type','clinic')->oldest('id')->first();
    }

    private function ownsPendingApplication(User $user,MedicalOrganization $organization): bool
    {
        return in_array($organization->status,['draft','pending_review','rejected'],true)
            && (int)$organization->created_by_user_id===(int)$user->id
            && $organization->memberships()->where('user_id',$user->id)->where('status','active')->exists();
    }

    private function settingsClinic(User $user,?MedicalOrganization $organization=null): int
    {
        $id=app(ClinicSettingsEntry::class)->clinicId($user);
        abort_unless($id,403);
        if ($organization) {
            abort_unless($organization->status==='active' && $organization->clinics()->whereKey($id)->exists(),403);
        }
        return $id;
    }

    public function index(Request $request): RedirectResponse
    {
        $user=$this->user($request);
        $application=$this->application($user);
        if ($application && $application->status!=='approved') return redirect()->route('registration.status');
        return redirect()->route('doctors.settings.index',['clinic_id'=>$this->settingsClinic($user)]);
    }

    public function show(Request $request,MedicalOrganization $organization): Response
    {
        $user=$this->user($request);
        if ($this->ownsPendingApplication($user,$organization)) {
            $application=$this->application($user);
            if ($application) {
                abort_unless($application->clinic_id && $organization->clinics()->whereKey($application->clinic_id)->exists(),403);
                return redirect()->route('registration.status');
            }
            // Old direct registration route: a receipt only, not a management area.
            return response()->view('registration.clinic-application-receipt',['state'=>$organization->status])->header('Cache-Control','private, no-store');
        }
        return redirect()->route('doctors.settings.index',['clinic_id'=>$this->settingsClinic($user,$organization)]);
    }

    public function downloadLicense(Request $request,MedicalOrganization $organization,MedicalOrganizationLicense $license): BinaryFileResponse
    {
        $user=$this->user($request);
        abort_unless((int)$license->medical_organization_id===(int)$organization->id,404);
        if (!$this->ownsPendingApplication($user,$organization)) {
            $clinicId=$this->settingsClinic($user,$organization);
            abort_unless(DB::table('medical_organization_license_clinics')->where('medical_organization_id',$organization->id)
                ->where('medical_organization_license_id',$license->id)->where('clinic_id',$clinicId)->exists(),403);
        }
        $media=$license->licenseDocument();
        abort_unless($media && is_file($media->getPath()),404);
        $downloadName=$media->getCustomProperty('original_name') ?: ($media->name.'.'.pathinfo($media->file_name,PATHINFO_EXTENSION));
        return response()->download($media->getPath(),$downloadName,[
            'Content-Type'=>$media->mime_type ?: 'application/octet-stream',
            'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer',
        ]);
    }
}
