<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('registered_prescription_drafts', function (Blueprint $table): void {
            // Every save or withdrawal creates a new revision, including identical resaves.
            $table->unsignedBigInteger('review_revision')->default(0);
        });
        Schema::create('registered_prescription_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('draft_id')->constrained('registered_prescription_drafts')->restrictOnDelete();
            $table->unsignedBigInteger('review_revision');
            $table->foreignId('confirmed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->char('fingerprint', 64);
            $table->timestampTz('confirmed_at');
            $table->unique(['draft_id','review_revision','fingerprint'], 'registered_rx_review_revision_unique');
        });
    }
    public function down(): void
    {
        if (DB::table('registered_prescription_reviews')->exists()) {
            throw new RuntimeException('Существуют записи подтверждения. Автоматическое удаление запрещено.');
        }
        Schema::dropIfExists('registered_prescription_reviews');
        Schema::table('registered_prescription_drafts', function (Blueprint $table): void {
            $table->dropColumn('review_revision');
        });
    }
};
