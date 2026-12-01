<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\Money;
use App\Billing\YooKassaGateway;
use App\Filament\Resources\BalanceTopupResource;
use App\Models\BalanceTopup;
use App\Models\MedicalOrganization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BalanceYooKassaTest extends TestCase
{
    private bool $started = false;
    private array $remote = [];
    private ?array $refund = null;
    private bool $createUnavailable = false;
    private bool $lookupUnavailable = false;
    private int $createCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection();
        if (!app()->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'testing'
            || $db->getPdo()->query('SELECT pg_catalog.current_database()')->fetchColumn() !== 'testing') {
            throw new \RuntimeException('Billing tests require the isolated PostgreSQL testing database.');
        }
        $db->beginTransaction(); $this->started = true;
        $this->withoutVite();
        config([
            'nh_billing.enabled' => true, 'nh_billing.test_mode' => true, 'nh_billing.shop_id' => '123456',
            'nh_billing.secret_key' => 'fake-test-key-only', 'nh_billing.return_url' => 'https://norhnaim.example/balance',
            'nh_billing.receipt_mode' => 'none', 'nh_billing.live_ready' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.yookassa.ru/v3/payments') {
                $this->createCalls++;
                $this->assertSame(true, $request['capture']);
                $this->assertSame('RUB', $request['amount']['currency']);
                $this->assertTrue($request->hasHeader('Idempotence-Key', $request['metadata']['nh_balance_topup']));
                if ($this->createUnavailable) return Http::response([], 503);
                return Http::response($this->remote);
            }
            if ($request->method() === 'GET' && $request->url() === 'https://api.yookassa.ru/v3/payments/'.($this->remote['id'] ?? '')) {
                return $this->lookupUnavailable ? Http::response([], 503) : Http::response($this->remote);
            }
            if ($request->method() === 'GET' && $this->refund && $request->url() === 'https://api.yookassa.ru/v3/refunds/'.$this->refund['id']) {
                return Http::response($this->refund);
            }
            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        try { if ($this->started && DB::connection()->transactionLevel() > 0) DB::connection()->rollBack(); }
        finally { parent::tearDown(); }
    }

    private function actor(string $balance = '0.00'): User
    {
        $user = User::factory()->create(['login' => 'billing-'.Str::random(10)]);
        DB::table('users')->where('id', $user->id)->update(['balance' => $balance]);
        return $user;
    }

    private function prepare(string $value = '500.25'): string
    {
        $id = (string) Str::uuid();
        $this->remote = [
            'id' => (string) Str::uuid(), 'status' => 'pending', 'paid' => false, 'test' => true,
            'recipient' => ['account_id' => '123456'], 'amount' => ['value' => $value, 'currency' => 'RUB'],
            'metadata' => ['nh_balance_topup' => $id],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://yookassa.ru/checkout/example'],
        ];
        return $id;
    }

    private function pay(string $id, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('balance.topups.store'), ['request_key' => $id, 'amount' => $this->remote['amount']['value']] + $extra);
    }

    private function succeed(): void
    {
        $this->remote['status'] = 'succeeded'; $this->remote['paid'] = true;
    }

    private function notify(string $event = 'payment.succeeded', array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('billing.yookassa.webhook'), ['type' => 'notification', 'event' => $event, 'object' => array_replace($this->remote, $overrides)]);
    }

    private function balance(User $user): string
    {
        return (string) DB::table('users')->where('id', $user->id)->value('balance');
    }

    public function test_payment_is_credited_automatically_once_and_not_on_return(): void
    {
        $user = $this->actor('23.45'); $other = $this->actor(); $this->actingAs($user);
        $id = $this->prepare();
        $this->pay($id, ['user_id' => $other->id, 'status' => 'succeeded'])->assertStatus(303)->assertRedirect('https://yookassa.ru/checkout/example');
        $this->assertSame('23.45', $this->balance($user));
        $this->get(route('balance.index', ['payment' => $id]))->assertOk()->assertSee('Ожидает оплаты');
        $this->assertSame('23.45', $this->balance($user));
        $this->getJson(route('balance.topups.status', ['topup'=>$id]))->assertOk()->assertJson(['status'=>'pending','final'=>false]);
        $this->pay($id)->assertStatus(303); // reuse existing provider ID
        $this->assertSame(1, $this->createCalls);
        $this->succeed();
        $this->notify('payment.succeeded', ['amount' => ['value' => '999999.99','currency' => 'RUB']])->assertOk(); // untrusted body ignored
        $this->notify()->assertOk();
        $this->assertSame('523.70', $this->balance($user));
        $this->assertSame('0.00', $this->balance($other));
        $this->assertSame(1, DB::table('balance_transactions')->where('balance_topup_id', $id)->count());
        $this->assertSame('succeeded', BalanceTopup::findOrFail($id)->status);
        $this->get(route('balance.index'))->assertOk()->assertSee('523,70');
        $this->getJson(route('balance.topups.status', ['topup'=>$id]))->assertOk()->assertJson(['status'=>'succeeded','final'=>true]);
    }

    public function test_forged_success_and_canceled_payment_do_not_credit(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->pay($id)->assertStatus(303);
        $this->notify('payment.succeeded', ['status' => 'succeeded', 'paid' => true])->assertOk(); // actual remote still pending
        $this->assertSame('0.00', $this->balance($user));
        $this->remote['status'] = 'canceled';
        $this->notify('payment.canceled')->assertOk();
        $this->assertSame('canceled', BalanceTopup::findOrFail($id)->status);
        $this->assertSame('0.00', $this->balance($user));
        $this->assertSame(0, DB::table('balance_transactions')->where('balance_topup_id', $id)->count());
    }

    public function test_verified_object_must_match_amount_shop_currency_test_mode_and_metadata(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->pay($id)->assertStatus(303); $this->succeed(); $valid = $this->remote;
        foreach ([['amount'=>['value'=>'500.26','currency'=>'RUB']],['amount'=>['value'=>'500.25','currency'=>'USD']],
            ['recipient'=>['account_id'=>'999999']], ['test'=>false], ['metadata'=>['nh_balance_topup'=>(string) Str::uuid()]], ['paid'=>false]] as $wrong) {
            $this->remote = array_replace($valid, $wrong);
            $this->notify()->assertStatus(422);
            $this->assertSame('0.00', $this->balance($user));
        }
        $this->remote = $valid; $this->lookupUnavailable = true;
        $this->notify()->assertStatus(503);
        $this->assertSame('0.00', $this->balance($user));
        $this->lookupUnavailable = false; $this->notify()->assertOk();
        $this->assertSame('500.25', $this->balance($user));
    }

    public function test_refund_is_applied_automatically_and_only_once(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->pay($id)->assertStatus(303); $this->succeed(); $this->notify()->assertOk();
        $this->refund = ['id'=>(string) Str::uuid(),'payment_id'=>$this->remote['id'],'status'=>'succeeded','amount'=>['value'=>'200.10','currency'=>'RUB']];
        $payload = ['type'=>'notification','event'=>'refund.succeeded','object'=>$this->refund];
        $this->postJson(route('billing.yookassa.webhook'), $payload)->assertOk();
        $this->postJson(route('billing.yookassa.webhook'), $payload)->assertOk();
        $this->assertSame('300.15', $this->balance($user));
        $this->assertSame(20010, BalanceTopup::findOrFail($id)->refunded_minor);
        $this->assertSame(2, DB::table('balance_transactions')->where('balance_topup_id',$id)->count());
    }

    public function test_early_webhook_recovers_a_payment_after_ambiguous_create_response(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->createUnavailable = true; $this->pay($id)->assertStatus(303);
        $this->assertNull(BalanceTopup::findOrFail($id)->provider_payment_id);
        $this->succeed(); $this->notify()->assertOk();
        $this->assertSame('500.25', $this->balance($user));
    }

    public function test_other_users_cannot_view_or_resume_another_personal_payment(): void
    {
        $a = $this->actor(); $b = $this->actor(); $id = $this->prepare();
        $this->actingAs($a); $this->pay($id)->assertStatus(303);
        $this->actingAs($b);
        $this->get(route('balance.index', ['payment'=>$id]))->assertNotFound();
        $this->post(route('balance.topups.resume', ['topup'=>$id]))->assertNotFound();
        $this->post(route('balance.topups.refresh', ['topup'=>$id]))->assertNotFound();
        $this->getJson(route('balance.topups.status', ['topup'=>$id]))->assertNotFound();
        $this->pay($id)->assertNotFound();
        $this->assertSame('0.00', $this->balance($b));
    }

    public function test_organization_payment_is_separate_and_requires_financial_membership(): void
    {
        $a = $this->actor(); $b = $this->actor();
        $org = MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Billing test '.Str::random(8),'status'=>'active']);
        OrganizationMembership::query()->create(['medical_organization_id'=>$org->id,'user_id'=>$a->id,'role'=>'owner','status'=>'active','accepted_at'=>now()]);
        OrganizationMembership::query()->create(['medical_organization_id'=>$org->id,'user_id'=>$b->id,'role'=>'viewer','status'=>'active','accepted_at'=>now()]);
        $this->actingAs($a); $id = $this->prepare();
        $this->pay($id, ['organization_id'=>$org->id])->assertStatus(303);
        $this->succeed(); $this->notify()->assertOk();
        $this->assertSame('0.00', $this->balance($a));
        $this->assertSame('500.25', (string) DB::table('medical_organizations')->where('id',$org->id)->value('balance_rub'));
        $this->assertSame(1, DB::table('organization_balance_transactions')->where('balance_topup_id',$id)->count());
        $this->actingAs($b);
        $this->get(route('balance.index',['organization_id'=>$org->id]))->assertNotFound();
        $this->post(route('balance.topups.refresh',['topup'=>$id,'organization_id'=>$org->id]))->assertNotFound();
    }

    public function test_invalid_amount_and_disabled_gateway_cannot_create_a_payment(): void
    {
        $user = $this->actor(); $this->actingAs($user);
        foreach (['0','-100','99.99','1e4','100.001','100000.01','1,000.00'] as $amount) {
            $this->postJson(route('balance.topups.store'), ['request_key'=>(string) Str::uuid(),'amount'=>$amount])->assertUnprocessable();
        }
        config(['nh_billing.enabled'=>false]); $id=$this->prepare();
        $this->pay($id)->assertStatus(303);
        $this->assertDatabaseMissing('balance_topups',['id'=>$id]);
        $this->assertSame(0, $this->createCalls);
        config(['nh_billing.enabled'=>true,'nh_billing.test_mode'=>false,'nh_billing.live_ready'=>true,'nh_billing.receipt_mode'=>'external']);
        $this->assertFalse(YooKassaGateway::available()); // never send live charges in testing/local
    }

    public function test_integer_money_and_read_only_admin_contract(): void
    {
        $this->assertSame('0.30', Money::decimal(Money::minor('0.10')+Money::minor('0.20')));
        $this->assertSame('1 234,56', Money::display(123456));
        $this->assertSame('-0.01', Money::decimal(-1));
        $this->assertSame('1234.56', str_replace(' ', '', Money::legacyDisplay('1234.56')));
        $this->assertNull(YooKassaGateway::redirectUrl('javascript:alert(1)'));
        $this->assertFalse(BalanceTopupResource::canCreate());
        $this->assertFalse(BalanceTopupResource::canEdit(new BalanceTopup()));
        $this->assertFalse(BalanceTopupResource::canDelete(new BalanceTopup()));
    }

    public function test_late_payment_credits_original_organization_after_finance_membership_revocation(): void
    {
        $actor = $this->actor();
        $org = MedicalOrganization::query()->create(['organization_type'=>'legal_entity','name'=>'Billing test '.Str::random(8),'status'=>'active']);
        $membership = OrganizationMembership::query()->create(['medical_organization_id'=>$org->id,'user_id'=>$actor->id,'role'=>'accountant','status'=>'active','accepted_at'=>now()]);
        $this->actingAs($actor); $id = $this->prepare();
        $this->pay($id, ['organization_id'=>$org->id])->assertStatus(303);
        $membership->update(['status'=>OrganizationMembership::STATUS_ENDED]);
        foreach (['status', 'refresh', 'resume'] as $action) {
            $url = route('balance.topups.'.$action, ['topup'=>$id,'organization_id'=>$org->id]);
            ($action === 'status' ? $this->getJson($url) : $this->postJson($url))->assertNotFound();
        }
        $this->succeed(); $this->notify()->assertOk(); $this->notify()->assertOk();
        $this->assertSame('500.25', (string) DB::table('medical_organizations')->where('id',$org->id)->value('balance_rub'));
        $this->assertSame('0.00', $this->balance($actor));
        $this->assertSame(1, DB::table('organization_balance_transactions')->where('balance_topup_id',$id)->count());
    }

    public function test_refund_wrong_payment_and_excess_total_are_rejected_atomically(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->pay($id)->assertStatus(303); $this->succeed(); $this->notify()->assertOk();
        $payment = $this->remote['id'];
        $this->refund = ['id'=>(string)Str::uuid(),'payment_id'=>(string)Str::uuid(),'status'=>'succeeded','amount'=>['value'=>'200.00','currency'=>'RUB']];
        $payload = ['type'=>'notification','event'=>'refund.succeeded','object'=>['id'=>$this->refund['id'],'payment_id'=>$payment]];
        $this->postJson(route('billing.yookassa.webhook'), $payload)->assertStatus(422);
        $this->assertSame('500.25', $this->balance($user));
        $this->refund['payment_id'] = $payment;
        $this->postJson(route('billing.yookassa.webhook'), $payload)->assertOk();
        $this->refund['id'] = (string)Str::uuid(); $this->refund['amount']['value'] = '300.26';
        $payload['object']['id'] = $this->refund['id'];
        $this->postJson(route('billing.yookassa.webhook'), $payload)->assertStatus(422);
        $this->assertSame('300.25', $this->balance($user));
        $this->assertSame(20000, BalanceTopup::findOrFail($id)->refunded_minor);
        $this->assertSame(2, DB::table('balance_transactions')->where('balance_topup_id',$id)->count());
        $this->assertDatabaseMissing('balance_topup_refunds', ['provider_refund_id'=>$this->refund['id']]);
    }

    public function test_out_of_order_verified_status_cannot_reverse_final_credit(): void
    {
        $user = $this->actor(); $this->actingAs($user); $id = $this->prepare();
        $this->pay($id)->assertStatus(303); $this->succeed(); $this->notify()->assertOk();
        $this->remote['status'] = 'pending'; $this->remote['paid'] = false;
        $this->notify('payment.canceled')->assertOk();
        $this->succeed(); $this->notify()->assertOk();
        $this->assertSame('500.25', $this->balance($user));
        $this->assertSame('succeeded', BalanceTopup::findOrFail($id)->status);
        $this->assertSame(1, DB::table('balance_transactions')->where('balance_topup_id',$id)->count());
    }
}
