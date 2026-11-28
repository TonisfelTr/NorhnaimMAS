<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\LaboratoryResearchChanged;
use App\Models\Banned;
use App\Models\User;
use App\Support\RealtimeChannelAccess;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LaboratoryRealtimeDeliveryBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(): int
    {
        return (int) DB::table('clinics')->insertGetId([
            'name' => 'Laboratory realtime '.Str::random(12),
            'address' => 'Test address',
            'clinic_type' => 'outpatient',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function account(int $clinic, string $role = 'laborant', ?string $email = null): User
    {
        $id = Str::random(20);
        $user = User::query()->forceCreate([
            'login' => 'lab_realtime_'.$id,
            'email' => $email ?? $id.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
            'laboratory_clinic_id' => $clinic,
        ]);
        $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function ban(User $user, mixed $from, mixed $to): Banned
    {
        $rule = DB::table('rules')->insertGetId([
            'point' => '1',
            'text' => 'Laboratory realtime delivery boundary test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return Banned::query()->forceCreate([
            'user_id' => $user->getKey(),
            'admin_id' => $user->getKey(),
            'rule_id' => $rule,
            'from' => $from,
            'to' => $to,
        ]);
    }

    private function channel(int $clinic, User $user): string
    {
        return 'private-laboratory.clinic.'.$clinic.'.user.'.$user->getKey();
    }

    private function channels(LaboratoryResearchChanged $event): array
    {
        return array_map(static fn ($channel): string => $channel->name, $event->broadcastOn());
    }

    public function test_only_current_laboratory_recipients_receive_personal_channels(): void
    {
        $clinic = $this->clinic();
        $other = $this->clinic();
        $a = $this->account($clinic);
        $b = $this->account($clinic);
        $this->account($other);
        $this->account($clinic, 'patients');
        $message = new LaboratoryResearchChanged($clinic, 123, 'created');

        $this->assertEqualsCanonicalizing([$this->channel($clinic, $a), $this->channel($clinic, $b)], $this->channels($message));
        $this->assertSame('laboratory.research.changed', $message->broadcastAs());
        $this->assertSame(['change' => 'created'], $message->broadcastWith());
        $this->assertSame('redis', $message->connection);
        $this->assertSame('laboratory-broadcasts', $message->queue);
    }

    public function test_queued_event_rechecks_ban_and_clinic_assignment_after_serialization(): void
    {
        $clinic = $this->clinic();
        $other = $this->clinic();
        $a = $this->account($clinic);
        $b = $this->account($clinic);
        $c = $this->account($clinic);
        $queued = serialize(new LaboratoryResearchChanged($clinic, 123, 'updated'));
        $this->ban($a, now()->subDay(), null);
        $b->forceFill(['laboratory_clinic_id' => $other])->save();
        $message = unserialize($queued, ['allowed_classes' => [LaboratoryResearchChanged::class]]);
        $this->assertSame([$this->channel($clinic, $c)], $this->channels($message));
    }

    public function test_expired_future_and_revoked_bans_follow_account_lifecycle(): void
    {
        $clinic = $this->clinic();
        $user = $this->account($clinic);
        $message = new LaboratoryResearchChanged($clinic, 123, 'created');
        $this->ban($user, now()->addDay(), null);
        $this->ban($user, now()->subDays(3), now()->subDay());
        $this->assertSame([$this->channel($clinic, $user)], $this->channels($message));
        $active = $this->ban($user, now()->subDay(), null);
        $this->assertSame([], $message->broadcastOn());
        $active->delete();
        $this->assertSame([$this->channel($clinic, $user)], $this->channels($message));
    }

    public function test_revoked_role_and_deleted_account_stop_delivery(): void
    {
        $clinic = $this->clinic();
        $a = $this->account($clinic);
        $b = $this->account($clinic);
        $message = new LaboratoryResearchChanged($clinic, 123, 'updated');
        $a->removeRole('laborant');
        $b->delete();
        $this->assertSame([], $message->broadcastOn());
    }

    public function test_empty_recipient_list_never_calls_broadcaster(): void
    {
        $clinic = $this->clinic();
        $user = $this->account($clinic);
        $message = new LaboratoryResearchChanged($clinic, 123, 'created');
        $this->ban($user, now()->subDay(), null);
        $factory = Mockery::mock(BroadcastingFactory::class);
        $factory->shouldNotReceive('connection');
        $this->assertSame([], $message->broadcastOn());
        (new BroadcastEvent($message))->handle($factory);
        $this->assertSame([], (new LaboratoryResearchChanged(0, 123, 'created'))->broadcastOn());
    }

    public function test_actual_channel_callbacks_deny_shared_and_cross_user_subscriptions(): void
    {
        $clinic = $this->clinic();
        $other = $this->clinic();
        $a = $this->account($clinic);
        $b = $this->account($clinic);
        $callbacks = [];
        Broadcast::shouldReceive('channel')->twice()->andReturnUsing(
            static function ($name, $callback, $options) use (&$callbacks): void {
                $callbacks[$name] = $callback;
            }
        );
        require base_path('routes/laboratory-channels.php');
        $old = $callbacks['laboratory.clinic.{clinicId}'];
        $personal = $callbacks['laboratory.clinic.{clinicId}.user.{userId}'];
        $this->assertFalse($old($a, (string) $clinic));
        $this->assertTrue($personal($a, (string) $clinic, (string) $a->getKey()));
        $this->assertFalse($personal($a, (string) $clinic, (string) $b->getKey()));
        $this->assertFalse($personal($a, (string) $other, (string) $a->getKey()));
        $this->ban($a, now()->subDay(), null);
        $this->assertFalse($personal($a, (string) $clinic, (string) $a->getKey()));
        $this->assertTrue($personal($b, (string) $clinic, (string) $b->getKey()));
    }

    public function test_development_recipient_is_excluded_in_production(): void
    {
        $clinic = $this->clinic();
        $user = $this->account($clinic, 'laborant', 'doctor@doctor.ru');
        $this->app->instance('env', 'production');
        config(['app.debug' => true]);
        $this->assertSame([], (new LaboratoryResearchChanged($clinic, 123, 'created'))->broadcastOn());
        $this->assertFalse(RealtimeChannelAccess::laboratoryRecipient($user, (string) $clinic, $user->getKey()));
    }
}
