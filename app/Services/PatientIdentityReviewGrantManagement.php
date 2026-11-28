<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

/** Administrative permission management only; never reads any patient, request or document. */
final class PatientIdentityReviewGrantManagement
{
    public const TABLE = 'patient_identity_review_grant_events';

    public static function canManage(?User $actor): bool
    {
        if (!$actor || config('patient_identity_review.management_enabled') !== true
            || !Schema::hasTable(self::TABLE)) return false;
        $fresh = User::query()->find($actor->id);
        return $fresh && self::isManager($fresh);
    }

    private static function isManager(User $user): bool
    {
        return $user->hasVerifiedEmail() && $user->hasRole('admins')
            && DevelopmentAuthAccess::allowsAccount($user->email) && !Banned::isActiveFor($user->id)
            && !RegistrationRequest::query()->where('user_id', $user->id)->exists();
    }

    public static function latest(int $subjectId, int $clinicId, string $target): ?object
    {
        return DB::table(self::TABLE)->where('subject_user_id', $subjectId)
            ->where('clinic_id', $clinicId)->where('target', $target)->orderByDesc('id')->first();
    }

    public function authorize(?User $actor): void
    {
        abort_unless(config('patient_identity_review.management_enabled') === true, 404);
        abort_unless(Schema::hasTable(self::TABLE), 503);
        abort_unless(self::canManage($actor), 403);
    }

    private function lockedScope(User $actor, int $subjectId, int $clinicId, string $target): array
    {
        $this->authorize($actor);
        abort_unless($subjectId > 0 && $clinicId > 0 && in_array($target, ['administration','doctor'], true), 422);
        abort_if((int) $actor->id === $subjectId, 403);
        // Serialize management with the subject lock used in every review and with concurrent management.
        $users = User::query()->whereIn('id', [$actor->id, $subjectId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $manager = $users->get($actor->id);
        abort_unless($manager && self::isManager($manager), 403);
        $subject = $users->get($subjectId);
        $latest = self::latest($subjectId, $clinicId, $target);
        // A historical grant may be revoked even if its subject is now soft deleted.
        abort_unless($subject || $latest, 404);
        return [$manager, $subject, $latest];
    }

    private function eligible(?User $subject, int $clinicId, string $target): bool
    {
        if (!$subject) return false;
        try {
            app(PatientIdentityReviewAccess::class)->eligibleContext($subject, $clinicId, $target);
            return true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            if (!in_array($error->getStatusCode(), [403,404,409], true)) throw $error;
            return false;
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return false;
        }
    }

    public function inspect(User $actor, int $subjectId, int $clinicId, string $target): array
    {
        return DB::transaction(function () use ($actor,$subjectId,$clinicId,$target): array {
            [, $subject, $latest] = $this->lockedScope($actor,$subjectId,$clinicId,$target);
            $eligible = $this->eligible($subject,$clinicId,$target);
            abort_unless($eligible || $latest, 403);
            return ['subject_id'=>$subjectId,'clinic_id'=>$clinicId,'target'=>$target,
                'eligible'=>$eligible,'active'=>$latest?->action === 'grant',
                'version'=>(int)($latest?->id ?? 0), 'last_event'=>$latest ? [
                    'actor_id'=>(int)$latest->actor_user_id,'action'=>$latest->action,
                    'reason_code'=>$latest->reason_code,'occurred_at'=>$latest->occurred_at,
                ] : null];
        }, 3);
    }

    public function decide(User $actor, int $subjectId, int $clinicId, string $target, int $version,
        string $action, string $reason, bool $checked): void
    {
        DB::transaction(function () use ($actor,$subjectId,$clinicId,$target,$version,$action,$reason,$checked): void {
            [$manager, $subject, $latest] = $this->lockedScope($actor,$subjectId,$clinicId,$target);
            abort_unless($checked && in_array($action, ['grant','revoke'], true), 422);
            abort_unless($action === 'grant' ? $reason === 'appointment' : in_array($reason,['withdrawal','staff_changed','security'],true), 422);
            abort_unless($version === (int)($latest?->id ?? 0), 409);
            $active = $latest?->action === 'grant';
            abort_if(($action === 'grant') === $active, 409);
            if ($action === 'grant') {
                abort_unless($this->eligible($subject,$clinicId,$target), 403);
                $subject->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION,'web'));
            }
            DB::table(self::TABLE)->insert([
                'subject_user_id'=>$subjectId,'actor_user_id'=>$manager->id,'clinic_id'=>$clinicId,
                'target'=>$target,'action'=>$action,'reason_code'=>$reason,'occurred_at'=>now(),
            ]);
            // Remove the coarse direct key only when no other explicitly granted scopes remain.
            if ($action === 'revoke' && $subject) {
                $hasOther = DB::table(self::TABLE.' as e')->where('e.subject_user_id',$subjectId)
                    ->where('e.action','grant')->whereNotExists(function ($q): void {
                        $q->selectRaw('1')->from(self::TABLE.' as newer')
                            ->whereColumn('newer.subject_user_id','e.subject_user_id')
                            ->whereColumn('newer.clinic_id','e.clinic_id')->whereColumn('newer.target','e.target')
                            ->whereColumn('newer.id','>','e.id');
                    })->exists();
                if (!$hasOther) {
                    $permission = Permission::query()->where('name',PatientIdentityReviewAccess::PERMISSION)->where('guard_name','web')->first();
                    if ($permission) $subject->revokePermissionTo($permission);
                }
            }
        }, 3);
    }
}
