<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AdminOrPermissionMiddleware;
use App\Http\Middleware\AdminOrRoleMiddleware;
use App\Http\Middleware\AdminOrRoleOrPermissionMiddleware;
use App\Http\Middleware\AdminpanelMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminSpatieMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admins', 'patients', 'doctors', 'clinic_admin', 'laborant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Permission::findOrCreate('test.permission', 'web');
    }

    public function test_admins_bypass_spatie_role_middleware(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        $response = $this->runMiddleware(
            AdminOrRoleMiddleware::class,
            $admin,
            ['patients']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_admins_bypass_spatie_permission_middleware(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        $response = $this->runMiddleware(
            AdminOrPermissionMiddleware::class,
            $admin,
            ['permission.that.does.not.exist']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_admins_bypass_spatie_role_or_permission_middleware(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        $response = $this->runMiddleware(
            AdminOrRoleOrPermissionMiddleware::class,
            $admin,
            ['patients|test.permission']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_non_admin_role_checks_keep_spatie_behavior(): void
    {
        $patient = User::factory()->create();
        $patient->assignRole('patients');

        $response = $this->runMiddleware(
            AdminOrRoleMiddleware::class,
            $patient,
            ['patients']
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->expectException(UnauthorizedException::class);

        $this->runMiddleware(
            AdminOrRoleMiddleware::class,
            $patient,
            ['doctors']
        );
    }

    public function test_non_admin_permission_checks_keep_spatie_behavior(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('test.permission');

        $response = $this->runMiddleware(
            AdminOrPermissionMiddleware::class,
            $user,
            ['test.permission']
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->expectException(UnauthorizedException::class);

        $this->runMiddleware(
            AdminOrPermissionMiddleware::class,
            $user,
            ['missing.permission']
        );
    }

    public function test_admins_bypass_laravel_gate_abilities(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        Auth::guard('web')->setUser($admin);

        $this->assertTrue(Gate::allows('ability.without.policy.or.permission'));
    }

    public function test_admins_can_pass_adminpanel_middleware_without_permission(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admins');

        $request = Request::create('/admin', 'GET');
        $request->setUserResolver(static fn () => $admin);

        $response = app(AdminpanelMiddleware::class)->handle(
            $request,
            static fn () => response('ok', 200)
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    private function runMiddleware(string $class, User $user, array $parameters = [])
    {
        Auth::guard('web')->setUser($user);

        $request = Request::create('/middleware-test', 'GET');
        $request->setUserResolver(static fn () => $user);

        return app($class)->handle(
            $request,
            static fn () => response('ok', 200),
            ...$parameters
        );
    }
}
