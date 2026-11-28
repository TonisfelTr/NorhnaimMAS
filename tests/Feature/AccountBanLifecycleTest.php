<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\EnsureAccountNotBanned;
use App\Models\Banned;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountBanLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function account(): User
    {
        $id = Str::random(20);
        return User::query()->forceCreate([
            'login' => 'ban_'.$id,
            'email' => $id.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
    }

    private function ban(User $user, string $from, ?string $to): Banned
    {
        $rule = DB::table('rules')->insertGetId([
            'point' => '1',
            'text' => 'Account ban lifecycle test',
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

    public function test_future_expired_current_and_indefinite_bans(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 12:00:00', config('app.timezone')));
        $user = $this->account();
        $this->ban($user, '2026-11-26 00:00:00', '2026-11-27 23:59:59');
        $this->ban($user, '2026-11-20 00:00:00', '2026-11-24 23:59:59');
        $this->assertFalse(Banned::isActiveFor($user->getKey()));

        $current = $this->ban($user, '2026-11-25 00:00:00', '2026-11-25 23:59:59');
        $this->assertTrue(Banned::isActiveFor($user->getKey()));
        $this->assertFalse(Banned::isActiveFor($this->account()->getKey()));
        $current->delete();
        $this->assertFalse(Banned::isActiveFor($user->getKey()));

        $indefinite = $this->ban($user, '2026-11-25 12:00:00', null);
        $this->assertTrue(Banned::isActiveFor($user->getKey()));
        $this->assertNull($indefinite->fresh()->to);
        $this->assertSame('Бессрочно', $indefinite->to_formatted);
        $indefinite->delete();
        $this->assertFalse(Banned::isActiveFor($user->getKey()));
    }

    public function test_end_is_inclusive_and_expiry_is_immediate_after_end(): void
    {
        $user = $this->account();
        $this->ban($user, '2026-11-25 00:00:00', '2026-11-25 23:59:59');
        $this->travelTo(Carbon::parse('2026-11-25 23:59:59', config('app.timezone')));
        $this->assertTrue(Banned::isActiveFor($user->getKey()));
        $this->travelTo(Carbon::parse('2026-11-26 00:00:00', config('app.timezone')));
        $this->assertFalse(Banned::isActiveFor($user->getKey()));
    }

    public function test_existing_session_is_denied_and_logged_out_on_next_web_request(): void
    {
        Route::middleware('web')->get('/__account-ban-test', static fn () => response('OK'));
        $user = $this->account();
        $this->actingAs($user, 'web')->get('/__account-ban-test')->assertOk();
        $this->ban($user, now()->subDay()->toDateTimeString(), null);
        $this->getJson('/__account-ban-test')->assertForbidden()->assertJson(['message' => 'Ваш аккаунт заблокирован.']);
        $this->assertGuest('web');
    }

    public function test_active_ban_blocks_filament_even_for_legacy_admin(): void
    {
        $user = $this->account();
        $user->assignRole(Role::findOrCreate('admins', 'web'));
        $panel = Filament::getPanel('admin');
        $this->assertTrue($user->canAccessPanel($panel));
        $ban = $this->ban($user, now()->subDay()->toDateTimeString(), null);
        $this->assertFalse($user->canAccessPanel($panel));
        $this->actingAs($user, 'web')->get('/admin')->assertForbidden();
        $ban->delete();
        $this->assertTrue($user->fresh()->canAccessPanel($panel));
    }

    public function test_livewire_and_broadcast_authorization_are_denied_before_handlers(): void
    {
        foreach (['/livewire/update', '/broadcasting/auth'] as $path) {
            $user = $this->account();
            $this->ban($user, now()->subDay()->toDateTimeString(), null);
            $this->actingAs($user, 'web')->postJson($path, [])->assertForbidden();
            $this->assertGuest('web');
        }
    }

    public function test_api_middleware_rejects_authenticated_banned_user(): void
    {
        Route::middleware('api')->get('/__account-ban-api-test', static fn () => response()->json(['ok' => true]));
        $user = $this->account();
        $this->actingAs($user, 'web')->getJson('/__account-ban-api-test')->assertOk();
        $this->ban($user, now()->subDay()->toDateTimeString(), null);
        $this->getJson('/__account-ban-api-test')->assertForbidden();
    }
}
