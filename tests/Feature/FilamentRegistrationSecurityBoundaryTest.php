<?php

namespace Tests\Feature;

use App\Filament\Resources\BannedResource;
use App\Filament\Resources\BannedResource\Pages\CreateBanned;
use App\Filament\Resources\BannedResource\Pages\EditBanned;
use App\Filament\Resources\BannedResource\Pages\ListBanneds;
use App\Filament\Resources\NurseResource;
use App\Filament\Resources\PermissionResource;
use App\Filament\Resources\RoleResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Support\ModerationFormData;
use App\Http\Middleware\AdminpanelMiddleware;
use App\Models\Banned;
use App\Models\Nurse;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FilamentRegistrationSecurityBoundaryTest extends TestCase
{
    private function panel(): Panel
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        return $panel;
    }

    private function actor(bool $admin, bool $verified = true, bool $panelAccess = true): User
    {
        $panel = $this->panel();
        $actor = Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id' => 123]);
        $actor->shouldReceive('hasRole')->with('admins')->andReturn($admin);
        $actor->shouldReceive('hasVerifiedEmail')->andReturn($verified);
        $actor->shouldReceive('canAccessPanel')->with($panel)->andReturn($panelAccess);
        Auth::guard($panel->getAuthGuard())->setUser($actor);
        return $actor;
    }

    public static function directories(): array
    {
        return [
            [UserResource::class, User::class, 'User', 'Users'],
            [NurseResource::class, Nurse::class, 'Nurse', 'Nurses'],
            [RoleResource::class, Role::class, 'Role', 'Roles'],
            [PermissionResource::class, Permission::class, 'Permission', 'Permissions'],
        ];
    }

    #[DataProvider('directories')]
    public function test_mutations_are_denied_even_for_platform_admin(string $resource, string $model, string $name, string $plural): void
    {
        $this->actor(true);
        $record = new $model();
        $this->assertFalse($resource::canCreate());
        $this->assertFalse($resource::canEdit($record));
        $this->assertFalse($resource::canDelete($record));
        $this->assertFalse($resource::canDeleteAny());
        $this->assertFalse($resource::canForceDelete($record));
        $this->assertFalse($resource::canForceDeleteAny());
        $this->assertFalse($resource::canRestore($record));
        $this->assertFalse($resource::canRestoreAny());
        $this->assertFalse($resource::canReplicate($record));
        $this->assertFalse($resource::canReorder());
        $create = $resource . '\\Pages\\Create' . $name;
        $edit = $resource . '\\Pages\\Edit' . $name;
        $this->forbidden(fn () => (new $create())->mount());
        $this->forbidden(fn () => (new $create())->hydrate());
        $this->forbidden(fn () => (new \ReflectionMethod($create, 'handleRecordCreation'))->invoke(new $create(), ['roles' => [1], 'user_id' => 42]));
        $this->forbidden(fn () => (new $edit())->mount('1'));
        $this->forbidden(fn () => (new $edit())->hydrate());
        $this->forbidden(fn () => (new \ReflectionMethod($edit, 'handleRecordUpdate'))->invoke(new $edit(), $record, ['roles' => [1], 'user_id' => 42]));
    }

    #[DataProvider('directories')]
    public function test_delegated_panel_access_does_not_open_sensitive_directories(string $resource, string $model, string $name, string $plural): void
    {
        $this->actor(false);
        $this->assertFalse($resource::canViewAny());
        $this->assertFalse($resource::canView(new $model()));
        $list = $resource . '\\Pages\\List' . $plural;
        $this->forbidden(fn () => (new $list())->mount());
        $this->forbidden(fn () => (new $list())->hydrate());
    }

    public function test_view_user_and_old_doctor_creation_helper_are_protected(): void
    {
        $this->actor(false);
        $this->forbidden(fn () => (new ViewUser())->mount('1'));
        $this->forbidden(fn () => (new ViewUser())->hydrate());
        $this->forbidden(fn () => UserResource::showBalanceHistory(new User()));
        $this->actor(true);
        $this->forbidden(fn () => UserResource::saveDoctorProfile(new User(), ['doctor_clinic_mode' => 'new']));
        $this->assertSame([], (new \ReflectionMethod(ViewUser::class, 'mutateFormDataBeforeFill'))->invoke(new ViewUser(), ['password' => 'hash', 'remember_token' => 'secret', 'email' => 'x']));
    }

    public static function panelCases(): array
    {
        return [
            'public with elevated role' => [true, true, true, false],
            'public with delegated permission' => [true, false, true, false],
            'legacy admin' => [false, true, false, true],
            'legacy delegated' => [false, false, true, true],
            'legacy ordinary' => [false, false, false, false],
        ];
    }

    #[DataProvider('panelCases')]
    public function test_panel_gate_and_middleware_use_the_same_boundary(bool $public, bool $admin, bool $permission, bool $expected): void
    {
        $panel = $this->panel();
        $user = Mockery::mock(User::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $user->shouldReceive('hasPublicRegistrationRequest')->andReturn($public);
        $user->shouldReceive('hasRole')->with('admins')->andReturn($admin);
        $user->shouldReceive('checkPermissionTo')->with('adminpanel_see')->andReturn($permission);
        $this->assertSame($expected, $user->canAccessPanel($panel));
        $request = Request::create('/admin');
        $request->setUserResolver(fn ($guard = null) => $user);
        $call = fn () => (new AdminpanelMiddleware())->handle($request, fn () => response('OK'));
        if ($expected) {
            $this->assertSame(200, $call()->getStatusCode());
        } else {
            $this->forbidden($call);
        }
    }

    public function test_moderation_denies_delegated_users_before_lookup_or_write(): void
    {
        $this->actor(false);
        $this->assertFalse(BannedResource::canViewAny());
        $this->assertFalse(BannedResource::canCreate());
        $this->assertFalse(BannedResource::canEdit(new Banned()));
        $this->assertFalse(BannedResource::canDelete(new Banned()));
        $this->forbidden(fn () => (new ListBanneds())->hydrate());
        $this->forbidden(fn () => (new CreateBanned())->hydrate());
        $this->forbidden(fn () => (new EditBanned())->mount('1'));
        $this->forbidden(fn () => (new EditBanned())->hydrate());
        $this->forbidden(fn () => ModerationFormData::forCreate([]));
        $this->forbidden(fn () => ModerationFormData::forUpdate([]));
    }

    public function test_unverified_admin_cannot_moderate_or_view_sensitive_directories(): void
    {
        $this->actor(true, false);
        $this->assertFalse(UserResource::canViewAny());
        $this->assertFalse(BannedResource::canCreate());
        $this->forbidden(fn () => ModerationFormData::forCreate([]));
    }

    private function fakePresence(): void
    {
        $verifier = Mockery::mock(PresenceVerifierInterface::class);
        $verifier->shouldReceive('getCount')->andReturn(1);
        Validator::getFacadeRoot()->setPresenceVerifier($verifier);
    }

    public function test_moderation_payload_uses_real_actor_and_immutable_identity(): void
    {
        $this->actor(true);
        $this->fakePresence();
        $payload = ['user_id' => 42, 'admin_id' => 999, 'rule_id' => 2, 'from' => '2026-11-25', 'to' => '2026-12-01', 'deleted_at' => '2026-11-25', 'id' => 7];
        $created = ModerationFormData::forCreate($payload);
        $this->assertSame(123, $created['admin_id']);
        $this->assertSame(42, $created['user_id']);
        $this->assertArrayNotHasKey('deleted_at', $created);
        $updated = ModerationFormData::forUpdate($payload);
        $this->assertSame(['rule_id' => 2, 'from' => '2026-11-25 00:00:00', 'to' => '2026-12-01 23:59:59'], $updated);
        $this->assertSame('2026-11-25 00:00:00', $created['from']);
        $this->assertSame('2026-12-01 23:59:59', $created['to']);
        $payload['to'] = null;
        $this->assertNull(ModerationFormData::forCreate($payload)['to']);
        $this->assertNull(ModerationFormData::forUpdate($payload)['to']);
        $this->assertFalse(BannedResource::canDeleteAny());
    }

    public function test_moderation_rejects_reversed_dates(): void
    {
        $this->actor(true);
        $this->fakePresence();
        $this->expectException(ValidationException::class);
        ModerationFormData::forCreate(['user_id' => 42, 'rule_id' => 2, 'from' => '2026-12-01', 'to' => '2026-11-25']);
    }

    private function forbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP 403');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
