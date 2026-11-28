<?php

declare(strict_types=1);

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Services\PatientIdentityReviewAccess;
use App\Services\PatientLinkingService;
use App\Services\PatientRepresentativeVerification as Verification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Verification and separately gated minimal child summary: no clinical access. */
final class PatientRepresentativePortalController extends Controller
{
    private const CLINIC = ['clinic_id' => ['required','integer','min:1']];
    private const REQUEST = ['request_id' => ['required','integer','min:1']];
    private const CODE = ['code' => ['required','string','regex:/^[A-Fa-f0-9]{24}$/D']];
    private const EVIDENCE = Verification::EVIDENCE_RULES;

    public function patientIndex(Request $request): Response
    {
        $user = $request->user();
        abort_unless(PatientLinkingService::canUseIdentity($user), 403);
        $data = Validator::make($request->query(), [
            'q'=>['nullable','string','max:100'],
            'requests_page'=>['sometimes','required','integer','min:1','max:10000'],
            'accounts_page'=>['sometimes','required','integer','min:1','max:10000'],
        ])->validate();
        $search = trim($data['q'] ?? '');
        // Never join the chart, representative or matched candidate for owner status pages.
        $clock = now('UTC')->toIso8601String();
        $requests = DB::table(Verification::REQUESTS)->where('user_id',$user->id)
            ->select(['id','clinic_id','created_at','expires_at'])
            ->selectRaw("CASE WHEN status = 'pending' AND expires_at <= ? THEN 'expired' ELSE status END AS display_status", [$clock])
            ->orderByDesc('id')->simplePaginate(20,['*'],'requests_page',(int)($data['requests_page'] ?? 1));
        $accounts = DB::table(Verification::ACCOUNTS)->where('user_id',$user->id)
            ->select(['id','request_id','clinic_id','verified_at','valid_until','revoked_at','expired_at'])
            ->selectRaw("CASE WHEN status = 'active' AND valid_until <= ? THEN 'expired' ELSE status END AS display_status", [$clock])
            ->orderByDesc('id')->simplePaginate(20,['*'],'accounts_page',(int)($data['accounts_page'] ?? 1));
        $clinics = Clinic::query()->where('id','>',0)->where('clinic_type',Clinic::TYPE_OUTPATIENT)
            ->where('registration_status','active')->whereNull('deleted_at')
            ->when($search !== '',fn($q)=>$q->where(fn($inner)=>$inner->where('name','ilike','%'.$search.'%')->orWhere('address','ilike','%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->limit(50)->get(['id','name','address']);
        $requests->appends(['accounts_page'=>$accounts->currentPage()]);
        $accounts->appends(['requests_page'=>$requests->currentPage()]);
        return response()->view('registration.representatives.patient',compact('requests','accounts','clinics','search'));
    }

    public function cabinet(Request $request, Verification $service): Response
    {
        abort_unless(Verification::cabinetEnabled(), 404);
        $data = $this->form($request, ['account_id' => ['required','integer','min:1']]);
        $summary = $service->openCabinet($request->user(), (int) $data['account_id']);
        return response()->view('registration.representatives.cabinet', compact('summary'));
    }

    public function submit(Request $request, Verification $service): Response
    {
        abort_unless(PatientLinkingService::canUseIdentity($request->user()),403);
        $data = $this->form($request,self::CLINIC + self::EVIDENCE + ['checked'=>['required','accepted']]);
        $challenge = $service->submit($request->user(),(int)$data['clinic_id'],$this->evidence($data));
        return response()->view('registration.representatives.code',compact('challenge'));
    }

    public function withdraw(Request $request, Verification $service): RedirectResponse
    {
        $data = $this->form($request,self::REQUEST + ['checked'=>['required','accepted']]);
        $service->withdraw($request->user(),(int)$data['request_id']);
        return redirect()->route('patients.representatives.index')->with('success','Заявка отозвана. Код недействителен.');
    }

    public function revoke(Request $request, Verification $service): RedirectResponse
    {
        $data = $this->form($request,['account_id'=>['required','integer','min:1'],'checked'=>['required','accepted']]);
        $service->revoke($request->user(),(int)$data['account_id']);
        return redirect()->route('patients.representatives.index')->with('success','Связь больше не действует. История сохранена.');
    }

    public function staffIndex(Request $request, PatientIdentityReviewAccess $access): Response
    {
        $scopes = array_values(array_filter($access->portalScopes($request->user()),fn($s)=>$s['target']==='administration'));
        abort_unless($scopes !== [],403);
        $data = Validator::make($request->query(),['clinic_id'=>['sometimes','required','integer','min:1']])->validate();
        $selected = $scopes[0];
        if (isset($data['clinic_id'])) {
            $selected = null;
            foreach ($scopes as $scope) {
                if ($scope['clinic_id'] === (int)$data['clinic_id']) { $selected = $scope; break; }
            }
            abort_unless($selected !== null,404);
        }
        return response()->view('registration.representatives.staff',compact('scopes','selected'));
    }

    public function preview(Request $request, Verification $service): Response
    {
        $data = $this->form($request,self::CLINIC + self::REQUEST + self::CODE + ['exception_review'=>['sometimes','in:1']]);
        $clinicId = (int)$data['clinic_id']; $code = strtoupper($data['code']);
        $preview = $service->preview($request->user(),$clinicId,(int)$data['request_id'],$code,isset($data['exception_review']));
        return response()->view('registration.representatives.preview',compact('clinicId','code','preview'));
    }

    public function approve(Request $request, Verification $service): RedirectResponse
    {
        $data = $this->form($request,self::CLINIC + self::REQUEST + self::CODE + self::EVIDENCE + [
            'version'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'identity_checked'=>['required','accepted'], 'authority_checked'=>['required','accepted'],
            'exception_review'=>['sometimes','in:1'],
            'previous_passport_series'=>['nullable','string','max:30','prohibited_unless:exception_review,1'],
            'previous_passport_number'=>['nullable','string','max:30','prohibited_unless:exception_review,1'],
            'renewal_checked'=>['sometimes','accepted','prohibited_unless:exception_review,1'],
            'hold_checked'=>['sometimes','accepted','prohibited_unless:exception_review,1'],
            'authority_review_until'=>['required_if:relationship,guardian,trustee','nullable','date_format:Y-m-d','prohibited_unless:relationship,guardian,trustee'],
        ]);
        $exception = [];
        foreach (['previous_passport_series','previous_passport_number'] as $field) {
            if (isset($data[$field])) $exception[$field] = $data[$field];
        }
        foreach (['renewal_checked','hold_checked'] as $field) {
            if (isset($data[$field])) $exception[$field] = true;
        }
        $service->approve($request->user(),(int)$data['clinic_id'],(int)$data['request_id'],strtoupper($data['code']),
            $data['version'],$this->evidence($data),true,true,$data['authority_review_until'] ?? null,
            isset($data['exception_review']),$exception);
        return redirect()->route('registration.representatives.index',['clinic_id'=>(int)$data['clinic_id']])
            ->with('success','Представительство подтверждено. Доступ к медицинской истории не предоставлен.');
    }

    public function revokePreview(Request $request, Verification $service): Response
    {
        $data = $this->form($request,self::CLINIC + [
            'patient_id'=>['required','integer','min:1'], 'account_id'=>['required','integer','min:1'],
        ]);
        $preview = $service->previewStaffRevocation($request->user(),(int)$data['clinic_id'],
            (int)$data['patient_id'],(int)$data['account_id']);
        $reasons = Verification::STAFF_REVOCATION_REASONS;
        return response()->view('registration.representatives.revoke-preview',compact('preview','reasons'));
    }

    public function revokeDecision(Request $request, Verification $service): RedirectResponse
    {
        $data = $this->form($request,self::CLINIC + [
            'patient_id'=>['required','integer','min:1'], 'account_id'=>['required','integer','min:1'],
            'version'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'reason'=>['required','string',\Illuminate\Validation\Rule::in(array_keys(Verification::STAFF_REVOCATION_REASONS))],
            'checked'=>['required','accepted'],
        ]);
        $service->revokeByStaff($request->user(),(int)$data['clinic_id'],(int)$data['patient_id'],
            (int)$data['account_id'],$data['version'],$data['reason'],true);
        return redirect()->route('registration.representatives.index',['clinic_id'=>(int)$data['clinic_id']])
            ->with('success','Подтверждение отозвано. Старые коды недействительны; требуется отдельная проверка для снятия ограничения.');
    }

    private function evidence(array $data): array
    {
        return array_intersect_key($data,self::EVIDENCE);
    }

    private function form(Request $request,array $rules): array
    {
        // HTML form body only; never redirect with input or accept codes in the URL.
        abort_if($request->query->all() !== [],422);
        $validator = Validator::make($request->request->all(),$rules);
        abort_if($validator->fails(),422);
        return $validator->validated();
    }
}
