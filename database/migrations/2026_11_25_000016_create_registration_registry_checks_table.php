<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('registration_registry_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('target_type', 24);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('reviewer_user_id')->constrained('users')->restrictOnDelete();
            $table->string('source', 24);
            $table->string('method', 24);
            $table->string('result', 32);
            $table->string('subject_fingerprint', 64);
            $table->text('encrypted_reference')->nullable();
            $table->string('document_hash', 64)->nullable();
            $table->date('export_date')->nullable();
            $table->date('record_date')->nullable();
            $table->timestampTz('checked_at');
            $table->index(['target_type','target_id','id'], 'registration_registry_target_idx');
        });
    }

    public function down(): void
    {
        // Never silently destroy the verification history.
        if (Schema::hasTable('registration_registry_checks')
            && \Illuminate\Support\Facades\DB::table('registration_registry_checks')->exists()) {
            throw new \RuntimeException('Registry verification history exists; automatic rollback is prohibited.');
        }
        Schema::dropIfExists('registration_registry_checks');
    }
};
