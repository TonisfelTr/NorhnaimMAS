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
        Schema::create('registry_scheduling_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registry_record_id')->constrained('registry_records')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('action',24);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['clinic_id','created_at'],'registry_sched_audit_clinic_time_idx');
            $table->index(['registry_record_id','created_at'],'registry_sched_audit_record_time_idx');
        });
        if (DB::getDriverName()==='pgsql') {
            DB::statement("ALTER TABLE registry_scheduling_audits ADD CONSTRAINT registry_sched_audit_action_chk CHECK (action IN ('created','cancelled'))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('registry_scheduling_audits') && DB::table('registry_scheduling_audits')->exists()) {
            throw new RuntimeException('В журнале есть события записи. Автоматическое удаление запрещено.');
        }
        Schema::dropIfExists('registry_scheduling_audits');
    }
};
