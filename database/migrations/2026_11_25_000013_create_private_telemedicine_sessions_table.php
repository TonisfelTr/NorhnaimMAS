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
        Schema::create('private_telemedicine_sessions',function(Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('registry_record_id')->unique();
            $table->unsignedBigInteger('doctor_id')->index();
            $table->unsignedBigInteger('patient_id')->index();
            $table->unsignedBigInteger('doctor_user_id');
            $table->unsignedBigInteger('patient_user_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('license_id');
            $table->unsignedBigInteger('appointment_start_epoch');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('appointment_timezone',64);
            $table->string('room_id',100)->unique();
            $table->text('webrtc_page');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('private_telemedicine_sessions')->exists()) {
            throw new \RuntimeException('Существуют видеосеансы частной практики. Автоматический откат запрещён.');
        }
        Schema::dropIfExists('private_telemedicine_sessions');
    }
};
