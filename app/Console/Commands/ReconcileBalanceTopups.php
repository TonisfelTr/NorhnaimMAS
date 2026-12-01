<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\BalanceService;
use App\Billing\BillingUnavailable;
use App\Billing\PaymentMismatch;
use App\Billing\YooKassaGateway;
use App\Models\BalanceTopup;
use Illuminate\Console\Command;

final class ReconcileBalanceTopups extends Command
{
    protected $signature = 'billing:reconcile';
    protected $description = 'Verify outstanding known balance payments with YooKassa (no new charges)';

    public function handle(BalanceService $service): int
    {
        if (!YooKassaGateway::available()) return self::SUCCESS;
        $failed = 0;
        $checked = 0;
        BalanceTopup::query()->whereIn('status', ['pending','waiting_for_capture'])->whereNotNull('provider_payment_id')
            ->where('shop_id', (string) config('nh_billing.shop_id'))->where('is_test', (bool) config('nh_billing.test_mode'))
            ->orderBy('updated_at')->orderBy('id')->limit(100)->get()->each(function (BalanceTopup $payment) use ($service, &$failed, &$checked): void {
                try { $service->refresh($payment); $checked++; }
                catch (BillingUnavailable|PaymentMismatch) { $failed++; }
            });
        $this->info("Проверено: {$checked}; требуют повторной сверки: {$failed}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
