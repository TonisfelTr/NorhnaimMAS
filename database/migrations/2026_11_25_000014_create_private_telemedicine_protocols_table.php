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
        Schema::create('private_telemedicine_protocols', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('private_telemedicine_session_id');
            $table->unique('private_telemedicine_session_id','private_tm_protocol_session_unique');
            $table->foreign('private_telemedicine_session_id','private_tm_protocol_session_fk')->references('id')->on('private_telemedicine_sessions')->restrictOnDelete();
            $table->foreignId('registry_record_id');
            $table->unique('registry_record_id','private_tm_protocol_record_unique');
            $table->foreign('registry_record_id','private_tm_protocol_record_fk')->references('id')->on('registry_records')->restrictOnDelete();
            $table->unsignedBigInteger('doctor_user_id')->index();
            $table->text('encrypted_payload');
            $table->timestampTz('recorded_at');
        });
    }

    public function down(): void
    {
        if (DB::table('private_telemedicine_protocols')->exists()) {
            throw new \RuntimeException('Существуют дистанционные протоколы. Автоматический откат запрещён.');
        }
        Schema::dropIfExists('private_telemedicine_protocols');
    }
};
