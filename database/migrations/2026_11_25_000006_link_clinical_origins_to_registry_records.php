<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('clinical_record_origins', function (Blueprint $table): void {
            $table->foreignId('registry_record_id')->nullable()->constrained('registry_records')->restrictOnDelete();
            $table->index(['registry_record_id','record_type'], 'clinical_origins_visit_type_idx');
        });
    }
    public function down(): void
    {
        if (DB::table('clinical_record_origins')->whereNotNull('registry_record_id')->exists()) {
            throw new RuntimeException('Существуют медицинские записи, связанные с приёмами. Автоматический откат запрещён.');
        }
        Schema::table('clinical_record_origins', function (Blueprint $table): void {
            $table->dropIndex('clinical_origins_visit_type_idx');
            $table->dropConstrainedForeignId('registry_record_id');
        });
    }
};
