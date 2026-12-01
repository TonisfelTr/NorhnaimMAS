<?php

declare(strict_types=1);

namespace App\Billing;

use App\Models\BalanceTopup;
use App\Models\MedicalOrganization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class BalanceService
{
    public function __construct(private YooKassaGateway $gateway) {}

    public function scope(User $user, ?MedicalOrganization $org = null): \Illuminate\Database\Eloquent\Builder
    {
        return $org
            ? BalanceTopup::query()->where('medical_organization_id', $org->getKey())
            : BalanceTopup::query()->whereNull('medical_organization_id')->where('user_id', $user->getKey());
    }

    public function start(User $user, ?MedicalOrganization $org, string $key, int $minor): BalanceTopup
    {
        abort_unless(BalanceAccess::allows($user), 403);
        if ($org) $org = BalanceAccess::organization($user, (int) $org->getKey());
        if (!YooKassaGateway::available()) throw new BillingUnavailable('Payment gateway unavailable.');
        if (!YooKassaGateway::uuid($key) || $minor < Money::TOPUP_MIN_MINOR || $minor > Money::TOPUP_MAX_MINOR) throw new PaymentMismatch('Invalid top-up parameters.');
        $amount = ['value' => Money::decimal($minor), 'currency' => 'RUB'];
        $payload = [
            'amount' => $amount, 'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => config('nh_billing.return_url').'?'.http_build_query(array_filter(['payment' => $key, 'organization_id' => $org?->getKey()], fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986)],
            'description' => 'Аванс за услуги Норхнейм',
            'metadata' => ['nh_balance_topup' => $key],
        ];
        if (config('nh_billing.receipt_mode') === 'advance') {
            $payload['receipt'] = [
                'customer' => ['email' => $user->email],
                'items' => [[
                    'description' => 'Аванс за услуги Норхнейм', 'quantity' => '1.000', 'amount' => $amount,
                    'vat_code' => (int) config('nh_billing.vat_code'), 'payment_mode' => 'advance', 'payment_subject' => 'payment',
                ]],
            ];
        }
        // Insert once. Repeating the same browser request uses the exact same stored payload.
        DB::table('balance_topups')->insertOrIgnore([
            'id' => $key, 'user_id' => $user->getKey(), 'medical_organization_id' => $org?->getKey(),
            'amount_minor' => $minor, 'refunded_minor' => 0, 'shop_id' => (string) config('nh_billing.shop_id'),
            'is_test' => (bool) config('nh_billing.test_mode'), 'status' => 'created',
            'checkout_payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $topup = BalanceTopup::query()->findOrFail($key);
        abort_unless((int) $topup->user_id === (int) $user->getKey()
            && (string) $topup->medical_organization_id === (string) $org?->getKey(), 404);
        if ($topup->amount_minor !== $minor) throw new PaymentMismatch('Idempotency key already used for a different amount.');
        return $this->resume($user, $org, $topup);
    }

    public function resume(User $user, ?MedicalOrganization $org, BalanceTopup $topup): BalanceTopup
    {
        abort_unless(BalanceAccess::allows($user), 403);
        if ($org) $org = BalanceAccess::organization($user, (int) $org->getKey());
        $topup = $this->scope($user, $org)->where('user_id', $user->getKey())->whereKey($topup->getKey())->firstOrFail();
        if ($topup->isFinal()) return $topup;
        $this->gateway->assertMerchant($topup);
        if ($topup->provider_payment_id) return $this->refresh($topup);
        // YooKassa idempotency is time-limited. Never create a new provider payment using an expired key.
        if ($topup->created_at->lt(now()->subHours(20))) throw new BillingUnavailable('Old unresolved payment; reconciliation required.');
        $remote = $this->gateway->create($topup);
        return $this->applyPayment($topup->id, $remote);
    }

    public function refresh(BalanceTopup $topup): BalanceTopup
    {
        $this->gateway->assertMerchant($topup);
        if (!$topup->provider_payment_id) return $topup;
        $remote = $this->gateway->payment($topup->provider_payment_id);
        if ($remote === null) throw new BillingUnavailable('Known payment not found at gateway.');
        return $this->applyPayment($topup->id, $remote, $topup->provider_payment_id);
    }

    /** The notification is an untrusted hint, never a source of financial data. */
    public function paymentNotification(string $providerId, mixed $hint): void
    {
        if (!YooKassaGateway::uuid($providerId)) throw new PaymentMismatch('Invalid provider identifier.');
        $topup = BalanceTopup::query()->where('provider_payment_id', $providerId)->first();
        if (!$topup && YooKassaGateway::uuid($hint)) {
            $topup = BalanceTopup::query()->whereKey($hint)->whereNull('provider_payment_id')->first();
        }
        if (!$topup) return; // unrelated payment in the merchant account
        $this->gateway->assertMerchant($topup);
        $remote = $this->gateway->payment($providerId);
        if ($remote === null) throw new PaymentMismatch('Unverified payment identifier.');
        $this->applyPayment($topup->id, $remote, $providerId);
    }

    public function refundNotification(string $refundId, string $providerPaymentId): void
    {
        if (!YooKassaGateway::uuid($refundId) || !YooKassaGateway::uuid($providerPaymentId)) throw new PaymentMismatch('Invalid refund identifier.');
        $topup = BalanceTopup::query()->where('provider_payment_id', $providerPaymentId)->first();
        if (!$topup) {
            $verifiedPayment = $this->gateway->payment($providerPaymentId);
            $hint = $verifiedPayment['metadata']['nh_balance_topup'] ?? null;
            if ($verifiedPayment === null || !YooKassaGateway::uuid($hint)) return;
            $topup = BalanceTopup::query()->find($hint);
            if (!$topup) return;
            $this->gateway->assertMerchant($topup);
            $topup = $this->applyPayment($topup->id, $verifiedPayment, $providerPaymentId);
        }
        $this->gateway->assertMerchant($topup);
        $remote = $this->gateway->refund($refundId);
        if ($remote === null || ($remote['id'] ?? null) !== $refundId || ($remote['payment_id'] ?? null) !== $providerPaymentId
            || ($remote['status'] ?? null) !== 'succeeded') throw new PaymentMismatch('Unverified refund.');
        $amount = $this->remoteMinor($remote);
        if ($amount <= 0) throw new PaymentMismatch('Invalid refund amount.');
        if ($topup->credited_at === null) $topup = $this->refresh($topup);
        DB::transaction(function () use ($topup, $refundId, $amount): void {
            $locked = BalanceTopup::query()->lockForUpdate()->findOrFail($topup->id);
            $this->gateway->assertMerchant($locked);
            if ($locked->status !== 'succeeded' || !$locked->credited_at) throw new PaymentMismatch('Refund for an uncredited payment.');
            $known = DB::table('balance_topup_refunds')->where('provider_refund_id', $refundId)->first();
            if ($known) {
                if ($known->balance_topup_id !== $locked->id || (int) $known->amount_minor !== $amount) throw new PaymentMismatch('Refund identifier collision.');
                return;
            }
            if ($locked->refunded_minor + $amount > $locked->amount_minor) throw new PaymentMismatch('Refund exceeds original payment.');
            DB::table('balance_topup_refunds')->insert([
                'provider_refund_id' => $refundId, 'balance_topup_id' => $locked->id,
                'amount_minor' => $amount, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->changeBalance($locked, -$amount, 'refund:'.$refundId, 'Возврат пополнения через ЮKassa');
            $locked->refunded_minor += $amount;
            $locked->save();
        }, 3);
    }

    private function remoteMinor(array $remote): int
    {
        if (($remote['amount']['currency'] ?? null) !== 'RUB' || !is_string($remote['amount']['value'] ?? null)) throw new PaymentMismatch('Unexpected currency or amount.');
        try { return Money::minor($remote['amount']['value']); }
        catch (InvalidArgumentException) { throw new PaymentMismatch('Invalid provider amount.'); }
    }

    private function applyPayment(string $localId, array $remote, ?string $expectedProviderId = null): BalanceTopup
    {
        return DB::transaction(function () use ($localId, $remote, $expectedProviderId): BalanceTopup {
            $locked = BalanceTopup::query()->lockForUpdate()->findOrFail($localId);
            $this->gateway->assertMerchant($locked);
            $id = $remote['id'] ?? null;
            $status = $remote['status'] ?? null;
            if (!YooKassaGateway::uuid($id) || ($expectedProviderId !== null && $id !== $expectedProviderId)
                || ($locked->provider_payment_id !== null && $id !== $locked->provider_payment_id)
                || ($remote['metadata']['nh_balance_topup'] ?? null) !== $locked->id
                || (string) ($remote['recipient']['account_id'] ?? '') !== $locked->shop_id
                || !is_bool($remote['test'] ?? null) || $remote['test'] !== $locked->is_test
                || $this->remoteMinor($remote) !== $locked->amount_minor
                || !in_array($status, ['pending','waiting_for_capture','succeeded','canceled'], true)
                || ($status === 'succeeded' && ($remote['paid'] ?? null) !== true)) {
                throw new PaymentMismatch('Verified payment does not match the stored top-up.');
            }
            // Old/out-of-order callbacks cannot change a final state or credit it twice.
            if ($locked->isFinal()) return $locked;
            $locked->provider_payment_id = $id;
            $locked->status = $status;
            if ($status === 'succeeded') {
                $this->changeBalance($locked, $locked->amount_minor, 'payment:'.$locked->id, 'Пополнение через ЮKassa');
                $locked->credited_at = now();
            }
            if ($locked->isFinal()) {
                $locked->checkout_url = null;
                $locked->checkout_payload = null;
            } else {
                $url = YooKassaGateway::redirectUrl($remote['confirmation']['confirmation_url'] ?? null);
                if ($url !== null) $locked->checkout_url = $url;
            }
            $locked->save();
            return $locked;
        }, 3);
    }

    /** Called under the top-up row lock and the same transaction as the state change. */
    private function changeBalance(BalanceTopup $topup, int $delta, string $event, string $reason): void
    {
        $org = $topup->medical_organization_id;
        $table = $org !== null ? 'medical_organizations' : 'users';
        $column = $org !== null ? 'balance_rub' : 'balance';
        $id = $org ?? $topup->user_id;
        // Financial events still apply to the original owner after suspension/soft deletion.
        $record = DB::table($table)->where('id', $id)->lockForUpdate()->first([$column]);
        if (!$record) throw new \RuntimeException('Billing owner missing.');
        $old = Money::minor((string) $record->{$column});
        $new = $old + $delta;
        $oldDecimal = Money::decimal($old);
        $newDecimal = Money::decimal($new);
        DB::table($table)->where('id', $id)->update([$column => $newDecimal]);
        $entry = [
            'user_id' => $topup->user_id, 'balance_topup_id' => $topup->id, 'billing_event_key' => $event,
            'reason' => $reason, 'old_balance' => $oldDecimal, 'new_balance' => $newDecimal,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if ($org !== null) $entry['medical_organization_id'] = $org;
        DB::table($org !== null ? 'organization_balance_transactions' : 'balance_transactions')->insert($entry);
    }
}
