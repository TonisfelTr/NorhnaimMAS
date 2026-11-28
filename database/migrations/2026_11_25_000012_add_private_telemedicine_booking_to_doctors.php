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
        Schema::table('doctors', function (Blueprint $table): void {
            $table->boolean('private_telemedicine_booking_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('doctors')->where('private_telemedicine_booking_enabled',true)->exists()
            || DB::table('registry_records')->where('clinic_id',0)->where('private_online_booking',true)
                ->where('appointment_format','telemedicine')->exists()) {
            throw new \RuntimeException('Существуют данные дистанционной записи. Автоматический откат запрещён.');
        }
        Schema::table('doctors', fn (Blueprint $table)=>$table->dropColumn('private_telemedicine_booking_enabled'));
    }
};
