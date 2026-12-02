<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private function assertNoLiveEvidence(): void
    {
        if (DB::table('patient_representative_accounts')->where('status','active')->exists()
            || DB::table('patient_representative_link_requests')->where('status','pending')
                ->whereNotNull('patient_id')->whereNull('invalidated_at')->exists()) {
            throw new \RuntimeException('Live representative evidence requires an explicit baseline review.');
        }
    }

    public function up(): void
    {
        $this->assertNoLiveEvidence();
        Schema::table('patient_representative_evidence_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->index(['scope_type','scope_id','clinic_id','id'], 'pree_attachment_scope_idx');
        });
        DB::statement("ALTER TABLE patient_representative_evidence_events DROP CONSTRAINT pree_scope_chk");
        DB::statement("ALTER TABLE patient_representative_evidence_events ADD CONSTRAINT pree_scope_chk CHECK (scope_id > 0 AND (
            (clinic_id IS NULL AND (
                (scope_type = 'patient' AND reason_code IN ('child_identity_changed','child_document_changed'))
                OR (scope_type = 'representative' AND reason_code IN ('representative_changed','representative_document_changed'))
                OR (scope_type = 'user' AND reason_code IN ('owner_identity_changed','owner_document_changed','account_identity_changed'))))
            OR (scope_type = 'attachment' AND clinic_id IS NOT NULL AND clinic_id > 0
                AND reason_code IN ('clinic_attachment_changed','clinic_revocation_recorded'))
        ))");
        DB::statement("CREATE INDEX prlr_attachment_pending_idx ON patient_representative_link_requests (patient_id,clinic_id) WHERE status = 'pending' AND invalidated_at IS NULL AND patient_id IS NOT NULL");
        DB::statement("CREATE INDEX pra_attachment_active_idx ON patient_representative_accounts (patient_id,clinic_id) WHERE status = 'active'");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION nh_rep_attachment_invalidate(p_patient bigint, p_clinic bigint, p_reason text)
RETURNS void LANGUAGE plpgsql AS $fn$
DECLARE
    event_id bigint;
    event_time timestamptz;
BEGIN
    IF p_patient IS NULL OR p_patient <= 0 OR p_clinic IS NULL OR p_clinic <= 0 THEN RETURN; END IF;
    -- Caller already owns the membership row lock (or is deleting that row).
    -- Submit and review use the same membership lock before issuing or consuming a challenge.
    IF NOT EXISTS (SELECT 1 FROM patient_representative_accounts a
        WHERE a.patient_id = p_patient AND a.clinic_id = p_clinic AND a.status = 'active')
        AND NOT EXISTS (SELECT 1 FROM patient_representative_link_requests r
        WHERE r.patient_id = p_patient AND r.clinic_id = p_clinic AND r.status = 'pending' AND r.invalidated_at IS NULL)
    THEN RETURN; END IF;
    event_time := clock_timestamp();
    INSERT INTO patient_representative_evidence_events(scope_type,scope_id,clinic_id,reason_code,occurred_at)
    VALUES ('attachment',p_patient,p_clinic,p_reason,event_time) RETURNING id INTO event_id;
    UPDATE patient_representative_accounts a SET status = 'revoked',
        revoked_at = GREATEST(event_time,a.verified_at), revocation_reason = 'evidence_changed',
        revocation_event_id = event_id
    WHERE a.patient_id = p_patient AND a.clinic_id = p_clinic AND a.status = 'active';
    UPDATE patient_representative_link_requests r SET code_hash = NULL,
        invalidated_at = event_time, invalidation_event_id = event_id, updated_at = event_time
    WHERE r.patient_id = p_patient AND r.clinic_id = p_clinic AND r.status = 'pending' AND r.invalidated_at IS NULL;
END;
$fn$;

