<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\TelemedicineRequestBody;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class TelemedicineBridgeSecurityPhase7Test extends TestCase
{
    private const AUDIT = 'internal.telemedicine.audit.events';
    private const GATE = 'internal.telemedicine.journal.authorize';
    private const CACHE_KEY = 'telemedicine_audit:signaling_heartbeat';

    protected function setUp(): void
    {
        parent::setUp();
        config(['medical_visit_audit.secret' => str_repeat('s', 48), 'medical_visit_audit.max_clock_skew_seconds' => 300]);
        Cache::forget(self::CACHE_KEY);
    }

    private function heartbeat(): string
    {
        return json_encode(['event_id'=>'phase7-fixture','event'=>'bridge_heartbeat','bridge'=>'telemedicine-signaling'], JSON_THROW_ON_ERROR);
    }

    private function signed(string $route, string $body, ?string $signFor = null, ?int $time = null, string $type = 'application/json', ?string $sentBody = null)
    {
        $stamp = (string) ($time ?? time());
        $prefix = ($signFor ?? $route) === self::GATE ? "telemedicine-journal-v1\n" : '';
        $signature = hash_hmac('sha256', $prefix.$stamp.'.'.$body, config('medical_visit_audit.secret'));
        return $this->call('POST', route($route), [], [], [], [
            'CONTENT_TYPE'=>$type, 'HTTP_ACCEPT'=>'application/json',
            'HTTP_X_TELEMEDICINE_TIMESTAMP'=>$stamp, 'HTTP_X_TELEMEDICINE_SIGNATURE'=>'sha256='.$signature,
        ], $sentBody ?? $body);
    }

    public function test_correctly_signed_heartbeat_is_still_accepted(): void
    {
        $this->signed(self::AUDIT, $this->heartbeat())->assertOk()->assertJson(['ok'=>true]);
        $this->assertIsInt(Cache::get(self::CACHE_KEY));
    }

    public function test_tampering_with_signed_body_fails_without_heartbeat(): void
    {
        $body = $this->heartbeat();
        $this->signed(self::AUDIT, $body, sentBody: $body.' ')->assertUnauthorized();
        $this->signed(self::GATE, '{}', sentBody: '{ }')->assertUnauthorized();
        $this->assertNull(Cache::get(self::CACHE_KEY));
    }

    public function test_expired_and_future_signatures_are_rejected(): void
    {
        foreach ([self::AUDIT, self::GATE] as $route) {
            foreach ([time()-900, time()+900] as $stamp) {
                $this->signed($route, $this->heartbeat(), time: $stamp)->assertUnauthorized();
            }
        }
        $this->assertNull(Cache::get(self::CACHE_KEY));
    }

    public function test_signatures_cannot_be_reused_between_bridge_endpoints(): void
    {
        $this->signed(self::GATE, $this->heartbeat(), self::AUDIT)->assertUnauthorized();
        $this->signed(self::AUDIT, $this->heartbeat(), self::GATE)->assertUnauthorized();
        $this->assertNull(Cache::get(self::CACHE_KEY));
    }

    public function test_signed_malformed_nonobject_and_deep_json_are_rejected(): void
    {
        foreach ([self::AUDIT, self::GATE] as $route) {
            foreach (['{', '[]', 'null', '"text"', '{"n":'.str_repeat('[', 20).'0'.str_repeat(']', 20).'}'] as $body) {
                $this->signed($route, $body)->assertStatus(400);
            }
        }
        $this->assertNull(Cache::get(self::CACHE_KEY));
    }

    public function test_oversized_and_non_json_requests_are_rejected_even_when_signed(): void
    {
        $body = '{"padding":"'.str_repeat('x', TelemedicineRequestBody::MAX_BYTES).'"}';
        foreach ([self::AUDIT, self::GATE] as $route) {
            $this->signed($route, $body)->assertStatus(413);
            $this->signed($route, $this->heartbeat(), type: 'text/plain')->assertStatus(415);
        }
        $this->assertNull(Cache::get(self::CACHE_KEY));
    }
}
