<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_memberships', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('medical_organization_id')
                ->constrained('medical_organizations')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            // owner, admin, manager, accountant, viewer.
            $table->string('role', 32);

            // invited, active, suspended, ended.
            $table->string('status', 24)->default('active');

            $table->foreignId('invited_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('accepted_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['medical_organization_id', 'user_id'],
                'org_membership_org_user_unique'
            );

            $table->index(['user_id', 'status'], 'org_membership_user_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE organization_memberships
                ADD CONSTRAINT org_membership_role_chk
                CHECK (role IN ('owner', 'admin', 'manager', 'accountant', 'viewer'))
            ");

            DB::statement("
                ALTER TABLE organization_memberships
                ADD CONSTRAINT org_membership_status_chk
                CHECK (status IN ('invited', 'active', 'suspended', 'ended'))
            ");

            DB::statement("
                COMMENT ON TABLE organization_memberships IS
                'Пользователи, имеющие права владельцев и администраторов юридических медицинских организаций.'
            ");

            DB::statement("COMMENT ON COLUMN organization_memberships.role IS 'Роль пользователя на уровне юридической организации: owner, admin, manager, accountant, viewer.'");
            DB::statement("COMMENT ON COLUMN organization_memberships.status IS 'Состояние членства пользователя в юридической организации.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_memberships');
    }
};
