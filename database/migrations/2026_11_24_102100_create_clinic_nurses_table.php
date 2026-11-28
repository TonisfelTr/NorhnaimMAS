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
        Schema::create('clinic_nurses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('nurse_id')->constrained('nurses')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->boolean('is_primary')->default(false);
            $table->string('position_title', 255)->nullable();
            $table->string('employment_type', 32)->nullable();
            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->string('source', 24)->default('manual');
            $table->timestamps();
            $table->index(['nurse_id', 'status'], 'clinic_nurses_nurse_status_idx');
            $table->index(['clinic_id', 'status'], 'clinic_nurses_clinic_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX clinic_nurses_current_pair_unique ON clinic_nurses (clinic_id, nurse_id) WHERE status IN ('active', 'suspended')");
            DB::statement("CREATE UNIQUE INDEX clinic_nurses_one_primary_unique ON clinic_nurses (nurse_id) WHERE is_primary = TRUE AND status = 'active'");
            DB::statement("ALTER TABLE clinic_nurses ADD CONSTRAINT clinic_nurses_status_chk CHECK (status IN ('active', 'suspended', 'ended'))");
            DB::statement("ALTER TABLE clinic_nurses ADD CONSTRAINT clinic_nurses_source_chk CHECK (source IN ('legacy', 'manual', 'invitation', 'self_request', 'admin_import'))");
            DB::statement("ALTER TABLE clinic_nurses ADD CONSTRAINT clinic_nurses_primary_active_chk CHECK (is_primary = FALSE OR status = 'active')");
            DB::statement("COMMENT ON TABLE clinic_nurses IS 'История связей медсестёр с клиниками; один профиль может работать в нескольких клиниках.'");
            DB::statement("COMMENT ON COLUMN clinic_nurses.is_primary IS 'Основная активная клиника медсестры; допускается только одна.'");
            DB::statement("COMMENT ON COLUMN clinic_nurses.source IS 'Источник создания связи: legacy, manual, invitation, self_request, admin_import.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_nurses');
    }
};
