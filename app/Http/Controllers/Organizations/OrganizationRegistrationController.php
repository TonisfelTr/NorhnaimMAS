<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreMedicalOrganizationRequest;
use App\Models\User;
use App\Models\RegistrationRequest;
use Illuminate\Http\Request;
use App\Services\MedicalOrganizationRegistrationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class OrganizationRegistrationController extends Controller
{
    public function create(Request $request): View
    {
        $this->assertApplicant($request->user());
        return view('registration.clinic-application');
    }

    private function assertApplicant(?User $user): void
    {
        abort_unless($user && $user->hasVerifiedEmail() && !\App\Models\Banned::isActiveFor($user->id),403);
        $application=RegistrationRequest::query()->where('user_id',$user->id)->oldest('id')->first();
        abort_if($application && ($application->request_type!=='clinic' || $application->status!=='draft'),403);
    }

    public function store(
        StoreMedicalOrganizationRequest $request,
        MedicalOrganizationRegistrationService $registration
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $this->assertApplicant($user);

        try {
            $organization = $registration->register(
                $user,
                $request->validated(),
                $request->file('license_document')
            );
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'inn' => 'Организация с указанными регистрационными реквизитами уже существует или ожидает проверки.',
                ]);
            }

            throw $exception;
        }

        $hasApplication=RegistrationRequest::query()->where('user_id',$user->id)->where('request_type','clinic')->exists();
        $redirect=$hasApplication?redirect()->route('registration.status'):redirect()->route('organizations.show',$organization);
        return $redirect->with('success','Заявка отправлена. После проверки получите доступ к настройкам своей клиники в панели врача.');
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'medical_org_inn_active_unique')
            || str_contains($exception->getMessage(), 'medical_org_ogrn_active_unique');
    }
}
