<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AccessPlanResource;
use App\Filament\Resources\AccessPlanResource\Pages\CreateAccessPlan;
use App\Filament\Resources\AccessPlanResource\Pages\EditAccessPlan;
use App\Models\AccessPlan;
use App\Models\User;
use App\View\Components\AccessPlans;
use Filament\Panel;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Mockery;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AccessPlanCatalogTest extends TestCase
{
    private bool $catalogTransaction = false;

    protected function setUp(): void
    {
        parent::setUp();
        // Unlike RefreshDatabase, do not drop tables or re-run clinical migrations.
        $connection = DB::connection();
        if (!app()->environment('testing') || $connection->getDriverName() !== 'pgsql'
            || $connection->getDatabaseName() !== 'testing'
            || $connection->getPdo()->query('SELECT pg_catalog.current_database()')->fetchColumn() !== 'testing') {
            throw new RuntimeException('AccessPlanCatalogTest requires the isolated PostgreSQL testing database.');
        }
        $connection->beginTransaction();
        $this->catalogTransaction = true;
        AccessPlan::query()->delete();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->catalogTransaction && DB::connection()->transactionLevel() > 0) {
                DB::connection()->rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function plan(string $code, array $overrides = []): AccessPlan
    {
        return AccessPlan::query()->create(array_replace([
            'code' => $code,
            'account_type' => AccessPlan::TYPE_PATIENT,
            'name' => 'Тариф '.$code,
            'eyebrow' => 'Доступ',
            'description' => 'Описание тарифа для теста.',
            'price_rub' => 490,
            'features' => [['label' => 'Мобильные напоминания', 'status' => 'planned']],
            'is_published' => true,
            'sort_order' => 20,
        ], $overrides));
    }

    public function test_catalog_filters_and_sorts_published_plans_by_audience(): void
    {
        $last = $this->plan('last', ['sort_order' => 30]);
        $first = $this->plan('first', ['sort_order' => 10]);
        $hidden = $this->plan('hidden', ['is_published' => false]);
        $clinic = $this->plan('clinic-test', ['account_type' => AccessPlan::TYPE_CLINIC, 'sort_order' => 1]);
        $doctor = $this->plan('doctor-test', ['account_type' => AccessPlan::TYPE_PRIVATE_DOCTOR, 'sort_order' => 2]);

        $data = (new AccessPlans())->render()->getData();
        $this->assertTrue($data['catalogReady']);
        $this->assertSame([$first->id, $last->id], $data['plans']->get('patient')->pluck('id')->all());
        $this->assertSame([$clinic->id, $doctor->id], $data['plans']->get('professional')->pluck('id')->all());
        $this->assertFalse($data['plans']->flatten(1)->contains('id', $hidden->id));
    }

    public function test_public_view_uses_current_database_prices_and_marks_planned_features(): void
    {
        $plan = $this->plan('visible', ['name' => 'Новый тариф', 'price_rub' => 14900, 'is_starting_price' => true]);
        $this->plan('hidden', ['name' => 'Скрытый тариф', 'is_published' => false]);
        $html = (new AccessPlans())->render()->render();
        $this->assertStringContainsString('Новый тариф', $html);
        $this->assertStringContainsString('14 900 ₽', $html);
        $this->assertStringContainsString('В планах', $html);
        $this->assertStringNotContainsString('Скрытый тариф', $html);
        $plan->update(['price_rub' => 17500, 'name' => 'Изменённый тариф']);
        $html = (new AccessPlans())->render()->render();
        $this->assertStringContainsString('17 500 ₽', $html);
        $this->assertStringContainsString('Изменённый тариф', $html);
        $this->assertStringNotContainsString('14 900 ₽', $html);
        $plan->update(['is_published' => false]);
        $this->assertStringNotContainsString('Изменённый тариф', (new AccessPlans())->render()->render());
    }

    public function test_admin_text_is_escaped_in_public_card(): void
    {
        $payload = '<img src=x onerror=alert(1)>';
        $this->plan('escaped', [
            'name' => $payload, 'description' => $payload, 'eyebrow' => $payload, 'note' => $payload,
            'features' => [['label' => $payload, 'status' => 'planned']],
        ]);
        $html = (new AccessPlans())->render()->render();
        $this->assertStringNotContainsString($payload, $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function test_guest_ctas_use_existing_registration_types_without_payment(): void
    {
        $this->plan('free', ['price_rub' => 0]);
        $this->plan('doctor-test', ['account_type' => AccessPlan::TYPE_PRIVATE_DOCTOR]);
        $this->plan('clinic-test', ['account_type' => AccessPlan::TYPE_CLINIC]);
        $html = (new AccessPlans())->render()->render();
        $this->assertStringContainsString('data-nh-register="patient"', $html);
        $this->assertStringContainsString('data-nh-register="private_doctor"', $html);
        $this->assertStringContainsString('data-nh-register="clinic"', $html);
        $this->assertStringContainsString('платные подписки пока не подключаются', $html);
    }

    public function test_filament_can_create_edit_and_unpublish_catalogue_plan(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        $admin = User::factory()->create(['login' => 'catalog-admin-'.Str::random(8)]);
        $admin->assignRole(Role::findOrCreate('admins', $panel->getAuthGuard()));
        $this->actingAs($admin, $panel->getAuthGuard());
        $this->assertTrue(AccessPlanResource::canCreate());

        Livewire::test(CreateAccessPlan::class)
            ->fillForm([
                'code' => 'filament-catalog-test',
                'account_type' => AccessPlan::TYPE_CLINIC,
                'name' => 'Тестовый тариф клиники',
                'eyebrow' => 'Клиническая работа',
                'description' => 'Описание тарифа для теста.',
                'note' => 'Тест',
                'price_rub' => 14900,
                'sort_order' => 20,
                'is_starting_price' => true,
                'is_published' => true,
                'is_featured' => false,
                'features' => [['label' => 'Тестовая возможность', 'status' => 'planned']],
            ])
            ->call('create')->assertHasNoFormErrors();

        $plan = AccessPlan::query()->where('code', 'filament-catalog-test')->firstOrFail();
        $this->assertSame(14900, $plan->price_rub);
        $this->assertSame('planned', $plan->features[0]['status']);
        $this->assertTrue($plan->is_published);
        Livewire::test(EditAccessPlan::class, ['record' => $plan->getRouteKey()])
            ->fillForm(['price_rub' => 17500, 'is_published' => false])
            ->call('save')->assertHasNoFormErrors();
        $plan->refresh();
        $this->assertSame(17500, $plan->price_rub);
        $this->assertFalse($plan->is_published);
        $this->assertSame(AccessPlan::TYPE_CLINIC, $plan->account_type);
        $this->assertSame('filament-catalog-test', $plan->code);
        $this->assertFalse(AccessPlan::query()->published()->whereKey($plan->id)->exists());
    }

    public function test_catalog_administration_is_restricted_to_verified_platform_admins(): void
    {
        $panel = Panel::make()->id('admin');
        foreach ([[true, true, true, true], [false, true, true, false], [true, false, true, false], [true, true, false, false]] as [$admin, $verified, $access, $expected]) {
            $user = Mockery::mock(User::class)->makePartial();
            $user->shouldReceive('hasRole')->with('admins')->andReturn($admin);
            $user->shouldReceive('hasVerifiedEmail')->andReturn($verified);
            $user->shouldReceive('canAccessPanel')->with($panel)->andReturn($access);
            $this->assertSame($expected, AccessPlanResource::allows($user, $panel));
        }
        $this->assertFalse(AccessPlanResource::allows(null, $panel));
        $this->assertFalse(AccessPlanResource::allows(null, Panel::make()->id('doctor')));
        $record = new AccessPlan();
        $this->assertFalse(AccessPlanResource::canDelete($record));
        $this->assertFalse(AccessPlanResource::canDeleteAny());
        $this->assertFalse(AccessPlanResource::canReplicate($record));
    }
}
