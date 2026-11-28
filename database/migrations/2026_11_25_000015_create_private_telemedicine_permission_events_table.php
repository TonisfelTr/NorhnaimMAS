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
        Schema::create('private_telemedicine_permission_events',function(Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('doctor_user_id');
            $table->unsignedBigInteger('registration_request_id');
            $table->unsignedBigInteger('clinic_doctor_id')->nullable();
            $table->unsignedBigInteger('medical_organization_id')->nullable();
            $table->unsignedBigInteger('license_id')->nullable();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('decision',10);
            $table->string('reason_code',32);
            $table->string('evidence_reference',160)->nullable();
            $table->timestampTz('decided_at');
            $table->index(['doctor_id','id'],'private_tm_permission_doctor_event_idx');
        });
        // Old pilot rooms are intentionally not backfilled with an administrative permission.
        Schema::table('private_telemedicine_sessions',function(Blueprint $table): void {
            $table->unsignedBigInteger('permission_grant_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('private_telemedicine_permission_events')->exists()
            || DB::table('private_telemedicine_sessions')->whereNotNull('permission_grant_id')->exists()) {
            throw new \RuntimeException('Есть решения о разрешениях или связанные сеансы. Автоматический откат запрещён.');
        }
        Schema::table('private_telemedicine_sessions',fn(Blueprint $table)=>$table->dropColumn('permission_grant_id'));
        Schema::dropIfExists('private_telemedicine_permission_events');
    }
};
