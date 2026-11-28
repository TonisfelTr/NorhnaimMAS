<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hospital_medcard_view_audits', function (Blueprint $table): void {
            // Nullable for legacy events. Keep historical IDs even after deletion.
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->index(['clinic_id','doctor_id','accessed_at'],'hmva_context_date_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('hospital_medcard_view_audits')->whereNotNull('clinic_id')->orWhereNotNull('doctor_id')->exists()) {
            throw new \RuntimeException('Существуют события аудита с контекстом. Удаление контекста запрещено.');
        }
        Schema::table('hospital_medcard_view_audits', function (Blueprint $table): void {
            $table->dropIndex('hmva_context_date_idx');
            $table->dropColumn(['clinic_id','doctor_id']);
        });
    }
};
