<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\PatientNotificationCountsChanged;
use App\Models\Banned;
use App\Models\User;
use App\Services\PatientNotificationRealtimePublisher;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PatientRealtimeDeliveryBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function account(?string $email = null): User
    {
        $id = Str::random(20);
        $user = User::query()->forceCreate([
            'login' => 'patient_realtime_'.$id,
            'email' => $email ?? $id.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::findOrCreate('patients', 'web'));
        return $user;
    }

    private function ban(User $user, mixed $from, mixed $to): Banned
    {
        $rule = DB::table('rules')->insertGetId([
            'point' => '1',
            'text' => 'Patient realtime delivery boundary test',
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

    private function message(User $user): PatientNotificationCountsChanged
    {
        return new PatientNotificationCountsChanged((int) $user->getKey(), 3, 5);
    }

    public function test_allowed_patient_keeps_existing_channel_and_payload(): void
    {
        $user = $this->account();
        $message = $this->message($user);
        $channels = $message->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertSame('private-patient.notifications.'.$user->getKey(), $channels[0]->name);
        $this->assertSame('patient.notifications.counts.updated', $message->broadcastAs());
        $this->assertSame(['unread' => 3, 'read' => 5], $message->broadcastWith());
    }

    public function test_broadcast_job_does_not_contact_reverb_after_recipient_is_banned(): void
    {
        $user = $this->account();
        $message = $this->message($user);
        $this->assertCount(1, $message->broadcastOn());
        // The event existed before the ban. The broadcaster must still not run.
        $this->ban($user, now()->subDay(), null);
        $this->assertSame([], $message->broadcastOn());
        $factory = Mockery::mock(BroadcastingFactory::class);
        $factory->shouldNotReceive('connection');
        (new BroadcastEvent($message))->handle($factory);
    }

    public function test_future_expired_and_revoked_bans_do_not_suppress_authorized_delivery(): void
    {
        $user = $this->account();
        $message = $this->message($user);
        $this->ban($user, now()->addDay(), null);
        $this->ban($user, now()->subDays(3), now()->subDay());
        $this->assertCount(1, $message->broadcastOn());
        $active = $this->ban($user, now()->subDay(), null);
        $this->assertSame([], $message->broadcastOn());
        $active->delete();
        $this->assertCount(1, $message->broadcastOn());
    }

    public function test_role_removal_deleted_account_and_invalid_id_stop_delivery(): void
    {
        $user = $this->account();
        $message = $this->message($user);
        $user->removeRole('patients');
        $this->assertSame([], $message->broadcastOn());
        $user->assignRole('patients');
        $this->assertCount(1, $message->broadcastOn());
        $user->delete();
        $this->assertSame([], $message->broadcastOn());
        $this->assertSame([], (new PatientNotificationCountsChanged(0, 3, 5))->broadcastOn());
    }

    public function test_publisher_skips_banned_recipient_but_not_another_patient(): void
    {
        $blocked = $this->account();
        $allowed = $this->account();
        $this->ban($blocked, now()->subDay(), null);
        // Event fake prevents a real HTTP request to Reverb.
        config(['broadcasting.connections.reverb.key' => 'realtime-test-only']);
        Event::fake([PatientNotificationCountsChanged::class]);
        $publisher = app(PatientNotificationRealtimePublisher::class);
        $publisher->publish((int) $blocked->getKey());
        Event::assertNotDispatched(PatientNotificationCountsChanged::class);
        $publisher->publish((int) $allowed->getKey());
        Event::assertDispatched(PatientNotificationCountsChanged::class,
            fn (PatientNotificationCountsChanged $message): bool =>
                $message->userId === (int) $allowed->getKey());
        Event::assertDispatchedTimes(PatientNotificationCountsChanged::class, 1);
    }

    public function test_development_patient_is_denied_in_production_even_with_debug(): void
    {
        $user = $this->account('patient@patient.ru');
        $this->app->instance('env', 'production');
        config(['app.debug' => true]);
        $this->assertSame([], $this->message($user)->broadcastOn());
    }
}
