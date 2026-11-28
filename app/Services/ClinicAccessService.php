<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ClinicAccessService
{
    public function canManageClinic(?User $user, Clinic|int $clinic): bool
    {
        if (!$user) {
            return false;
        }

        $clinicId = $clinic instanceof Clinic ? (int) $clinic->getKey() : (int) $clinic;

        if ($clinicId < 0 || !$this->clinicExists($clinicId)) {
            return false;
        }

        if ($user->hasRole('admins')) {
            return true;
        }

        if (!$user->hasRole('clinic_admin')) {
            return false;
        }

        return $this->resolveAccessAnchorClinicId($user, $clinicId) !== null;
    }

    /**
     * Check access through one specific active clinic_admin membership.
     * Used to validate a signed-in hospital workspace context.
     */
    public function canManageClinicFrom(
        ?User $user,
        Clinic|int $clinic,
        int $membershipClinicId
    ): bool {
        if (!$user) {
            return false;
        }

        $clinicId = $clinic instanceof Clinic ? (int) $clinic->getKey() : (int) $clinic;

        if ($clinicId < 0 || !$this->clinicExists($clinicId)) {
            return false;
        }

        if ($user->hasRole('admins')) {
            return true;
        }

        if (!$user->hasRole('clinic_admin') || $membershipClinicId <= 0) {
            return false;
        }

        $ancestorIds = array_column($this->ancestorRows($clinicId), 'id');

        if (!in_array($membershipClinicId, array_map('intval', $ancestorIds), true)) {
            return false;
        }

        return DB::table('clinic_user_memberships')
            ->where('user_id', $user->getKey())
            ->where('clinic_id', $membershipClinicId)
            ->where('role', 'clinic_admin')
            ->where('status', 'active')
            ->exists();
    }

    /**
     * The closest active clinic_admin membership in the target clinic's
     * ancestor chain. A membership on the target itself wins over a parent.
     */
    public function resolveAccessAnchorClinicId(?User $user, Clinic|int $clinic): ?int
    {
        if (!$user) {
            return null;
        }

        $clinicId = $clinic instanceof Clinic ? (int) $clinic->getKey() : (int) $clinic;

        if ($clinicId < 0 || !$this->clinicExists($clinicId)) {
            return null;
        }

        if ($user->hasRole('admins')) {
            $row = DB::table('clinics')
                ->where('id', $clinicId)
                ->first(['id', 'parent_clinic_id']);

            return $row && $row->parent_clinic_id !== null
                ? (int) $row->parent_clinic_id
                : $clinicId;
        }

        if (!$user->hasRole('clinic_admin')) {
            return null;
        }

        $ancestors = $this->ancestorRows($clinicId);

        if ($ancestors === []) {
            return null;
        }

        $depthById = [];
        foreach ($ancestors as $row) {
            $depthById[(int) $row['id']] = (int) $row['depth'];
        }

        $membership = DB::table('clinic_user_memberships')
            ->where('user_id', $user->getKey())
            ->whereIn('clinic_id', array_keys($depthById))
            ->where('role', 'clinic_admin')
            ->where('status', 'active')
            ->get(['clinic_id'])
            ->sortBy(fn ($row) => $depthById[(int) $row->clinic_id] ?? PHP_INT_MAX)
            ->first();

        return $membership ? (int) $membership->clinic_id : null;
    }

    public function hasAnyClinicAdminAccess(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->hasRole('admins')) {
            return true;
        }

        if (!$user->hasRole('clinic_admin')) {
            return false;
        }

        return DB::table('clinic_user_memberships')
            ->where('user_id', $user->getKey())
            ->where('role', 'clinic_admin')
            ->where('status', 'active')
            ->exists();
    }

    /**
     * All clinics the user can administer: direct memberships plus every
     * descendant. Access never travels upward or sideways.
     */
    public function accessibleClinicIds(?User $user): array
    {
        if (!$user) {
            return [];
        }

        if ($user->hasRole('admins')) {
            return DB::table('clinics')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if (!$user->hasRole('clinic_admin')) {
            return [];
        }

        if (DB::getDriverName() === 'pgsql') {
            $rows = DB::select(<<<'SQL'
                WITH RECURSIVE accessible_clinics AS (
                    SELECT
                        c.id,
                        c.parent_clinic_id,
                        c.medical_organization_id,
                        ARRAY[c.id]::bigint[] AS path
                    FROM clinics c
                    INNER JOIN clinic_user_memberships m
                        ON m.clinic_id = c.id
                    WHERE m.user_id = ?
                      AND m.role = 'clinic_admin'
                      AND m.status = 'active'
                      AND c.deleted_at IS NULL

                    UNION ALL

                    SELECT
                        child.id,
                        child.parent_clinic_id,
                        child.medical_organization_id,
                        accessible_clinics.path || child.id
                    FROM clinics child
                    INNER JOIN accessible_clinics
                        ON child.parent_clinic_id = accessible_clinics.id
                    WHERE child.deleted_at IS NULL
                      AND child.id <> ALL(accessible_clinics.path)
                      AND child.medical_organization_id
                          IS NOT DISTINCT FROM accessible_clinics.medical_organization_id
                )
                SELECT DISTINCT id
                FROM accessible_clinics
                ORDER BY id
            SQL, [$user->getKey()]);

            return array_map(static fn ($row): int => (int) $row->id, $rows);
        }

        return $this->accessibleClinicIdsWithoutRecursiveSql($user);
    }

    public function scopeAccessibleClinics(Builder $query, ?User $user): Builder
    {
        if ($user?->hasRole('admins')) {
            return $query;
        }

        $ids = $this->accessibleClinicIds($user);

        return $ids === []
            ? $query->whereRaw('1 = 0')
            : $query->whereIn($query->getModel()->qualifyColumn('id'), $ids);
    }

    public function isAncestorOrSelf(int $ancestorClinicId, int $targetClinicId): bool
    {
        if ($ancestorClinicId <= 0 || $targetClinicId <= 0) {
            return false;
        }

        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->ancestorRows($targetClinicId)
        );

        return in_array($ancestorClinicId, $ids, true);
    }

    private function clinicExists(int $clinicId): bool
    {
        return DB::table('clinics')
            ->where('id', $clinicId)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Returns the target clinic and all ancestors, nearest first.
     * The recursive CTE is cycle-safe and does not cross organization boundaries.
     *
     * @return array<int, array{id:int, depth:int}>
     */
    private function ancestorRows(int $clinicId): array
    {
        if (DB::getDriverName() === 'pgsql') {
            $rows = DB::select(<<<'SQL'
                WITH RECURSIVE clinic_ancestors AS (
                    SELECT
                        c.id,
                        c.parent_clinic_id,
                        c.medical_organization_id,
                        ARRAY[c.id]::bigint[] AS path,
                        0 AS depth
                    FROM clinics c
                    WHERE c.id = ?
                      AND c.deleted_at IS NULL

                    UNION ALL

                    SELECT
                        parent.id,
                        parent.parent_clinic_id,
                        parent.medical_organization_id,
                        clinic_ancestors.path || parent.id,
                        clinic_ancestors.depth + 1
                    FROM clinics parent
                    INNER JOIN clinic_ancestors
                        ON clinic_ancestors.parent_clinic_id = parent.id
                    WHERE parent.deleted_at IS NULL
                      AND parent.id <> ALL(clinic_ancestors.path)
                      AND parent.medical_organization_id
                          IS NOT DISTINCT FROM clinic_ancestors.medical_organization_id
                )
                SELECT id, depth
                FROM clinic_ancestors
                ORDER BY depth ASC
            SQL, [$clinicId]);

            return array_map(
                static fn ($row): array => [
                    'id' => (int) $row->id,
                    'depth' => (int) $row->depth,
                ],
                $rows
            );
        }

        $result = [];
        $visited = [];
        $currentId = $clinicId;
        $depth = 0;
        $organizationId = null;

        while ($currentId > 0 && !isset($visited[$currentId])) {
            $row = DB::table('clinics')
                ->where('id', $currentId)
                ->whereNull('deleted_at')
                ->first(['id', 'parent_clinic_id', 'medical_organization_id']);

            if (!$row) {
                break;
            }

            if ($depth === 0) {
                $organizationId = $row->medical_organization_id;
            } elseif ($row->medical_organization_id != $organizationId) {
                break;
            }

            $visited[$currentId] = true;
            $result[] = ['id' => (int) $row->id, 'depth' => $depth];
            $currentId = (int) ($row->parent_clinic_id ?? 0);
            $depth++;
        }

        return $result;
    }

    private function accessibleClinicIdsWithoutRecursiveSql(User $user): array
    {
        $directIds = DB::table('clinic_user_memberships as m')
            ->join('clinics as c', 'c.id', '=', 'm.clinic_id')
            ->where('m.user_id', $user->getKey())
            ->where('m.role', 'clinic_admin')
            ->where('m.status', 'active')
            ->whereNull('c.deleted_at')
            ->pluck('c.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $visited = [];
        $frontier = $directIds;

        while ($frontier !== []) {
            $newFrontier = [];

            foreach ($frontier as $parentId) {
                if (isset($visited[$parentId])) {
                    continue;
                }

                $visited[$parentId] = true;

                $parent = DB::table('clinics')
                    ->where('id', $parentId)
                    ->first(['medical_organization_id']);

                if (!$parent) {
                    continue;
                }

                $children = DB::table('clinics')
                    ->where('parent_clinic_id', $parentId)
                    ->whereNull('deleted_at')
                    ->where('medical_organization_id', $parent->medical_organization_id)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                foreach ($children as $childId) {
                    if (!isset($visited[$childId])) {
                        $newFrontier[] = $childId;
                    }
                }
            }

            $frontier = array_values(array_unique($newFrontier));
        }

        $ids = array_keys($visited);
        sort($ids);

        return $ids;
    }
}
