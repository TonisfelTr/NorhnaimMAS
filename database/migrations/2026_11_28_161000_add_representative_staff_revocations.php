<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('patient_representative_accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('revocation_grant_event_id')->nullable();
            $table->foreign('revocation_grant_event_id', 'pra_revocation_grant_fk')
                ->references('id')->on('patient_identity_review_grant_events')->restrictOnDelete();
            $table->index('revocation_grant_event_id', 'pra_revocation_grant_idx');
        });
        DB::statement("ALTER TABLE patient_representative_accounts DROP CONSTRAINT pra_state_chk");
        DB::statement("ALTER TABLE patient_representative_accounts ADD CONSTRAINT pra_state_chk CHECK (
            (status = 'active' AND expired_at IS NULL AND revoked_at IS NULL AND revoked_by_user_id IS NULL
                AND revocation_reason IS NULL AND revocation_grant_event_id IS NULL)
            OR (status = 'expired' AND expired_at IS NOT NULL AND expired_at >= valid_until
                AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL
                AND revocation_grant_event_id IS NULL)
            OR (status = 'revoked' AND expired_at IS NULL AND revoked_at IS NOT NULL AND revoked_at >= verified_at
                AND revoked_by_user_id IS NOT NULL AND revocation_reason IS NOT NULL AND (
                    (revocation_reason = 'owner_withdrawal' AND revoked_by_user_id = user_id AND revocation_grant_event_id IS NULL)
                    OR (revocation_reason IN ('authority_terminated','document_invalid','identity_mismatch','security')
                        AND revoked_by_user_id <> user_id AND revocation_grant_event_id IS NOT NULL)
                ))
        )");
        DB::statement("CREATE INDEX pra_staff_hold_patient_idx ON patient_representative_accounts (patient_id, representative_id, user_id) WHERE status = 'revoked' AND revocation_grant_event_id IS NOT NULL");
    }

    public function down(): void
    {
        if (DB::table('patient_representative_accounts')->whereNotNull('revocation_grant_event_id')->exists()) {
            throw new \RuntimeException('Staff revocation history exists; refusing lossy rollback.');
        }
        DB::statement("DROP INDEX pra_staff_hold_patient_idx");
        DB::statement("ALTER TABLE patient_representative_accounts DROP CONSTRAINT pra_state_chk");
        DB::statement("ALTER TABLE patient_representative_accounts ADD CONSTRAINT pra_state_chk CHECK ((status = 'active' AND expired_at IS NULL AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL) OR (status = 'revoked' AND expired_at IS NULL AND revoked_at IS NOT NULL AND revoked_at >= verified_at AND revoked_by_user_id IS NOT NULL AND revocation_reason IS NOT NULL AND revocation_reason = 'owner_withdrawal') OR (status = 'expired' AND expired_at IS NOT NULL AND expired_at >= valid_until AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL))");
        Schema::table('patient_representative_accounts', function (Blueprint $table): void {
            $table->dropForeign('pra_revocation_grant_fk');
            $table->dropIndex('pra_revocation_grant_idx');
            $table->dropColumn('revocation_grant_event_id');
        });
    }
};
