<?php

declare(strict_types=1);

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\PatientLinkRequest;
use App\Models\PatientProfileChangeRequest;
use App\Services\PatientIdentityReviewAccess;
use App\Services\PatientLinkingService;
use App\Services\PatientProfileChangeService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PatientIdentityReviewPortalController extends Controller
{
    private const SCOPE_RULES = [
        'clinic_id' => ['required', 'integer', 'min:1'],
        'target' => ['required', 'in:administration,doctor'],
    ];
    private const REQUEST_RULES = ['request_id' => ['required', 'integer', 'min:1']];
    private const CODE_RULES = ['code' => ['required', 'string', 'regex:/^[A-Fa-f0-9]{24}$/D']];
    private const DECISION_RULES = [
        'version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        'decision' => ['required', 'in:approve,reject'],
        'checked' => ['required', 'accepted'],
    ];

    public function patientIndex(Request $request): Response
    {
        $user = $request->user();
        abort_unless(PatientLinkingService::canUseIdentity($user), 403);
        $q = $request->query('q', '');
        abort_unless(is_string($q) && mb_strlen($q) <= 100, 422);
        $search = trim($q);
        $links = PatientLinkRequest::query()->where('user_id', $user->id)
            ->orderByDesc('id')->limit(30)->get(['id', 'status', 'review_note', 'created_at']);
        $changes = PatientProfileChangeRequest::query()->where('user_id', $user->id)
            ->whereHas('patient', fn ($query) => $query->where('user_id', $user->id))
            ->orderByDesc('id')->limit(30)->get(['id', 'status', 'review_note', 'review_clinic_id', 'created_at']);
        // Public clinic catalogue only. Never filter it by the candidate medical card.
        $clinics = Clinic::query()->where('id', '>', 0)->where('clinic_type', Clinic::TYPE_OUTPATIENT)
            ->where('registration_status', 'active')->whereNull('deleted_at')
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'ilike', '%'.$search.'%')->orWhere('address', 'ilike', '%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name', 'address']);
        return response()->view('registration.identity-review.patient', compact('links', 'changes', 'clinics', 'search'));
    }

    public function start(Request $request, PatientLinkingService $service): Response
    {
        $data = $this->form($request, self::SCOPE_RULES + self::REQUEST_RULES);
        $code = $service->startScopedReview($request->user(), (int) $data['request_id'], (int) $data['clinic_id'], $data['target']);
        // Do not redirect with the secret or save it in the flash session.
        return response()->view('registration.identity-review.code', ['code' => $code, 'requestId' => (int) $data['request_id']]);
    }

    public function withdrawLink(Request $request, PatientLinkingService $service): RedirectResponse
    {
        $data = $this->form($request, self::REQUEST_RULES + ['checked' => ['required', 'accepted']]);
        $service->withdrawIdentityRequest($request->user(), (int) $data['request_id']);
        return redirect()->route('patients.identity-review.index')->with('success', 'Заявка отозвана. Все выданные коды недействительны.');
    }

    public function withdrawProfile(Request $request, PatientProfileChangeService $service): RedirectResponse
    {
        $data = $this->form($request, self::REQUEST_RULES + ['checked' => ['required', 'accepted']]);
        $service->withdrawProfileRequest($request->user(), (int) $data['request_id']);
        return redirect()->route('patients.identity-review.index')->with('success', 'Заявка на изменение данных отозвана.');
    }

    public function staffIndex(Request $request, PatientIdentityReviewAccess $access, PatientProfileChangeService $profiles): Response
    {
        $scopes = $access->portalScopes($request->user());
        abort_unless($scopes !== [], 403);
        $data = Validator::make($request->query(), [
            'clinic_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'target' => ['sometimes', 'required', 'in:administration,doctor'],
        ])->validate();
        abort_unless(isset($data['clinic_id']) === isset($data['target']), 422);
        $selected = $scopes[0];
        if (isset($data['clinic_id'])) {
            $selected = null;
            foreach ($scopes as $scope) {
                if ($scope['clinic_id'] === (int) $data['clinic_id'] && $scope['target'] === $data['target']) {
                    $selected = $scope;
                    break;
                }
            }
            abort_unless($selected !== null, 404);
        }
        $rows = $profiles->pendingScoped($request->user(), $selected['clinic_id'], $selected['target']);
        return response()->view('registration.identity-review.staff', compact('scopes', 'selected', 'rows'));
    }

    public function linkPreview(Request $request, PatientLinkingService $service): Response
    {
        $data = $this->form($request, self::SCOPE_RULES + self::REQUEST_RULES + self::CODE_RULES);
        $clinicId = (int) $data['clinic_id']; $target = $data['target']; $code = strtoupper($data['code']);
        $preview = $service->previewScopedReview($request->user(), $clinicId, $target, (int) $data['request_id'], $code);
        return response()->view('registration.identity-review.link-preview', compact('clinicId', 'target', 'code', 'preview'));
    }

    public function linkDecide(Request $request, PatientLinkingService $service): RedirectResponse
    {
        $data = $this->form($request, self::SCOPE_RULES + self::REQUEST_RULES + self::CODE_RULES + self::DECISION_RULES + [
            'identifier' => ['sometimes', 'array:kind,number,type,series'],
            'identifier.kind' => ['nullable', 'in:snils,document'],
            'identifier.number' => ['nullable', 'string', 'max:100'],
            'identifier.type' => ['nullable', 'in:passport_rf,birth_certificate,foreign_passport,residence_permit,temporary_identity,foreign_identity,other'],
            'identifier.series' => ['nullable', 'string', 'max:50'],
            'reason' => ['nullable', 'in:identity_mismatch,document_invalid,declined'],
        ]);
        $service->decideScopedReview($request->user(), (int) $data['clinic_id'], $data['target'], (int) $data['request_id'], strtoupper($data['code']),
            $data['version'], $data['decision'], true, $data['identifier'] ?? [], $data['reason'] ?? null);
        return $this->reviewed($data);
    }

    public function profilePreview(Request $request, PatientProfileChangeService $service): Response
    {
        $data = $this->form($request, self::SCOPE_RULES + self::REQUEST_RULES);
        $clinicId = (int) $data['clinic_id']; $target = $data['target'];
        $preview = $service->previewScoped($request->user(), $clinicId, $target, (int) $data['request_id']);
        return response()->view('registration.identity-review.profile-preview', compact('clinicId', 'target', 'preview'));
    }

    public function profileDecide(Request $request, PatientProfileChangeService $service): RedirectResponse
    {
        $data = $this->form($request, self::SCOPE_RULES + self::REQUEST_RULES + self::DECISION_RULES + [
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $service->decideScoped($request->user(), (int) $data['clinic_id'], $data['target'], (int) $data['request_id'],
                $data['version'], $data['decision'], true, (string) ($data['note'] ?? ''));
        } catch (ValidationException) {
            abort(422, 'Проверьте значения заявки.');
        }
        return $this->reviewed($data);
    }

    private function form(Request $request, array $rules): array
    {
        // Form body only. Do not accept secrets as query parameters or use redirect-with-input validation.
        abort_if($request->query->has('code') || $request->query->has('identifier'), 422);
        $validator = Validator::make($request->request->all(), $rules);
        abort_if($validator->fails(), 422);
        return $validator->validated();
    }

    private function reviewed(array $data): RedirectResponse
    {
        return redirect()->route('registration.identity-review.index', ['clinic_id' => $data['clinic_id'], 'target' => $data['target']])
            ->with('success', 'Решение сохранено.');
    }
}
