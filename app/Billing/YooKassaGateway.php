<?php

declare(strict_types=1);

namespace App\Billing;

use App\Models\BalanceTopup;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class YooKassaGateway
{
    private const API = 'https://api.yookassa.ru/v3/';

    public static function available(): bool
    {
        if (!config('nh_billing.enabled') || !preg_match('/\A[0-9]{1,32}\z/', (string) config('nh_billing.shop_id'))
            || blank(config('nh_billing.secret_key'))) return false;
        $url = parse_url((string) config('nh_billing.return_url'));
        if (!$url || empty($url['host']) || !in_array($url['scheme'] ?? '', ['https','http'], true)
            || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])) return false;
        $mode = config('nh_billing.receipt_mode');
        if (!in_array($mode, ['none','advance','external'], true)) return false;
        if ($mode === 'advance' && !in_array((string) config('nh_billing.vat_code'), ['1','2','3','4','5','6','7','8','9','10','11','12'], true)) return false;
        if (config('nh_billing.test_mode')) {
            // Never credit a production/staging balance from a test shop.
            return app()->environment('local','testing');
        }
        return !app()->environment('testing','local') && $url['scheme'] === 'https'
            && config('nh_billing.live_ready') && in_array($mode, ['advance','external'], true);
    }

    public static function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $id) === 1;
    }

    public static function redirectUrl(mixed $url): ?string
    {
        if (!is_string($url) || strlen($url) > 4000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        return ($parts && ($parts['scheme'] ?? null) === 'https' && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])) ? $url : null;
    }

    private function client(): PendingRequest
    {
        if (!self::available()) throw new BillingUnavailable('Payment gateway is not configured for this environment.');
        // Fixed API origin, TLS verification enabled, no following external redirects and no logging of credentials.
        return Http::baseUrl(self::API)->acceptJson()->asJson()->withBasicAuth((string) config('nh_billing.shop_id'), (string) config('nh_billing.secret_key'))
            ->connectTimeout(5)->timeout(12)->withoutRedirecting();
    }

    public function create(BalanceTopup $topup): array
    {
        $this->assertMerchant($topup);
        if (!is_array($topup->checkout_payload)) throw new BillingUnavailable('Checkout payload no longer available.');
        return $this->request('POST', 'payments', $topup->checkout_payload, $topup->id);
    }

    public function payment(string $id): ?array
    {
        if (!self::uuid($id)) throw new PaymentMismatch('Invalid payment identifier.');
        return $this->request('GET', 'payments/'.$id, null, null, true);
    }

    public function refund(string $id): ?array
    {
        if (!self::uuid($id)) throw new PaymentMismatch('Invalid refund identifier.');
        return $this->request('GET', 'refunds/'.$id, null, null, true);
    }

    public function assertMerchant(BalanceTopup $topup): void
    {
        if (!self::available() || $topup->shop_id !== (string) config('nh_billing.shop_id') || $topup->is_test !== (bool) config('nh_billing.test_mode')) {
            throw new BillingUnavailable('Payment belongs to another shop or mode.');
        }
    }

    private function request(string $method, string $path, ?array $payload = null, ?string $key = null, bool $missingAllowed = false): ?array
    {
        try {
            $client = $this->client();
            if ($key !== null) $client->withHeaders(['Idempotence-Key' => $key]);
            $response = $method === 'POST' ? $client->post($path, $payload ?? []) : $client->get($path);
        } catch (ConnectionException) {
            throw new BillingUnavailable('Payment service temporarily unavailable.');
        }
        if ($missingAllowed && $response->status() === 404) return null;
        if (!$response->successful() || !is_array($data = $response->json())) {
            // Do not embed remote response bodies in user-facing errors or logs.
            throw new BillingUnavailable('Payment service returned HTTP '.$response->status().'.');
        }
        return $data;
    }
}
