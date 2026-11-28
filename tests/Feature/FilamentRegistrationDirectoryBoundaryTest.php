<?php

namespace Tests\Feature;

use App\Filament\Resources\ClinicResource;
use App\Filament\Resources\ClinicResource\Pages\CreateClinic;
use App\Filament\Resources\ClinicResource\Pages\EditClinic;
use App\Filament\Resources\DoctorResource;
use App\Filament\Resources\DoctorResource\Pages\CreateDoctor;
use App\Filament\Resources\DoctorResource\Pages\EditDoctor;
use App\Filament\Resources\PatientResource;
use App\Filament\Resources\PatientResource\Pages\CreatePatient;
use App\Filament\Resources\PatientResource\Pages\EditPatient;
use App\Filament\Support\RegistrationDirectoryAccess;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Auth;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FilamentRegistrationDirectoryBoundaryTest extends TestCase
{
    public static function resources(): array
    {
        return [
            'doctor' => [DoctorResource::class, Doctor::class],
            'clinic' => [ClinicResource::class, Clinic::class],
            'patient' => [PatientResource::class, Patient::class],
        ];
    }

    #[DataProvider('resources')]
    public function test_direct_create_and_destructive_abilities_are_disabled(string $resource, string $model): void
    {
        $record = new $model();
        $this->assertFalse($resource::canCreate());
        $this->assertFalse($resource::canDelete($record));
        $this->assertFalse($resource::canDeleteAny());
        $this->assertFalse($resource::canForceDelete($record));
        $this->assertFalse($resource::canForceDeleteAny());
        $this->assertFalse($resource::canRestore($record));
        $this->assertFalse($resource::canRestoreAny());
        $this->assertFalse($resource::canReplicate($record));
        $this->assertFalse($resource::canReorder());
    }

    public static function deniedCreatePages(): array
    {
        return [[CreateDoctor::class], [CreateClinic::class], [CreatePatient::class]];
    }

    #[DataProvider('deniedCreatePages')]
    public function test_create_page_mount_denies_access(string $page): void
    {
        $this->assertForbiddenCall(fn () => (new $page())->mount());
    }

    #[DataProvider('deniedCreatePages')]
    public function test_stale_create_component_hydration_denies_access(string $page): void
    {
        $this->assertForbiddenCall(fn () => (new $page())->hydrate());
    }

    public function test_patient_edit_is_denied_before_lookup_and_on_hydration(): void
    {
        $this->assertFalse(PatientResource::canEdit(new Patient()));
        $this->assertForbiddenCall(fn () => (new EditPatient())->mount('1'));
        $this->assertForbiddenCall(fn () => (new EditPatient())->hydrate());
        $this->assertForbiddenCall(fn () => $this->invokeHook(new EditPatient(), 'handleRecordUpdate', new Patient(), ['user_id' => 5]));
    }

    public static function metadataPages(): array
    {
        return [
            [EditDoctor::class, 'about', Doctor::class, DoctorResource::class],
            [EditClinic::class, 'description', Clinic::class, ClinicResource::class],
        ];
    }

    #[DataProvider('metadataPages')]
    public function test_metadata_allowlist_drops_privileged_fields(string $page, string $field, string $model, string $resource): void
    {
        $payload = [
            $field => 'Public description', 'id' => 9, 'user_id' => 99, 'clinic_id' => 88,
            'parent_clinic_id' => 77, 'headmaster_id' => 66, 'status' => 'active',
            'accreditation_status' => 'verified', 'ready_for_telemedicine' => true,
            'medical_organization_id' => 7, 'services' => ['telemedicine'],
            'pricelists' => [['price' => 1]], 'diagnose_id' => 22,
        ];
        $this->assertSame([$field => 'Public description'], $this->invokeHook(new $page(), 'mutateFormDataBeforeSave', $payload));
        unset($payload[$field]);
        $this->assertSame([], $this->invokeHook(new $page(), 'mutateFormDataBeforeSave', $payload));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Auth::guard(Filament::getCurrentPanel()->getAuthGuard())->forgetUser();
        $this->assertFalse($resource::canEdit(new $model()));
        $this->assertForbiddenCall(fn () => $this->invokeHook(new $page(), 'handleRecordUpdate', new $model(), $payload));
    }

    public static function adminCases(): array
    {
        return [
            'verified platform admin' => [true, true, true, true],
            'non-admin' => [false, true, true, false],
            'unverified' => [true, false, true, false],
            'panel denied' => [true, true, false, false],
        ];
    }

    #[DataProvider('adminCases')]
    public function test_metadata_admin_gate(bool $role, bool $verified, bool $panelAccess, bool $expected): void
    {
        $panel = Panel::make()->id('admin');
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('admins')->andReturn($role);
        $user->shouldReceive('hasVerifiedEmail')->andReturn($verified);
        $user->shouldReceive('canAccessPanel')->with($panel)->andReturn($panelAccess);
        $this->assertSame($expected, RegistrationDirectoryAccess::allows($user, $panel));
    }

    public function test_patient_list_rejects_unauthenticated_actor(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Auth::guard(Filament::getCurrentPanel()->getAuthGuard())->forgetUser();
        $this->assertFalse(PatientResource::canViewAny());
    }

    private function invokeHook(object $page, string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod($page, $method))->invoke($page, ...$arguments);
    }

    private function assertForbiddenCall(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP 403.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
