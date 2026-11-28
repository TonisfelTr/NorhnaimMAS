<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('registered_paper_prescription_issues', function (Blueprint $table): void {
            // One attestation per assignment; no repeat-issue workflow in this version.
            $table->id();
            $table->foreignId('draft_id')->unique()->constrained('registered_prescription_drafts')->restrictOnDelete();
            $table->foreignId('review_id')->unique()->constrained('registered_prescription_reviews')->restrictOnDelete();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('registry_record_id');
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('clinic_id'); // 0 is private practice
            $table->date('issued_on');
            $table->timestampTz('recorded_at');
            $table->char('content_fingerprint',64);
            $table->text('encrypted_snapshot');
            $table->index(['registry_record_id','doctor_id','clinic_id'],'registered_paper_rx_visit_idx');
        });
    }
    public function down(): void
    {
        if (DB::table('registered_paper_prescription_issues')->exists()) {
            throw new RuntimeException('Существуют записи о выданных рецептах. Автоматическое удаление запрещено.');
        }
        Schema::dropIfExists('registered_paper_prescription_issues');
    }
};
