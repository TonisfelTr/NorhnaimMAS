<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\IssueRealtimeSubscriptionGrant;
use App\Models\Banned;
use App\Models\User;
use App\Reverb\GuardedChannelManager;
use App\Reverb\GuardedPrivateChannel;
use App\Support\RealtimeSubscriptionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Exceptions\ConnectionUnauthorized;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Mockery;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RealtimeSubscriptionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private Application $reverbApp;
    private GuardedChannelManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(ChannelConnectionManager::class, ArrayChannelConnectionManager::class);
        $this->reverbApp = new Application('rt-test', 'test-key', 'test-secret', 60, 30, ['*'], 10000);
        $this->manager = app(ChannelManager::class);
        $this->manager->for($this->reverbApp);
    }

    private function account(string $role = 'patients', ?int $clinic = null): User
    {
        $id = Str::random(20);
        $user = User::query()->forceCreate([
            'login' => 'rt_revocation_'.$id, 'email' => $id.'@example.test',
            'password' => 'Test-only-password-123!', 'email_verified_at' => now(),
            'laboratory_clinic_id' => $clinic,
        ]);
        $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function clinic(): int
    {
        return (int) DB::table('clinics')->insertGetId([
            'name' => 'Realtime test '.Str::random(12), 'address' => 'Test address',
            'clinic_type' => 'outpatient', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ban(User $user, mixed $from, mixed $to): Banned
    {
        $rule = DB::table('rules')->insertGetId([
            'point' => '1', 'text' => 'Realtime subscription revocation test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return Banned::query()->forceCreate([
            'user_id' => $user->getKey(), 'admin_id' => $user->getKey(), 'rule_id' => $rule,
            'from' => $from, 'to' => $to,
        ]);
    }

    private function patientChannel(User $user): string
    {
        return 'private-patient.notifications.'.$user->getKey();
    }

    private function socket(string $id): RevocationTestSocket
    {
        return new RevocationTestSocket($this->reverbApp, $id);
    }

    private function signature(string $channel, RevocationTestSocket $socket): string
    {
        return $this->reverbApp->key().':'.hash_hmac('sha256', $socket->id().':'.$channel, $this->reverbApp->secret());
    }

    private function grant(User $user, string $channel, RevocationTestSocket $socket): void
    {
        $this->assertTrue(RealtimeSubscriptionGrant::issue($this->reverbApp->id(), $socket->id(), $channel, (string) $user->getKey()));
    }

    private function subscribe(User $user, string $channel, RevocationTestSocket $socket): GuardedPrivateChannel
    {
        $this->grant($user, $channel, $socket);
        $instance = $this->manager->for($this->reverbApp)->findOrCreate($channel);
        $this->assertInstanceOf(GuardedPrivateChannel::class, $instance);
        $instance->subscribe($socket, $this->signature($channel, $socket));
        return $instance;
    }

    public function test_native_signature_alone_and_replay_without_new_http_grant_are_denied(): void
    {
        $user = $this->account();
        $name = $this->patientChannel($user);
        $socket = $this->socket('101.201');
        $channel = $this->subscribe($user, $name, $socket);
        $channel->unsubscribe($socket);
        $channel = $this->manager->for($this->reverbApp)->findOrCreate($name);
        try {
            $channel->subscribe($socket, $this->signature($name, $socket));
            $this->fail('Replayed signature was accepted.');
        } catch (ConnectionUnauthorized) {
            $this->assertTrue($socket->closed);
            $this->assertFalse($channel->subscribed($socket));
        }
    }

    public function test_active_ban_and_fast_unban_do_not_restore_existing_subscription(): void
    {
        $user = $this->account();
        $other = $this->account();
        $socket = $this->socket('101.202');
        $otherSocket = $this->socket('101.203');
        $name = $this->patientChannel($user);
        $channel = $this->subscribe($user, $name, $socket);
        $otherChannel = $this->subscribe($other, $this->patientChannel($other), $otherSocket);
        $channel->broadcast(['event' => 'before']);
        $this->assertCount(1, $socket->messages);
        $ban = $this->ban($user, now()->subMinute(), null);
        $ban->delete(); // No event or sweep occurred during the active ban.
        $channel->broadcast(['event' => 'must-not-send']);
        $otherChannel->broadcast(['event' => 'allowed']);
        $this->assertTrue($socket->closed);
        $this->assertCount(1, $socket->messages);
        $this->assertFalse($otherSocket->closed);
        $this->assertCount(1, $otherSocket->messages);
        $newSocket = $this->socket('101.204');
        $this->subscribe($user, $name, $newSocket)->broadcast(['event' => 'fresh']);
        $this->assertCount(1, $newSocket->messages);
    }

    public function test_grant_issued_before_ban_cannot_be_used_after_unban(): void
    {
        $user = $this->account();
        $name = $this->patientChannel($user);
        $socket = $this->socket('102.201');
        $this->grant($user, $name, $socket);
        $this->ban($user, now()->subMinute(), null)->delete();
        $channel = $this->manager->for($this->reverbApp)->findOrCreate($name);
        $this->expectException(ConnectionUnauthorized::class);
        $channel->subscribe($socket, $this->signature($name, $socket));
    }

    public function test_scheduled_ban_revokes_subscription_even_after_its_entire_period_passes(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = $this->account();
        $this->ban($user, now()->addSeconds(10), now()->addSeconds(20));
        $socket = $this->socket('103.201');
        $channel = $this->subscribe($user, $this->patientChannel($user), $socket);
        $this->travel(30)->seconds();
        $channel->pruneRevoked();
        $this->assertTrue($socket->closed);
        $this->assertSame([], $socket->messages);
        $this->travelBack();
    }

    public function test_role_and_clinic_round_trip_invalidate_old_laboratory_subscription(): void
    {
        $clinic = $this->clinic();
        $other = $this->clinic();
        $user = $this->account('laborant', $clinic);
        $name = 'private-laboratory.clinic.'.$clinic.'.user.'.$user->getKey();
        $first = $this->socket('104.201');
        $channel = $this->subscribe($user, $name, $first);
        $user->removeRole('laborant');
        $user->assignRole('laborant');
        $channel->pruneRevoked();
        $this->assertTrue($first->closed);
        $second = $this->socket('104.202');
        $channel = $this->subscribe($user, $name, $second);
        // Direct DB updates are captured by PostgreSQL, not just model events.
        DB::table('users')->where('id', $user->id)->update(['laboratory_clinic_id' => $other]);
        DB::table('users')->where('id', $user->id)->update(['laboratory_clinic_id' => $clinic]);
        $channel->broadcast(['event' => 'must-not-send']);
        $this->assertTrue($second->closed);
        $this->assertSame([], $second->messages);
    }

    public function test_grant_is_bound_to_owner_socket_channel_app_and_expires(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = $this->account();
        $other = $this->account();
        $name = $this->patientChannel($user);
        $socket = $this->socket('105.201');
        $this->assertFalse(RealtimeSubscriptionGrant::issue('rt-test', $socket->id(), $name, (string) $other->id));
        $this->assertFalse(RealtimeSubscriptionGrant::issue('rt-test', $socket->id(), 'private-laboratory.clinic.1', (string) $user->id));
        $this->grant($user, $name, $socket);
        $this->assertNull(RealtimeSubscriptionGrant::consume('other-app', $socket->id(), $name));
        $this->assertNull(RealtimeSubscriptionGrant::consume('rt-test', '105.999', $name));
        $this->assertNull(RealtimeSubscriptionGrant::consume('rt-test', $socket->id(), $this->patientChannel($other)));
        $this->travel(91)->seconds();
        $this->assertNull(RealtimeSubscriptionGrant::consume('rt-test', $socket->id(), $name));
        $this->travelBack();
    }

    public function test_http_grant_only_after_successful_channel_authorization_and_real_routes_use_middleware(): void
    {
        config(['broadcasting.connections.reverb.app_id' => 'rt-test']);
        $user = $this->account();
        $name = $this->patientChannel($user);
        $request = Request::create('/patient/notifications/broadcasting/auth', 'POST', ['channel_name' => $name, 'socket_id' => '106.201']);
        $request->setUserResolver(static fn ($guard = null) => $user);
        $request->setRouteResolver(static fn () => new Route(['POST'], 'patient/notifications/broadcasting/auth', static fn () => null));
        $middleware = app(IssueRealtimeSubscriptionGrant::class);
        $this->assertSame(403, $middleware->handle($request, static fn () => response()->json([], 403))->getStatusCode());
        $this->assertNull(RealtimeSubscriptionGrant::consume('rt-test', '106.201', $name));
        $this->assertSame(200, $middleware->handle($request, static fn () => response()->json(['auth' => 'test-signed-response']))->getStatusCode());
        $this->assertNotNull(RealtimeSubscriptionGrant::consume('rt-test', '106.201', $name));
        $this->assertNull(RealtimeSubscriptionGrant::consume('rt-test', '106.201', $name));
        $router = app('router');
        $uris = ['broadcasting/auth', 'patient/notifications/broadcasting/auth', 'laboratory/broadcasting/auth'];
        $seen = [];
        foreach ($router->getRoutes() as $route) {
            if (in_array($route->uri(), $uris, true)) {
                $this->assertContains(IssueRealtimeSubscriptionGrant::class, $router->gatherRouteMiddleware($route));
                $seen[] = $route->uri();
            }
        }
        $this->assertEqualsCanonicalizing($uris, array_values(array_unique($seen)));
    }

    public function test_unrelated_channels_retain_native_implementation(): void
    {
        $this->assertInstanceOf(GuardedChannelManager::class, app(ChannelManager::class));
        $this->assertNotInstanceOf(GuardedPrivateChannel::class, $this->manager->findOrCreate('public-realtime-test'));
        $this->assertInstanceOf(GuardedPrivateChannel::class, $this->manager->findOrCreate('private-laboratory.clinic.1'));
    }
}

final class RevocationTestSocket extends Connection
{
    public array $messages = [];
    public bool $closed = false;

    public function __construct(Application $application, private string $socketId)
    {
        parent::__construct(Mockery::mock(WebSocketConnection::class), $application, null);
    }

    public function identifier(): string { return $this->socketId; }
    public function id(): string { return $this->socketId; }
    public function send(string $message): void { $this->messages[] = $message; }
    public function control(string $type = \Ratchet\RFC6455\Messaging\Frame::OP_PING): void {}
    public function terminate(): void { $this->closed = true; }
}
