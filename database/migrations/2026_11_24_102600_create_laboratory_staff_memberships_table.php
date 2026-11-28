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
        Schema::create('laboratory_staff_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('laboratory_id')->constrained('laboratories')->restrictOnDelete();
            $table->foreignId('laboratory_staff_id')->constrained('laboratory_staff')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->boolean('is_primary')->default(false);
            $table->string('position_title', 255)->nullable();
            $table->string('employment_type', 32)->nullable();
            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->string('source', 24)->default('manual');
            $table->timestamps();
            $table->index(['laboratory_staff_id', 'status'], 'lab_staff_memberships_staff_status_idx');
            $table->index(['laboratory_id', 'status'], 'lab_staff_memberships_lab_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX lab_staff_memberships_current_pair_unique ON laboratory_staff_memberships (laboratory_id, laboratory_staff_id) WHERE status IN ('active', 'suspended')");
            DB::statement("CREATE UNIQUE INDEX lab_staff_memberships_one_primary_unique ON laboratory_staff_memberships (laboratory_staff_id) WHERE is_primary = TRUE AND status = 'active'");
            DB::statement("ALTER TABLE laboratory_staff_memberships ADD CONSTRAINT lab_staff_memberships_status_chk CHECK (status IN ('active', 'suspended', 'ended'))");
            DB::statement("ALTER TABLE laboratory_staff_memberships ADD CONSTRAINT lab_staff_memberships_source_chk CHECK (source IN ('legacy', 'manual', 'invitation', 'self_request', 'admin_import'))");
            DB::statement("ALTER TABLE laboratory_staff_memberships ADD CONSTRAINT lab_staff_memberships_primary_active_chk CHECK (is_primary = FALSE OR status = 'active')");
            DB::statement("COMMENT ON TABLE laboratory_staff_memberships IS 'История работы одного сотрудника в одной или нескольких лабораториях.'");
            DB::statement("COMMENT ON COLUMN laboratory_staff_memberships.is_primary IS 'Основная активная лаборатория сотрудника; допускается только одна.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratory_staff_memberships');
    }
};
