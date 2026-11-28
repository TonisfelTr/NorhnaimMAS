<?php

namespace Tests\Feature;

use App\Filament\Resources\RuleResource;
use App\Filament\Resources\RuleResource\Pages\CreateRule;
use App\Filament\Resources\RuleResource\Pages\EditRule;
use App\Filament\Resources\RuleResource\Pages\ListRules;
use App\Filament\Support\RuleDirectory;
use App\Models\Banned;
use App\Models\Rule;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BanReasonDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function actor(bool $admin, bool $verified = true, bool $panelAccess = true): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        $actor = Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id' => 123]);
        $actor->shouldReceive('hasRole')->with('admins')->andReturn($admin);
        $actor->shouldReceive('hasVerifiedEmail')->andReturn($verified);
        $actor->shouldReceive('canAccessPanel')->with($panel)->andReturn($panelAccess);
        Auth::guard($panel->getAuthGuard())->setUser($actor);
    }

    private function rule(): Rule
    {
        return Rule::query()->create(['point' => '2.1', 'text' => 'Test reason']);
    }

    private function ban(Rule $rule): Banned
    {
        $id = Str::random(20);
        $user = User::query()->forceCreate([
            'login' => 'rule_test_'.$id,
            'email' => $id.'@example.test',
            'password' => 'Test-only-password-123!',
            'email_verified_at' => now(),
        ]);
        return Banned::query()->create([
            'user_id' => $user->getKey(), 'admin_id' => $user->getKey(),
            'rule_id' => $rule->getKey(),
            'from' => now()->subDay()->toDateTimeString(), 'to' => null,
        ]);
    }

    public function test_platform_admin_can_create_edit_and_delete_unused_reason(): void
    {
        $this->actor(true);
        $this->assertTrue(RuleResource::canViewAny());
        $rule = RuleDirectory::create(['point' => ' 3.2 ', 'text' => ' Reason ', 'id' => 99999]);
        $this->assertNotEquals(99999, $rule->getKey());
        $this->assertSame('3.2', $rule->point);
        $this->assertSame('Reason', $rule->text);
        $this->assertTrue(RuleResource::canEdit($rule));
        $rule = RuleDirectory::update($rule, ['point' => '3.3', 'text' => 'Revised', 'id' => 99999]);
        $this->assertSame('3.3', $rule->fresh()->point);
        $this->assertSame('Revised', $rule->fresh()->text);
        $this->assertTrue(RuleResource::canDelete($rule));
        $this->assertFalse(RuleResource::canDeleteAny());
        RuleDirectory::delete($rule);
        $this->assertDatabaseMissing('rules', ['id' => $rule->getKey()]);
    }

    public function test_delegated_admin_and_stale_livewire_actions_are_denied(): void
    {
        $rule = $this->rule();
        $this->actor(false);
        $this->assertFalse(RuleResource::canViewAny());
        $this->assertFalse(RuleResource::canView($rule));
        $this->assertFalse(RuleResource::canCreate());
        $this->assertFalse(RuleResource::canEdit($rule));
        $this->assertFalse(RuleResource::canDelete($rule));
        $this->forbidden(fn () => (new ListRules())->mount());
        $this->forbidden(fn () => (new ListRules())->hydrate());
        $this->forbidden(fn () => (new CreateRule())->hydrate());
        $this->forbidden(fn () => (new EditRule())->mount((string) $rule->getKey()));
        $this->forbidden(fn () => (new EditRule())->hydrate());
        $this->forbidden(fn () => RuleDirectory::create(['point' => 'x', 'text' => 'x']));
        $this->forbidden(fn () => RuleDirectory::update($rule, ['point' => 'x', 'text' => 'x']));
        $this->forbidden(fn () => RuleDirectory::delete($rule));
        $this->assertSame('Test reason', $rule->fresh()->text);
    }

    public function test_unverified_admin_and_admin_without_panel_access_are_denied(): void
    {
        $this->actor(true, false);
        $this->assertFalse(RuleResource::canViewAny());
        $this->forbidden(fn () => RuleDirectory::create([]));
        $this->actor(true, true, false);
        $this->assertFalse(RuleResource::canViewAny());
        $this->forbidden(fn () => RuleDirectory::create([]));
    }

    public function test_validation_rejects_whitespace_and_oversized_point(): void
    {
        $this->actor(true);
        foreach ([['point' => '  ', 'text' => 'Reason'], ['point' => str_repeat('x', 256), 'text' => 'Reason'], ['point' => '1', 'text' => '  ']] as $data) {
            try {
                RuleDirectory::create($data);
                $this->fail('Expected validation failure');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_new_reference_invalidates_stale_edit_and_delete_even_after_revocation(): void
    {
        $this->actor(true);
        $rule = $this->rule();
        $this->assertTrue(RuleResource::canEdit($rule));
        $ban = $this->ban($rule);
        $this->assertFalse(RuleResource::canEdit($rule));
        $this->forbidden(fn () => RuleDirectory::update($rule, ['point' => '3', 'text' => 'Changed']));
        $this->forbidden(fn () => RuleDirectory::delete($rule));
        $ban->delete();
        $this->assertSame(1, $rule->bans()->count());
        $this->assertFalse(RuleResource::canDelete($rule));
        $this->assertFalse(RuleResource::canEdit($rule));
        $this->forbidden(fn () => RuleDirectory::delete($rule));
        $this->forbidden(fn () => RuleDirectory::update($rule, ['point' => '3', 'text' => 'Changed']));
        $this->assertSame('Test reason', $rule->fresh()->text);
        $this->assertNotNull(Banned::withTrashed()->find($ban->getKey()));
    }

    public function test_database_restricts_direct_deletion_of_referenced_reason(): void
    {
        $rule = $this->rule();
        $ban = $this->ban($rule);
        foreach ([false, true] as $revoke) {
            if ($revoke) {
                $ban->delete();
            }
            try {
                // A savepoint prevents an expected PostgreSQL error from
                // invalidating the outer RefreshDatabase transaction.
                DB::transaction(fn () => DB::table('rules')->where('id', $rule->getKey())->delete());
                $this->fail('Expected foreign-key violation');
            } catch (QueryException $exception) {
                $this->assertSame('23503', (string) $exception->getCode());
            }
            $this->assertDatabaseHas('rules', ['id' => $rule->getKey()]);
            $this->assertNotNull(Banned::withTrashed()->find($ban->getKey()));
            $this->assertSame(!$revoke, Banned::isActiveFor($ban->user_id));
        }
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
