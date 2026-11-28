<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Doctors\ReceptionController;
use App\Http\Middleware\DenyPlatformAdminReceptionAccess;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ReceptionRecordAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Str;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ClinicalReceptionAdminBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function account(string ...$roles): User
    {
        $suffix = Str::random(20);
        $user = User::query()->forceCreate([
            'login' => 'reception_boundary_'.$suffix,
            'email' => $suffix.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
        foreach ($roles as $role) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        return $user;
    }

    private function receptionRoutes(): array
    {
        $routes = [];
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if ($uri === 'doctors/reception' || str_starts_with($uri, 'doctors/reception/')
                || $uri === 'registration/registrar' || str_starts_with($uri, 'registration/registrar/')) {
                $routes[] = $route;
            }
        }
        $this->assertGreaterThanOrEqual(17, count($routes));
        return $routes;
    }

    public function test_all_reception_routes_are_guarded_before_bindings(): void
    {
        foreach ($this->receptionRoutes() as $route) {
            $middleware = app('router')->gatherRouteMiddleware($route);
            $guard = array_search(DenyPlatformAdminReceptionAccess::class, $middleware, true);
            $binding = array_search(SubstituteBindings::class, $middleware, true);
            $this->assertNotFalse($guard, $route->uri());
            if ($binding !== false) {
                $this->assertLessThan($binding, $guard, $route->uri());
            }
        }
    }

    public function test_platform_admin_is_denied_every_reception_route_even_in_debug_mode(): void
    {
        $admin = $this->account('admins');
        $this->actingAs($admin, 'web');
        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);
            foreach ($this->receptionRoutes() as $route) {
                $uri = '/'.preg_replace('/\{[^}]+\}/', '999999999', $route->uri());
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $this->json($method, $uri)->assertForbidden();
                }
            }
        }
        $this->assertAuthenticatedAs($admin, 'web');
    }

    public function test_admin_with_doctor_role_is_also_denied(): void
    {
        $admin = $this->account('admins', 'doctors');
        config(['app.debug' => true]);
        $this->actingAs($admin, 'web')->getJson('/doctors/reception')->assertForbidden();
        $this->getJson('/registration/registrar')->assertForbidden();
    }

    public function test_guard_does_not_block_other_users_or_administrative_registration_review(): void
    {
        $guard = app(DenyPlatformAdminReceptionAccess::class);
        $admin = $this->account('admins');
        $doctor = $this->account('doctors');
        foreach ([[$admin, '/registration/review/registry'], [$doctor, '/doctors/reception'],
            [$doctor, '/registration/registrar']] as [$user, $uri]) {
            $request = Request::create($uri);
            $request->setUserResolver(static fn () => $user);
            $this->assertSame(204, $guard->handle($request, static fn () => response()->noContent())->getStatusCode());
        }
    }

    public function test_legacy_query_scopes_do_not_unlock_missing_identity_in_debug(): void
    {
        config(['app.debug' => true]);
        $controller = app(ReceptionController::class);
        $patients = new ReflectionMethod(ReceptionController::class, 'receptionVisiblePatients');
        $records = new ReflectionMethod(ReceptionController::class, 'scopeReceptionRecords');
        $this->assertStringContainsString('1 = 0', $patients->invoke($controller, null, null, true)->toSql());
        $this->assertStringContainsString('1 = 0', $records->invoke($controller, RegistryRecord::query(), null, null, true)->toSql());
        $this->assertStringContainsString('doctor_id', $records->invoke($controller, RegistryRecord::query(), null, 123, true)->toSql());
        $this->assertSame([123], $records->invoke($controller, RegistryRecord::query(), null, 123, true)->getBindings());
    }

    public function test_record_ownership_requires_matching_clinic_or_own_clinicless_record(): void
    {
        $this->assertTrue(ReceptionRecordAccess::matches(10, 4, 10, 5));
        $this->assertFalse(ReceptionRecordAccess::matches(10, 4, 20, 4));
        $this->assertFalse(ReceptionRecordAccess::matches(0, 4, 20, 4));
        $this->assertTrue(ReceptionRecordAccess::matches(0, 4, 0, 4));
        $this->assertFalse(ReceptionRecordAccess::matches(0, 4, 0, 5));
        $this->assertFalse(ReceptionRecordAccess::matches(0, 0, 0, 0));
    }
}
