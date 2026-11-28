<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Support\RegistrationDirectoryAccess;
use App\Models\RegistryRecord;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FilamentRegistryAccessBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_removed_registry_resource_and_pages_cannot_be_loaded(): void
    {
        $resource = 'App\\Filament\\Resources\\RegistryRecordResource';
        foreach ([
            $resource,
            $resource . '\\Pages\\ListRegistryRecords',
            $resource . '\\Pages\\CreateRegistryRecord',
            $resource . '\\Pages\\EditRegistryRecord',
        ] as $class) {
            $this->assertFalse(class_exists($class), $class . ' must not be restored.');
        }
    }

    public function test_admin_panel_has_no_resource_for_clinic_registry_records(): void
    {
        $panel = Filament::getPanel('admin');
        foreach ($panel->getResources() as $resource) {
            $this->assertFalse(
                is_a($resource::getModel(), RegistryRecord::class, true),
                $resource . ' exposes clinic registry records in the platform panel.'
            );
        }
        // The legitimate domain model must remain available to clinical workflows.
        $this->assertTrue(class_exists(RegistryRecord::class));
    }

    public function test_old_admin_registry_routes_are_not_registered(): void
    {
        foreach (['index', 'create', 'view', 'edit'] as $page) {
            $this->assertFalse(Route::has('filament.admin.resources.registry-records.' . $page));
        }
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $uri = trim($route->uri(), '/');
            $action = $route->getActionName();
            $this->assertFalse(
                str_starts_with($name, 'filament.admin.resources.registry-records.')
                || $uri === 'admin/registry-records'
                || str_starts_with($uri, 'admin/registry-records/')
                || str_contains($action, 'App\\Filament\\Resources\\RegistryRecordResource'),
                'Obsolete registry route: ' . $uri
            );
        }
    }

    public function test_verified_platform_admin_cannot_open_old_registry_urls(): void
    {
        $suffix = Str::random(20);
        $admin = User::query()->forceCreate([
            'login' => 'registry_boundary_' . $suffix,
            'email' => $suffix . '@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
        $admin->assignRole(Role::findOrCreate('admins', 'web'));
        $panel = Filament::getPanel('admin');
        $this->assertTrue(RegistrationDirectoryAccess::allows($admin, $panel));

        $this->actingAs($admin, 'web');
        foreach ([
            '/admin/registry-records',
            '/admin/registry-records/create',
            '/admin/registry-records/1',
            '/admin/registry-records/1/edit',
        ] as $uri) {
            $this->get($uri)->assertNotFound();
        }
        $this->assertAuthenticatedAs($admin, 'web');
    }
}
