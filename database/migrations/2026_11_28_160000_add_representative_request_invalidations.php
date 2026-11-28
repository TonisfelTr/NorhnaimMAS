<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('patient_representative_link_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('invalidated_by_account_id')->nullable();
            $table->timestampTz('invalidated_at')->nullable();
            $table->foreign('invalidated_by_account_id', 'prlr_invalidated_account_fk')
                ->references('id')->on('patient_representative_accounts')->restrictOnDelete();
            $table->index('invalidated_by_account_id', 'prlr_invalidated_account_idx');
            $table->index(['patient_id', 'status'], 'prlr_patient_status_idx');
        });
        DB::statement("ALTER TABLE patient_representative_link_requests DROP CONSTRAINT prlr_state_chk");
        // A pending public receipt may be internally invalidated, with its code irreversibly removed.
        // Do not change the public receipt status solely because the underlying card matched.
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_state_chk CHECK (
            (status = 'pending' AND decided_at IS NULL AND reviewed_by_user_id IS NULL
                AND ((invalidated_at IS NULL AND code_hash IS NOT NULL)
                    OR (invalidated_at IS NOT NULL AND code_hash IS NULL)))
            OR (status = 'approved' AND code_hash IS NULL AND decided_at IS NOT NULL
                AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id <> user_id
                AND representative_id IS NOT NULL AND invalidated_at IS NULL)
            OR (status = 'withdrawn' AND code_hash IS NULL AND decided_at IS NOT NULL AND reviewed_by_user_id IS NULL)
        )");
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_invalidation_chk CHECK (
            (invalidated_at IS NULL AND invalidated_by_account_id IS NULL)
            OR (invalidated_at IS NOT NULL AND invalidated_by_account_id IS NOT NULL
                AND patient_id IS NOT NULL AND representative_id IS NOT NULL
                AND evidence_digest IS NOT NULL AND code_hash IS NULL)
        )");
    }

    public function down(): void
    {
        // A rollback must never make previously invalidated challenges usable again.
        if (DB::table('patient_representative_link_requests')->whereNotNull('invalidated_at')->exists()) {
            throw new \RuntimeException('Representative request invalidation history exists; refusing lossy rollback.');
        }
        DB::statement("ALTER TABLE patient_representative_link_requests DROP CONSTRAINT prlr_invalidation_chk");
        DB::statement("ALTER TABLE patient_representative_link_requests DROP CONSTRAINT prlr_state_chk");
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_state_chk CHECK ((status = 'pending' AND code_hash IS NOT NULL AND decided_at IS NULL AND reviewed_by_user_id IS NULL) OR (status = 'approved' AND code_hash IS NULL AND decided_at IS NOT NULL AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id <> user_id AND representative_id IS NOT NULL) OR (status = 'withdrawn' AND code_hash IS NULL AND decided_at IS NOT NULL AND reviewed_by_user_id IS NULL))");
        Schema::table('patient_representative_link_requests', function (Blueprint $table): void {
            $table->dropForeign('prlr_invalidated_account_fk');
            $table->dropIndex('prlr_invalidated_account_idx');
            $table->dropIndex('prlr_patient_status_idx');
            $table->dropColumn(['invalidated_by_account_id', 'invalidated_at']);
        });
    }
};
