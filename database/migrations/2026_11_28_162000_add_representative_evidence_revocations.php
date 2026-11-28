<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Cannot establish uninterrupted evidence for verifications created before this migration.
        if (DB::table('patient_representative_accounts')->where('status','active')->exists()
            || DB::table('patient_representative_link_requests')->where('status','pending')
                ->whereNotNull('patient_id')->whereNull('invalidated_at')->exists()) {
            throw new \RuntimeException('Existing live representative evidence; migration requires an explicit baseline review.');
        }
        Schema::create('patient_representative_evidence_events', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id');
            $table->string('reason_code', 40);
            $table->timestampTz('occurred_at');
            $table->index(['scope_type','scope_id','id'], 'pree_scope_idx');
        });
        DB::statement("ALTER TABLE patient_representative_evidence_events ADD CONSTRAINT pree_scope_chk CHECK (scope_id > 0 AND ((scope_type = 'patient' AND reason_code IN ('child_identity_changed','child_document_changed')) OR (scope_type = 'representative' AND reason_code IN ('representative_changed','representative_document_changed')) OR (scope_type = 'user' AND reason_code IN ('owner_identity_changed','owner_document_changed','account_identity_changed'))))");
        Schema::table('patient_representative_accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('revocation_event_id')->nullable();
            $table->foreign('revocation_event_id','pra_evidence_event_fk')->references('id')->on('patient_representative_evidence_events')->restrictOnDelete();
            $table->index('revocation_event_id','pra_evidence_event_idx');
            $table->index(['patient_id','status'],'pra_patient_status_idx');
        });
        Schema::table('patient_representative_link_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('invalidation_event_id')->nullable();
            $table->foreign('invalidation_event_id','prlr_evidence_event_fk')->references('id')->on('patient_representative_evidence_events')->restrictOnDelete();
            $table->index('invalidation_event_id','prlr_evidence_event_idx');
            $table->index(['representative_id','status'],'prlr_representative_status_idx');
        });
        DB::statement("ALTER TABLE patient_representative_accounts DROP CONSTRAINT pra_state_chk");
        DB::statement("ALTER TABLE patient_representative_accounts ADD CONSTRAINT pra_state_chk CHECK (
            (status = 'active' AND expired_at IS NULL AND revoked_at IS NULL AND revoked_by_user_id IS NULL
                AND revocation_reason IS NULL AND revocation_grant_event_id IS NULL AND revocation_event_id IS NULL)
            OR (status = 'expired' AND expired_at IS NOT NULL AND expired_at >= valid_until
                AND revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL
                AND revocation_grant_event_id IS NULL AND revocation_event_id IS NULL)
            OR (status = 'revoked' AND expired_at IS NULL AND revoked_at IS NOT NULL AND revoked_at >= verified_at
                AND revocation_reason IS NOT NULL AND (
                    (revocation_reason = 'owner_withdrawal' AND revoked_by_user_id IS NOT NULL AND revoked_by_user_id = user_id AND revocation_grant_event_id IS NULL AND revocation_event_id IS NULL)
                    OR (revocation_reason IN ('authority_terminated','document_invalid','identity_mismatch','security')
                        AND revoked_by_user_id IS NOT NULL AND revoked_by_user_id <> user_id AND revocation_grant_event_id IS NOT NULL AND revocation_event_id IS NULL)
                    OR (revocation_reason = 'evidence_changed' AND revoked_by_user_id IS NULL
                        AND revocation_grant_event_id IS NULL AND revocation_event_id IS NOT NULL)
                ))
        )");
        DB::statement("ALTER TABLE patient_representative_link_requests DROP CONSTRAINT prlr_invalidation_chk");
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_invalidation_chk CHECK (
            (invalidated_at IS NULL AND invalidated_by_account_id IS NULL AND invalidation_event_id IS NULL)
            OR (invalidated_at IS NOT NULL
                AND ((invalidated_by_account_id IS NOT NULL AND invalidation_event_id IS NULL)
                    OR (invalidated_by_account_id IS NULL AND invalidation_event_id IS NOT NULL))
                AND patient_id IS NOT NULL AND representative_id IS NOT NULL
                AND evidence_digest IS NOT NULL AND code_hash IS NULL)
        )");
        DB::unprepared(<<<'SQL'

CREATE OR REPLACE FUNCTION nh_rep_evidence_invalidate(p_scope text, p_id bigint, p_reason text)
RETURNS void LANGUAGE plpgsql AS $fn$
DECLARE
    event_id bigint;
    event_time timestamptz;
BEGIN
    IF p_id IS NULL OR p_id <= 0 THEN RETURN; END IF;
    -- Callers serialize with the same patient/user rows as the verification service.
    IF NOT EXISTS (
        SELECT 1 FROM patient_representative_accounts a WHERE a.status = 'active'
        AND ((p_scope = 'patient' AND a.patient_id = p_id)
            OR (p_scope = 'representative' AND a.representative_id = p_id)
            OR (p_scope = 'user' AND a.user_id = p_id))
    ) AND NOT EXISTS (
        SELECT 1 FROM patient_representative_link_requests r
        WHERE r.status = 'pending' AND r.invalidated_at IS NULL AND r.patient_id IS NOT NULL
        AND ((p_scope = 'patient' AND r.patient_id = p_id)
            OR (p_scope = 'representative' AND r.representative_id = p_id)
            OR (p_scope = 'user' AND r.user_id = p_id))
    ) THEN RETURN; END IF;
    event_time := clock_timestamp();
    INSERT INTO patient_representative_evidence_events(scope_type, scope_id, reason_code, occurred_at)
    VALUES (p_scope, p_id, p_reason, event_time) RETURNING id INTO event_id;
    -- Status changes and challenge invalidation are part of the original evidence write transaction.
    UPDATE patient_representative_accounts a SET status = 'revoked',
        revoked_at = GREATEST(event_time, a.verified_at), revocation_reason = 'evidence_changed',
        revocation_event_id = event_id
    WHERE a.status = 'active'
        AND ((p_scope = 'patient' AND a.patient_id = p_id)
            OR (p_scope = 'representative' AND a.representative_id = p_id)
            OR (p_scope = 'user' AND a.user_id = p_id));
    UPDATE patient_representative_link_requests r SET code_hash = NULL,
        invalidated_at = event_time, invalidation_event_id = event_id, updated_at = event_time
    WHERE r.status = 'pending' AND r.invalidated_at IS NULL AND r.patient_id IS NOT NULL
        AND ((p_scope = 'patient' AND r.patient_id = p_id)
            OR (p_scope = 'representative' AND r.representative_id = p_id)
            OR (p_scope = 'user' AND r.user_id = p_id));
END;
$fn$;

CREATE OR REPLACE FUNCTION nh_rep_evidence_changed()
RETURNS trigger LANGUAGE plpgsql AS $fn$
DECLARE
    o jsonb := '{}'::jsonb;
    n jsonb := '{}'::jsonb;
    fields text[];
    subject_id bigint;
    owner_id bigint;
BEGIN
    IF TG_OP <> 'INSERT' THEN o := to_jsonb(OLD); END IF;
    IF TG_OP <> 'DELETE' THEN n := to_jsonb(NEW); END IF;
    -- Exclude ordinary contact updates and timestamp-only saves. Document metadata and flags are evidence.
    CASE TG_TABLE_NAME
        WHEN 'patients' THEN fields := ARRAY['id','user_id','surname','name','patronym','birth_at','gender','snils','deleted_at'];
        WHEN 'users' THEN fields := ARRAY['id','email','email_verified_at','deleted_at'];
        WHEN 'patient_representatives' THEN fields := ARRAY['id','patient_id','representative_type','surname','name','patronym','birth_at','snils','is_active','is_primary'];
        ELSE fields := NULL;
    END CASE;
    IF TG_OP = 'UPDATE' THEN
        IF fields IS NOT NULL THEN
            IF NOT EXISTS (SELECT 1 FROM unnest(fields) AS k(field) WHERE o->k.field IS DISTINCT FROM n->k.field) THEN RETURN NEW; END IF;
        ELSIF (o - ARRAY['created_at','updated_at']) = (n - ARRAY['created_at','updated_at']) THEN RETURN NEW;
        END IF;
    END IF;

    IF TG_TABLE_NAME = 'patients' THEN
        -- An own chart may be newly linked, not merely edited. The user lock prevents a concurrent
        -- verification from missing the linkage. No action on an unlinked new chart.
        FOR owner_id IN SELECT DISTINCT v FROM unnest(ARRAY[(o->>'user_id')::bigint,(n->>'user_id')::bigint]) AS t(v)
            WHERE v IS NOT NULL ORDER BY v
        LOOP
            PERFORM 1 FROM users WHERE id = owner_id FOR UPDATE;
            PERFORM nh_rep_evidence_invalidate('user', owner_id, 'owner_identity_changed');
        END LOOP;
        IF TG_OP <> 'INSERT' THEN
            PERFORM nh_rep_evidence_invalidate('patient', (o->>'id')::bigint, 'child_identity_changed');
        END IF;
    ELSIF TG_TABLE_NAME = 'users' THEN
        IF TG_OP <> 'INSERT' THEN
            PERFORM nh_rep_evidence_invalidate('user', (o->>'id')::bigint, 'account_identity_changed');
        END IF;
    ELSIF TG_TABLE_NAME = 'patient_identity_documents' THEN
        -- Lock both chart scopes for a document move, not just its new owner.
        FOR subject_id IN SELECT DISTINCT v FROM unnest(ARRAY[(o->>'patient_id')::bigint,(n->>'patient_id')::bigint]) AS t(v)
            WHERE v IS NOT NULL ORDER BY v
        LOOP
            SELECT p.user_id INTO owner_id FROM patients p WHERE p.id = subject_id FOR UPDATE;
            IF ((o->>'patient_id')::bigint = subject_id AND o->>'document_type' = 'birth_certificate')
                OR ((n->>'patient_id')::bigint = subject_id AND n->>'document_type' = 'birth_certificate') THEN
                PERFORM nh_rep_evidence_invalidate('patient', subject_id, 'child_document_changed');
            END IF;
            IF owner_id IS NOT NULL AND (
                ((o->>'patient_id')::bigint = subject_id AND o->>'document_type' = 'passport_rf')
                OR ((n->>'patient_id')::bigint = subject_id AND n->>'document_type' = 'passport_rf')) THEN
                PERFORM 1 FROM users WHERE id = owner_id FOR UPDATE;
                PERFORM nh_rep_evidence_invalidate('user', owner_id, 'owner_document_changed');
            END IF;
        END LOOP;
    ELSIF TG_TABLE_NAME = 'patient_representatives' THEN
        FOR subject_id IN SELECT DISTINCT v FROM unnest(ARRAY[(o->>'patient_id')::bigint,(n->>'patient_id')::bigint]) AS t(v)
            WHERE v IS NOT NULL ORDER BY v
        LOOP
            PERFORM 1 FROM patients WHERE id = subject_id FOR UPDATE;
        END LOOP;
        IF TG_OP <> 'INSERT' THEN
            PERFORM nh_rep_evidence_invalidate('representative', (o->>'id')::bigint, 'representative_changed');
        END IF;
    ELSIF TG_TABLE_NAME = 'patient_representative_documents' THEN
        FOR subject_id IN SELECT DISTINCT v FROM unnest(ARRAY[(o->>'representative_id')::bigint,(n->>'representative_id')::bigint]) AS t(v)
            WHERE v IS NOT NULL ORDER BY v
        LOOP
            PERFORM 1 FROM patients p JOIN patient_representatives r ON r.patient_id = p.id
                WHERE r.id = subject_id FOR UPDATE OF p;
            PERFORM nh_rep_evidence_invalidate('representative', subject_id, 'representative_document_changed');
        END LOOP;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$fn$;

CREATE TRIGGER nh_rep_evidence_changed AFTER INSERT OR UPDATE OR DELETE ON patients FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_changed();

CREATE TRIGGER nh_rep_evidence_changed AFTER UPDATE OR DELETE ON users FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_changed();

CREATE TRIGGER nh_rep_evidence_changed AFTER INSERT OR UPDATE OR DELETE ON patient_identity_documents FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_changed();

CREATE TRIGGER nh_rep_evidence_changed AFTER INSERT OR UPDATE OR DELETE ON patient_representatives FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_changed();

CREATE TRIGGER nh_rep_evidence_changed AFTER INSERT OR UPDATE OR DELETE ON patient_representative_documents FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_changed();

CREATE OR REPLACE FUNCTION nh_rep_evidence_history_guard()
RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_TABLE_NAME = 'patient_representative_evidence_events' THEN
        RAISE EXCEPTION 'Representative evidence event is immutable' USING ERRCODE = '23514';
    ELSIF TG_TABLE_NAME = 'patient_representative_accounts' THEN
        IF OLD.revocation_event_id IS NOT NULL THEN
            IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Representative revocation is immutable' USING ERRCODE = '23514'; END IF;
            IF NEW IS DISTINCT FROM OLD THEN RAISE EXCEPTION 'Representative revocation is immutable' USING ERRCODE = '23514'; END IF;
        END IF;
    ELSIF TG_TABLE_NAME = 'patient_representative_link_requests' THEN
        IF OLD.invalidation_event_id IS NOT NULL THEN
            IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Representative invalidation is immutable' USING ERRCODE = '23514'; END IF;
            IF NEW.invalidation_event_id IS DISTINCT FROM OLD.invalidation_event_id
                OR NEW.invalidated_at IS DISTINCT FROM OLD.invalidated_at
                OR NEW.invalidated_by_account_id IS DISTINCT FROM OLD.invalidated_by_account_id
                OR NEW.code_hash IS NOT NULL OR NEW.status = 'approved'
                OR NEW.user_id IS DISTINCT FROM OLD.user_id
                OR NEW.patient_id IS DISTINCT FROM OLD.patient_id
                OR NEW.representative_id IS DISTINCT FROM OLD.representative_id
                OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id
                OR NEW.evidence_digest IS DISTINCT FROM OLD.evidence_digest
                OR (OLD.status = 'withdrawn' AND NEW.status IS DISTINCT FROM OLD.status) THEN
                RAISE EXCEPTION 'Representative invalidation is immutable' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_rep_evidence_history_guard BEFORE UPDATE OR DELETE ON patient_representative_evidence_events FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_history_guard();
CREATE TRIGGER nh_rep_evidence_history_guard BEFORE UPDATE OR DELETE ON patient_representative_accounts FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_history_guard();
CREATE TRIGGER nh_rep_evidence_history_guard BEFORE UPDATE OR DELETE ON patient_representative_link_requests FOR EACH ROW EXECUTE FUNCTION nh_rep_evidence_history_guard();
SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_representative_evidence_events')->exists()) {
            throw new \RuntimeException('Evidence revocation history exists; refusing lossy rollback.');
        }
        DB::statement("DROP TRIGGER nh_rep_evidence_changed ON patients");
        DB::statement("DROP TRIGGER nh_rep_evidence_changed ON users");
        DB::statement("DROP TRIGGER nh_rep_evidence_changed ON patient_identity_documents");
        DB::statement("DROP TRIGGER nh_rep_evidence_changed ON patient_representatives");
        DB::statement("DROP TRIGGER nh_rep_evidence_changed ON patient_representative_documents");
        DB::statement("DROP TRIGGER nh_rep_evidence_history_guard ON patient_representative_evidence_events");
        DB::statement("DROP TRIGGER nh_rep_evidence_history_guard ON patient_representative_accounts");
        DB::statement("DROP TRIGGER nh_rep_evidence_history_guard ON patient_representative_link_requests");
        DB::statement("DROP FUNCTION nh_rep_evidence_history_guard()");
        DB::statement("DROP FUNCTION nh_rep_evidence_changed()");
        DB::statement("DROP FUNCTION nh_rep_evidence_invalidate(text,bigint,text)");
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
        DB::statement("ALTER TABLE patient_representative_link_requests DROP CONSTRAINT prlr_invalidation_chk");
        DB::statement("ALTER TABLE patient_representative_link_requests ADD CONSTRAINT prlr_invalidation_chk CHECK (
            (invalidated_at IS NULL AND invalidated_by_account_id IS NULL)
            OR (invalidated_at IS NOT NULL AND invalidated_by_account_id IS NOT NULL
                AND patient_id IS NOT NULL AND representative_id IS NOT NULL
                AND evidence_digest IS NOT NULL AND code_hash IS NULL)
        )");
        Schema::table('patient_representative_accounts', function (Blueprint $table): void {
            $table->dropForeign('pra_evidence_event_fk');
            $table->dropIndex('pra_evidence_event_idx');
            $table->dropIndex('pra_patient_status_idx');
            $table->dropColumn('revocation_event_id');
        });
        Schema::table('patient_representative_link_requests', function (Blueprint $table): void {
            $table->dropForeign('prlr_evidence_event_fk');
            $table->dropIndex('prlr_evidence_event_idx');
            $table->dropIndex('prlr_representative_status_idx');
            $table->dropColumn('invalidation_event_id');
        });
        Schema::drop('patient_representative_evidence_events');
    }
};
