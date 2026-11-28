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
        Schema::create('registration_clinical_hold_events', function (Blueprint $table): void {
            $table->id();
            $table->string('target_type',16);
            $table->unsignedBigInteger('target_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('decision',10);
            $table->text('encrypted_reference');
            $table->string('subject_fingerprint',64);
            $table->timestampTz('decided_at');
            $table->index(['target_type','target_id','id'],'registration_clinical_hold_target_idx');
        });
        Schema::table('private_telemedicine_sessions', function (Blueprint $table): void {
            $table->string('clinical_hold_revision',64)->default('0:0');
        });
    }

    public function down(): void
    {
        if (DB::table('registration_clinical_hold_events')->exists()) {
            throw new \RuntimeException('Есть решения об ограничении медицинских действий. Удаление журнала запрещено.');
        }
        Schema::table('private_telemedicine_sessions', function (Blueprint $table): void {
            $table->dropColumn('clinical_hold_revision');
        });
        Schema::dropIfExists('registration_clinical_hold_events');
    }
};
