<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\DevelopmentAccountsAuthenticationMiddleware;
use App\Http\Middleware\EnsureAccountNotBanned;
use App\Models\Banned;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use App\Support\RealtimeChannelAccess;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DevelopmentAuthRealtimeBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function account(?string $email = null): User
    {
        $id = Str::random(20);
        return User::query()->forceCreate([
            'login' => 'security_'.$id,
            'email' => $email ?? $id.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
    }

    private function mode(string $env, bool $debug, bool $dusk = false): void
    {
        $this->app->instance('env', $env);
        config(['app.debug' => $debug, 'development_auth.dusk_enabled' => $dusk]);
    }

    private function ban(User $user): Banned
    {
        $rule = DB::table('rules')->insertGetId([
            'point' => '1',
            'text' => 'Development authentication boundary test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return Banned::query()->forceCreate([
            'user_id' => $user->getKey(), 'admin_id' => $user->getKey(), 'rule_id' => $rule,
            'from' => now()->subDay()->toDateTimeString(), 'to' => null,
        ]);
    }

    public function test_development_account_and_dusk_environment_matrix(): void
    {
        foreach (['production', 'staging'] as $env) {
            $this->mode($env, true, true);
            $this->assertFalse(DevelopmentAuthAccess::allowsAccount(' ADMIN@ADMIN.RU '));
            $this->assertFalse(DevelopmentAuthAccess::duskEnabled());
            $this->assertTrue(DevelopmentAuthAccess::allowsAccount('regular@example.test'));
        }
        foreach (['local', 'testing'] as $env) {
            $this->mode($env, true);
            $this->assertTrue(DevelopmentAuthAccess::allowsAccount('doctor@doctor.ru'));
            $this->assertFalse(DevelopmentAuthAccess::duskEnabled());
            $this->mode($env, true, true);
            $this->assertTrue(DevelopmentAuthAccess::duskEnabled());
            $this->mode($env, false, true);
            $this->assertFalse(DevelopmentAuthAccess::duskEnabled());
            $this->assertFalse(DevelopmentAuthAccess::allowsAccount('patient@patient.ru'));
        }
    }

    public function test_dusk_named_route_is_denied_before_handler_even_if_cached(): void
    {
        // A named route still present in the router simulates a stale route cache.
        Route::get('/__dusk-boundary-test', static fn () => response('test handler'))
            ->name('dusk.boundary-test');
        $this->mode('local', true);
        $this->get('/__dusk-boundary-test')->assertNotFound();
        $this->mode('production', true, true);
        $this->get('/__dusk-boundary-test')->assertNotFound();
        $this->mode('staging', true, true);
        $this->get('/__dusk-boundary-test')->assertNotFound();
        $this->mode('testing', true, true);
        $this->get('/__dusk-boundary-test')->assertOk()->assertSee('test handler');
    }

    public function test_installed_dusk_routes_are_denied_without_opt_in(): void
    {
        if (!class_exists(\Laravel\Dusk\DuskServiceProvider::class)) {
            $this->assertFalse(Route::has('dusk.login'));
            return;
        }
        $this->mode('local', true);
        $this->assertTrue(Route::has('dusk.login'));
        $user = $this->account();
        $this->get(route('dusk.login', ['userId' => $user->getKey()], false))->assertNotFound();
        $this->assertGuest('web');
    }

    public function test_filament_denies_development_admin_outside_local_debug(): void
    {
        $user = $this->account('admin@admin.ru');
        $user->assignRole(Role::findOrCreate('admins', 'web'));
        $panel = Filament::getPanel('admin');
        $this->mode('local', true);
        $this->assertTrue($user->canAccessPanel($panel));
        $this->mode('production', true);
        $this->assertFalse($user->canAccessPanel($panel));
        $this->actingAs($user, 'web')
            ->withSession(['security_probe' => 'must be cleared'])
            ->getJson('/admin')
            ->assertForbidden()
            ->assertJsonPath('message', 'Неправильный логин или пароль.')
            ->assertSessionMissing('security_probe');
        $this->assertGuest('web');
    }

    public function test_active_ban_clears_existing_admin_panel_session(): void
    {
        $user = $this->account();
        $user->assignRole(Role::findOrCreate('admins', 'web'));
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->ban($user);

        $this->actingAs($user, 'web')
            ->withSession(['security_probe' => 'must be cleared'])
            ->getJson('/admin')
            ->assertForbidden()
            ->assertJsonPath('message', 'Ваш аккаунт заблокирован.')
            ->assertSessionMissing('security_probe');
        $this->assertGuest('web');
    }

    public function test_legacy_development_session_cannot_use_real_api_in_production(): void
    {
        $user = $this->account('doctor@doctor.ru');
        $user->assignRole(Role::findOrCreate('doctors', 'web'));
        $this->mode('production', true);
        $this->actingAs($user, 'web')->getJson('/api/doctors/search-patients')->assertForbidden();
        $this->assertGuest('web');
    }

    public function test_banned_doctor_cannot_use_real_api_route(): void
    {
        $user = $this->account();
        $user->assignRole(Role::findOrCreate('doctors', 'web'));
        $this->ban($user);
        $this->actingAs($user, 'web')->getJson('/api/doctors/search-patients')->assertForbidden();
        $this->assertGuest('web');
    }

    public function test_real_login_and_laboratory_login_reject_development_email(): void
    {
        $user = $this->account('doctor@doctor.ru');
        $user->assignRole(Role::findOrCreate('laborant', 'web'));
        $this->mode('production', true);

        foreach (['/log/in', '/laboratory/login'] as $path) {
            // Simulating production re-enables Laravel's CSRF validation.
            // A valid session token lets the request reach the actual login guard.
            $token = Str::random(40);
            $this->withSession(['_token' => $token])
                ->postJson($path, [
                    'email' => $user->email,
                    'password' => 'Test-only-password-123!',
                    '_token' => $token,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('email')
                ->assertJsonPath('errors.email.0', 'Неправильный логин или пароль.');
            $this->assertGuest('web');
        }
    }

    public function test_patient_channel_identity_role_and_active_ban(): void
    {
        $user = $this->account();
        $id = (string) $user->getKey();
        $this->assertTrue(RealtimeChannelAccess::personal($user, $id));
        $this->assertFalse(RealtimeChannelAccess::patient($user, $id));
        $user->assignRole(Role::findOrCreate('patients', 'web'));
        $this->assertTrue(RealtimeChannelAccess::patient($user, $id));
        $this->assertFalse(RealtimeChannelAccess::patient($user, '0'));
        $ban = $this->ban($user);
        $this->assertFalse(RealtimeChannelAccess::personal($user, $id));
        $this->assertFalse(RealtimeChannelAccess::patient($user, $id));
        $ban->delete();
        $this->assertTrue(RealtimeChannelAccess::patient($user, $id));
    }

    public function test_legacy_laboratory_channel_is_scoped_and_checks_ban(): void
    {
        $user = $this->account();
        $user->assignRole(Role::findOrCreate('laborant', 'web'));
        // Test authorization without changing any actual clinic relationship.
        $user->forceFill(['laboratory_clinic_id' => 42]);
        $this->assertTrue(RealtimeChannelAccess::legacyLaboratory($user, '42'));
        $this->assertFalse(RealtimeChannelAccess::legacyLaboratory($user, '43'));
        $this->assertFalse(RealtimeChannelAccess::legacyLaboratory($user, 'bad'));
        $this->ban($user);
        $this->assertFalse(RealtimeChannelAccess::legacyLaboratory($user, '42'));
    }

    public function test_development_user_cannot_subscribe_in_production(): void
    {
        $user = $this->account('patient@patient.ru');
        $user->assignRole(Role::findOrCreate('patients', 'web'));
        $this->mode('production', true);
        $this->assertFalse(RealtimeChannelAccess::personal($user, $user->getKey()));
        $this->assertFalse(RealtimeChannelAccess::patient($user, $user->getKey()));
    }

    public function test_real_api_and_broadcast_routes_have_account_guards(): void
    {
        $router = app('router');
        $names = ['api.patients.search', 'api-get-patients', 'api.store.labtemplate', 'patients.notifications.ws-auth'];
        foreach ($names as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $router->gatherRouteMiddleware($route);
            $this->assertContains(EnsureAccountNotBanned::class, $middleware, $name);
            $this->assertContains(DevelopmentAccountsAuthenticationMiddleware::class, $middleware, $name);
        }
    }
}