CREATE OR REPLACE FUNCTION nh_rep_attachment_changed()
RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_OP = 'UPDATE' THEN
        -- A doctor's assignment or is_primary flag is not an end of this clinic membership.
        -- The existing evidence digest still rechecks doctor_id on pending approval.
        IF ROW(OLD.id, OLD.patient_id, OLD.clinic_id, OLD.is_active, OLD.attached_at, OLD.detached_at)
            IS NOT DISTINCT FROM ROW(NEW.id, NEW.patient_id, NEW.clinic_id, NEW.is_active, NEW.attached_at, NEW.detached_at)
        THEN RETURN NEW; END IF;
        PERFORM nh_rep_attachment_invalidate(OLD.patient_id, OLD.clinic_id, 'clinic_attachment_changed');
        IF ROW(NEW.patient_id,NEW.clinic_id) IS DISTINCT FROM ROW(OLD.patient_id,OLD.clinic_id) THEN
            PERFORM nh_rep_attachment_invalidate(NEW.patient_id,NEW.clinic_id, 'clinic_attachment_changed');
        END IF;
        RETURN NEW;
    ELSIF TG_OP = 'DELETE' THEN
        PERFORM nh_rep_attachment_invalidate(OLD.patient_id, OLD.clinic_id, 'clinic_attachment_changed');
        RETURN OLD;
    ELSE
        -- Insertion can establish a new generation, never silently revive a historical one.
        PERFORM nh_rep_attachment_invalidate(NEW.patient_id, NEW.clinic_id, 'clinic_attachment_changed');
        RETURN NEW;
    END IF;
END;
$fn$;

CREATE OR REPLACE FUNCTION nh_rep_attachment_history_added()
RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    -- Preserve the existing detach/reattachment generation even when the membership
    -- is changed back to exactly the same values. No additional visit mutations.
    IF NEW.action IN ('detached','reattachment_guard') THEN
        PERFORM 1 FROM patient_clinics WHERE patient_id = NEW.patient_id AND clinic_id = NEW.clinic_id FOR UPDATE;
        PERFORM nh_rep_attachment_invalidate(NEW.patient_id, NEW.clinic_id, 'clinic_revocation_recorded');
    END IF;
    RETURN NEW;
END;
$fn$;

CREATE TRIGGER nh_rep_attachment_changed AFTER INSERT OR UPDATE OR DELETE ON patient_clinics
FOR EACH ROW EXECUTE FUNCTION nh_rep_attachment_changed();
CREATE TRIGGER nh_rep_attachment_history_added AFTER INSERT ON patient_clinic_revocation_events
FOR EACH ROW EXECUTE FUNCTION nh_rep_attachment_history_added();
SQL);
    }

    public function down(): void
    {
        $this->assertNoLiveEvidence();
        if (DB::table('patient_representative_evidence_events')->where('scope_type','attachment')->exists()) {
            throw new \RuntimeException('Attachment revocation history exists; refusing lossy rollback.');
        }
        DB::statement('DROP TRIGGER nh_rep_attachment_history_added ON patient_clinic_revocation_events');
        DB::statement('DROP TRIGGER nh_rep_attachment_changed ON patient_clinics');
        DB::statement('DROP FUNCTION nh_rep_attachment_history_added()');
        DB::statement('DROP FUNCTION nh_rep_attachment_changed()');
        DB::statement('DROP FUNCTION nh_rep_attachment_invalidate(bigint,bigint,text)');
        DB::statement('DROP INDEX prlr_attachment_pending_idx');
        DB::statement('DROP INDEX pra_attachment_active_idx');
        DB::statement('ALTER TABLE patient_representative_evidence_events DROP CONSTRAINT pree_scope_chk');
        DB::statement("ALTER TABLE patient_representative_evidence_events ADD CONSTRAINT pree_scope_chk CHECK (scope_id > 0 AND ((scope_type = 'patient' AND reason_code IN ('child_identity_changed','child_document_changed')) OR (scope_type = 'representative' AND reason_code IN ('representative_changed','representative_document_changed')) OR (scope_type = 'user' AND reason_code IN ('owner_identity_changed','owner_document_changed','account_identity_changed'))))");
        Schema::table('patient_representative_evidence_events', function (Blueprint $table): void {
            $table->dropIndex('pree_attachment_scope_idx');
            $table->dropColumn('clinic_id');
        });
    }
};
