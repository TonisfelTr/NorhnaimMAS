<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private function evidenceConstraint(bool $renewal): void
    {
        $reasons = "'owner_identity_changed','owner_document_changed','account_identity_changed'";
        if ($renewal) $reasons .= ",'identity_renewed'";
        DB::statement('ALTER TABLE patient_representative_evidence_events DROP CONSTRAINT pree_scope_chk');
        DB::statement("ALTER TABLE patient_representative_evidence_events ADD CONSTRAINT pree_scope_chk CHECK (scope_id > 0 AND (
            (clinic_id IS NULL AND (
                (scope_type = 'patient' AND reason_code IN ('child_identity_changed','child_document_changed'))
                OR (scope_type = 'representative' AND reason_code IN ('representative_changed','representative_document_changed'))
                OR (scope_type = 'user' AND reason_code IN ($reasons))))
            OR (scope_type = 'attachment' AND clinic_id IS NOT NULL AND clinic_id > 0
                AND reason_code IN ('clinic_attachment_changed','clinic_revocation_recorded'))
        ))");
    }

    public function up(): void
    {
        Schema::create('patient_representative_review_events', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->unsignedBigInteger('previous_account_id');
            $table->unsignedBigInteger('replacement_account_id');
            $table->timestampTz('occurred_at');
            $table->foreign('previous_account_id','prre_previous_fk')->references('id')->on('patient_representative_accounts')->restrictOnDelete();
            $table->foreign('replacement_account_id','prre_replacement_fk')->references('id')->on('patient_representative_accounts')->restrictOnDelete();
            $table->unique(['previous_account_id','kind'],'prre_previous_kind_uq');
            $table->unique(['replacement_account_id','kind'],'prre_replacement_kind_uq');
        });
        DB::statement("ALTER TABLE patient_representative_review_events ADD CONSTRAINT prre_kind_chk CHECK (kind IN ('passport_renewal','hold_release') AND previous_account_id < replacement_account_id)");
        $this->evidenceConstraint(true);
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION nh_rep_review_history_guard()
RETURNS trigger LANGUAGE plpgsql AS $fn$
DECLARE
    prior record;
    replacement record;
BEGIN
    IF TG_TABLE_NAME = 'patient_representative_accounts' THEN
        IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'Representative confirmation is immutable' USING ERRCODE = '23514';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status','expired_at','revoked_at','revoked_by_user_id','revocation_reason','revocation_grant_event_id','revocation_event_id'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','expired_at','revoked_at','revoked_by_user_id','revocation_reason','revocation_grant_event_id','revocation_event_id'])
            OR (OLD.status IN ('revoked','expired') AND NEW IS DISTINCT FROM OLD) THEN
            RAISE EXCEPTION 'Representative confirmation is immutable' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    ELSIF TG_TABLE_NAME = 'patient_representative_link_requests' THEN
        IF TG_OP = 'DELETE' THEN
            IF OLD.invalidated_at IS NOT NULL OR OLD.status = 'approved' THEN
                RAISE EXCEPTION 'Representative challenge history is immutable' USING ERRCODE = '23514';
            END IF;
            RETURN OLD;
        END IF;
        IF OLD.status IN ('approved','withdrawn') AND NEW IS DISTINCT FROM OLD THEN
            RAISE EXCEPTION 'Representative challenge history is immutable' USING ERRCODE = '23514';
        END IF;
        IF OLD.invalidated_at IS NOT NULL AND (
            ROW(NEW.invalidated_at,NEW.invalidated_by_account_id,NEW.invalidation_event_id,NEW.user_id,NEW.patient_id,NEW.representative_id,NEW.clinic_id,NEW.evidence_digest,NEW.expires_at)
                IS DISTINCT FROM ROW(OLD.invalidated_at,OLD.invalidated_by_account_id,OLD.invalidation_event_id,OLD.user_id,OLD.patient_id,OLD.representative_id,OLD.clinic_id,OLD.evidence_digest,OLD.expires_at)
            OR NEW.code_hash IS NOT NULL OR NEW.status = 'approved') THEN
            RAISE EXCEPTION 'Representative invalidation is immutable' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Representative review event is immutable' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO prior FROM patient_representative_accounts WHERE id=NEW.previous_account_id;
    SELECT * INTO replacement FROM patient_representative_accounts WHERE id=NEW.replacement_account_id;
    IF prior.id IS NULL OR replacement.id IS NULL OR prior.id >= replacement.id
        OR ROW(prior.user_id,prior.patient_id,prior.representative_id,prior.clinic_id)
           IS DISTINCT FROM ROW(replacement.user_id,replacement.patient_id,replacement.representative_id,replacement.clinic_id)
        OR prior.status NOT IN ('revoked','expired') OR replacement.status <> 'active'
        OR NEW.occurred_at IS DISTINCT FROM replacement.verified_at OR replacement.verified_at < prior.verified_at
        OR NOT EXISTS (SELECT 1 FROM patient_representative_link_requests r WHERE r.id=replacement.request_id AND r.status='approved') THEN
        RAISE EXCEPTION 'Invalid representative review scope' USING ERRCODE = '23514';
    END IF;
    IF NEW.kind = 'passport_renewal' THEN
        IF prior.identity_digest = replacement.identity_digest OR prior.verified_by_user_id = replacement.verified_by_user_id THEN
            RAISE EXCEPTION 'Invalid representative renewal' USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.kind = 'hold_release' THEN
        IF prior.status <> 'revoked' OR prior.revocation_grant_event_id IS NULL
            OR prior.revoked_by_user_id = replacement.verified_by_user_id THEN
            RAISE EXCEPTION 'Invalid representative hold release' USING ERRCODE = '23514';
        END IF;
    ELSE
        RAISE EXCEPTION 'Invalid representative review kind' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_rep_review_history_guard BEFORE INSERT OR UPDATE OR DELETE ON patient_representative_review_events
FOR EACH ROW EXECUTE FUNCTION nh_rep_review_history_guard();
CREATE TRIGGER nh_rep_review_history_guard BEFORE UPDATE OR DELETE ON patient_representative_accounts
FOR EACH ROW EXECUTE FUNCTION nh_rep_review_history_guard();
CREATE TRIGGER nh_rep_review_history_guard BEFORE UPDATE OR DELETE ON patient_representative_link_requests
FOR EACH ROW EXECUTE FUNCTION nh_rep_review_history_guard();
SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_representative_review_events')->exists()
            || DB::table('patient_representative_evidence_events')->where('reason_code','identity_renewed')->exists()) {
            throw new \RuntimeException('Representative review history must be preserved.');
        }
        foreach (['patient_representative_review_events','patient_representative_accounts','patient_representative_link_requests'] as $table) {
            DB::statement("DROP TRIGGER nh_rep_review_history_guard ON $table");
        }
        DB::statement('DROP FUNCTION nh_rep_review_history_guard() RESTRICT');
        Schema::drop('patient_representative_review_events');
        $this->evidenceConstraint(false);
    }
};
