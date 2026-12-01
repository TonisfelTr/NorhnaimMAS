<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Billing\BalanceAccess;
use App\Billing\BalanceService;
use App\Billing\BillingUnavailable;
use App\Billing\Money;
use App\Billing\PaymentMismatch;
use App\Billing\YooKassaGateway;
use App\Http\Controllers\Controller;
use App\Models\AccessPlan;
use App\Models\MedicalOrganization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class BalanceController extends Controller
{
    public function __construct(private BalanceService $billing) {}

    private function actor(Request $request): User
    {
        abort_unless(Schema::hasTable('balance_topups'), 503);
        $user = $request->user();
        abort_unless($user instanceof User && BalanceAccess::allows($user), 403);
        return $user;
    }

    private function org(Request $request, User $user): ?MedicalOrganization
    {
        $data = $request->validate(['organization_id' => ['nullable','integer','min:1']]);
        return BalanceAccess::organization($user, isset($data['organization_id']) ? (int) $data['organization_id'] : null);
    }

    public function index(Request $request): Response
    {
        $user = $this->actor($request);
        $org = $this->org($request, $user);
        $data = $request->validate(['payment' => ['nullable','uuid']]);
        $query = $this->billing->scope($user, $org);
        $focus = !empty($data['payment']) ? (clone $query)->whereKey(strtolower($data['payment']))->firstOrFail() : null;
        $topups = (clone $query)->latest('created_at')->paginate(8, ['*'], 'payments_page')->appends($org ? ['organization_id' => $org->getKey()] : []);
        $ledger = $org
            ? DB::table('organization_balance_transactions')->where('medical_organization_id', $org->getKey())
            : DB::table('balance_transactions')->where('user_id', $user->getKey());
        $operations = $ledger->latest('id')->paginate(12, ['*'], 'operations_page')->appends($org ? ['organization_id' => $org->getKey()] : []);
        $raw = $org ? $org->getRawOriginal('balance_rub') : DB::table('users')->where('id', $user->getKey())->value('balance');
        $amount = Money::minor((string) $raw);
        $organizations = BalanceAccess::organizations($user)->orderBy('name')->get(['id','name']);
        // Catalogue is independent of payment and access rights; it is optional until the tariff patch is installed.
        $plans = collect();
        if (class_exists(AccessPlan::class) && Schema::hasTable('access_plans')) {
            $type = $org ? 'clinic' : ($user->hasRole('patients') ? 'patient' : null);
            $appType = DB::table('registration_requests')->where('user_id', $user->getKey())->orderBy('id')->value('request_type');
            if (!$org && $appType === 'patient') $type = 'patient';
            if (!$org && ($appType === 'private_doctor' || (!$appType && $user->doctor && (int) $user->doctor->clinic_id === 0))) $type = 'private_doctor';
            if ($type !== null) $plans = AccessPlan::query()->published()->where('account_type', $type)->orderBy('sort_order')->orderBy('id')->get();
        }
        return response()->view('main.billing.balance', [
            'owner' => $user, 'organization' => $org, 'organizations' => $organizations, 'balanceMinor' => $amount,
            'topups' => $topups, 'operations' => $operations, 'focus' => $focus, 'plans' => $plans,
            'enabled' => YooKassaGateway::available(), 'testMode' => (bool) config('nh_billing.test_mode'),
            'requestKey' => (string) Str::uuid(),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Content-Type-Options', 'nosniff');
    }

    public function store(Request $request): Response
    {
        $user = $this->actor($request); $org = $this->org($request, $user);
        $data = $request->validate(['amount' => ['required','string','max:12'], 'request_key' => ['required','uuid']]);
        try { $amount = Money::topup($data['amount']); }
        catch (\InvalidArgumentException) { throw ValidationException::withMessages(['amount' => 'Введите сумму от 100 до 100 000 ₽, не более двух знаков после запятой.']); }
        try {
            $topup = $this->billing->start($user, $org, strtolower($data['request_key']), $amount);
            return $this->checkoutResponse($topup, $org);
        } catch (BillingUnavailable|PaymentMismatch $e) {
            Log::warning('Balance checkout unavailable', ['type' => get_class($e)]);
            return $this->backToBalance($org)->with('billing_error', 'Платёж не удалось открыть. Если заявка создана, продолжите её в истории платежей. Не оплачивайте повторно без проверки статуса.');
        }
    }

    public function resume(Request $request, string $topup): Response
    {
        $user = $this->actor($request); $org = $this->org($request, $user);
        $payment = $this->billing->scope($user, $org)->where('user_id', $user->getKey())->whereKey($topup)->firstOrFail();
        try { return $this->checkoutResponse($this->billing->resume($user, $org, $payment), $org); }
        catch (BillingUnavailable|PaymentMismatch $e) {
            Log::warning('Balance resume unavailable', ['type' => get_class($e)]);
            return $this->backToBalance($org)->with('billing_error', 'Не удалось продолжить платёж. Не создавайте повторную оплату, пока не уточнён статус.');
        }
    }

    public function status(Request $request, string $topup): Response
    {
        $user = $this->actor($request); $org = $this->org($request, $user);
        $payment = $this->billing->scope($user, $org)->whereKey($topup)->firstOrFail();
        return response()->json(['status' => $payment->status, 'final' => $payment->isFinal()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, string $topup): Response
    {
        $user = $this->actor($request); $org = $this->org($request, $user);
        $payment = $this->billing->scope($user, $org)->whereKey($topup)->firstOrFail();
        try { $payment = $this->billing->refresh($payment); }
        catch (BillingUnavailable|PaymentMismatch $e) {
            Log::warning('Balance refresh unavailable', ['type' => get_class($e)]);
            return $this->backToBalance($org)->with('billing_error', 'Статус пока не удалось проверить. Средства будут зачислены после подтверждения платежа.');
        }
        return $this->backToBalance($org, $payment->id);
    }

    private function checkoutResponse(\App\Models\BalanceTopup $payment, ?MedicalOrganization $org): Response
    {
        $url = YooKassaGateway::redirectUrl($payment->checkout_url);
        if (!$payment->isFinal() && $url !== null) return redirect()->away($url, 303, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        return $this->backToBalance($org, $payment->id);
    }

    private function backToBalance(?MedicalOrganization $org, ?string $payment = null): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('balance.index', array_filter(['organization_id' => $org?->getKey(), 'payment' => $payment], fn ($v) => $v !== null), 303);
    }
}
