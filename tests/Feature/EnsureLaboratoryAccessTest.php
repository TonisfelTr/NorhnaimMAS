<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\EnsureLaboratoryAccess;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EnsureLaboratoryAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admins', 'web');
        Role::findOrCreate('laborant', 'web');
        Role::findOrCreate('clinic_admin', 'web');
        Role::findOrCreate('doctors', 'web');
        Role::findOrCreate('patients', 'web');
    }

    public function test_platform_admin_can_open_laboratory_without_laborant_role(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admins');

        $response = $this->runMiddleware($user);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_laborant_can_open_assigned_laboratory(): void
    {
        $clinic = Clinic::query()->create([
            'name' => 'Тестовая лаборатория',
            'address' => 'г. Томск, тестовый адрес',
        ]);

        $user = User::factory()->create();
        $user->forceFill([
            'laboratory_clinic_id' => $clinic->id,
        ])->save();

        $user->assignRole('laborant');

        $response = $this->runMiddleware($user);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_laborant_without_assigned_laboratory_is_denied(): void
    {
        $user = User::factory()->create();
        $user->assignRole('laborant');

        $this->expectException(HttpException::class);
        $this->runMiddleware($user);
    }

    public function test_doctor_or_clinic_admin_role_does_not_grant_laboratory_access(): void
    {
        $user = User::factory()->create();
        $user->assignRole('clinic_admin');
        $user->assignRole('doctors');

        $this->expectException(HttpException::class);
        $this->runMiddleware($user);
    }

    private function runMiddleware(User $user)
    {
        $request = Request::create('/laboratory', 'GET');
        $request->setUserResolver(static fn () => $user);

        return app(EnsureLaboratoryAccess::class)->handle(
            $request,
            static fn () => response('ok', 200)
        );
    }
}
