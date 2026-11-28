<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('patient_representative_link_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->foreignId('representative_id')->nullable()->constrained('patient_representatives')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('evidence_digest', 64)->nullable();
            $table->string('code_hash', 64)->nullable();
            $table->timestampTz('expires_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'status'], 'prlr_user_status_idx');
        });
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_scope_chk CHECK (clinic_id > 0 AND ((patient_id IS NULL AND representative_id IS NULL AND evidence_digest IS NULL) OR (patient_id IS NOT NULL AND representative_id IS NOT NULL AND evidence_digest IS NOT NULL)))");
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_state_chk CHECK ((status = 'pending' AND code_hash IS NOT NULL AND decided_at IS NULL AND reviewed_by_user_id IS NULL) OR (status = 'approved' AND code_hash IS NULL AND decided_at IS NOT NULL AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id <> user_id AND representative_id IS NOT NULL) OR (status = 'withdrawn' AND code_hash IS NULL AND decided_at IS NOT NULL AND reviewed_by_user_id IS NULL))");
        Schema::create('patient_representative_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('patient_representative_link_requests')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('representative_id')->constrained('patient_representatives')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('verified_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('review_grant_event_id')->constrained('patient_identity_review_grant_events')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('evidence_digest', 64);
            $table->string('identity_digest', 64);
            $table->timestampTz('verified_at');
            $table->timestampTz('valid_until');
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('revocation_reason', 30)->nullable();
            $table->timestampTz('expired_at')->nullable();
            $table->index(['user_id', 'status'], 'pra_user_status_idx');
            $table->index(['status', 'valid_until'], 'pra_status_valid_until_idx');
        });
        DB::statement("ALTER TABLE patient_representative_accounts ADD CONSTRAINT pra_scope_chk CHECK (clinic_id > 0 AND verified_by_user_id <> user_id AND valid_until > verified_at)");
        DB::statement("ALTER TABLE patient_representative_accounts ADD CONSTRAINT pra_state_chk CHECK ((status = 'active' AND expired_at IS NULL AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL) OR (status = 'revoked' AND expired_at IS NULL AND revoked_at IS NOT NULL AND revoked_at >= verified_at AND revoked_by_user_id IS NOT NULL AND revocation_reason IS NOT NULL AND revocation_reason = 'owner_withdrawal') OR (status = 'expired' AND expired_at IS NOT NULL AND expired_at >= valid_until AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL))");
        DB::statement("CREATE UNIQUE INDEX pra_one_active_representative_idx ON patient_representative_accounts (representative_id) WHERE status = 'active'");
        DB::statement("CREATE UNIQUE INDEX pra_one_active_user_patient_idx ON patient_representative_accounts (user_id, patient_id) WHERE status = 'active'");
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_representative_accounts');
        Schema::dropIfExists('patient_representative_link_requests');
    }
};
