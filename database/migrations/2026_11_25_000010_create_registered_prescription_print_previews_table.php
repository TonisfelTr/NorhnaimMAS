<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('registered_prescription_print_previews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('registered_prescription_reviews')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->char('preview_fingerprint',64);
            $table->timestampTz('generated_at');
            $table->index(['review_id','generated_at'],'registered_rx_preview_review_date_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('registered_prescription_print_previews')->exists()) {
            throw new RuntimeException('Существуют события формирования контрольных листов. Автоматическое удаление запрещено.');
        }
        Schema::dropIfExists('registered_prescription_print_previews');
    }
};
