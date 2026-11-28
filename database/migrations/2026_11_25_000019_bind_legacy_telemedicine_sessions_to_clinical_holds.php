<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telemedicine_provider_sessions', function (Blueprint $table): void {
            // Old rooms deliberately remain NULL; their first revision is not known.
            $table->string('clinical_hold_revision', 96)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('telemedicine_provider_sessions')->whereNotNull('clinical_hold_revision')->exists()
            || DB::table('registration_clinical_hold_events')->exists()) {
            throw new RuntimeException('Нельзя удалить историю привязки комнат к административным решениям.');
        }
        Schema::table('telemedicine_provider_sessions', function (Blueprint $table): void {
            $table->dropColumn('clinical_hold_revision');
        });
    }
};
