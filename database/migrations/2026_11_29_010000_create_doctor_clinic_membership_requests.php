<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') throw new \RuntimeException('PostgreSQL required');
        Schema::create('doctor_clinic_membership_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->char('evidence_digest',64);
            $table->string('status',20)->default('pending');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('membership_id')->nullable()->unique()->constrained('clinic_doctors')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index(['clinic_id','status','id'],'dcmr_clinic_status_idx');
            $table->index(['user_id','status','id'],'dcmr_user_status_idx');
        });
        DB::unprepared(<<<'SQL'
CREATE UNIQUE INDEX dcmr_one_pending_idx ON doctor_clinic_membership_requests(doctor_id,clinic_id) WHERE status = 'pending';
ALTER TABLE doctor_clinic_membership_requests ADD CONSTRAINT dcmr_scope_chk CHECK (clinic_id > 0);
ALTER TABLE doctor_clinic_membership_requests ADD CONSTRAINT dcmr_state_chk CHECK (
    (status = 'pending' AND reviewed_by_user_id IS NULL AND membership_id IS NULL AND decided_at IS NULL)
    OR (status = 'withdrawn' AND reviewed_by_user_id IS NULL AND membership_id IS NULL AND decided_at IS NOT NULL)
    OR (status = 'rejected' AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id <> user_id AND membership_id IS NULL AND decided_at IS NOT NULL)
    OR (status = 'approved' AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id <> user_id AND membership_id IS NOT NULL AND decided_at IS NOT NULL)
);
CREATE OR REPLACE FUNCTION nh_dcmr_history_guard() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'pending' THEN RAISE EXCEPTION 'Membership request must start pending' USING ERRCODE = '23514'; END IF;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Membership request history is retained' USING ERRCODE = '23514'; END IF;
    IF OLD.status <> 'pending' OR NEW.status = 'pending'
        OR ROW(NEW.id,NEW.doctor_id,NEW.user_id,NEW.clinic_id,NEW.evidence_digest,NEW.created_at)
            IS DISTINCT FROM ROW(OLD.id,OLD.doctor_id,OLD.user_id,OLD.clinic_id,OLD.evidence_digest,OLD.created_at)
        OR NEW.decided_at < OLD.created_at THEN
        RAISE EXCEPTION 'Invalid membership request transition' USING ERRCODE = '23514';
    END IF;
    IF NEW.status = 'approved' AND NOT EXISTS (
        SELECT 1 FROM clinic_doctors m JOIN doctors d ON d.id = m.doctor_id
        WHERE m.id = NEW.membership_id AND m.doctor_id = NEW.doctor_id AND m.clinic_id = NEW.clinic_id
            AND d.user_id = NEW.user_id AND m.status = 'active' AND m.is_primary = FALSE
            AND m.ready_for_telemedicine = FALSE AND m.source = 'self_request'
            AND m.created_by_user_id = NEW.reviewed_by_user_id
    ) THEN RAISE EXCEPTION 'Membership request scope mismatch' USING ERRCODE = '23514'; END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_dcmr_history_guard BEFORE INSERT OR UPDATE OR DELETE ON doctor_clinic_membership_requests
FOR EACH ROW EXECUTE FUNCTION nh_dcmr_history_guard();

SQL);
    }

    public function down(): void
    {
        if (DB::table('doctor_clinic_membership_requests')->exists()) throw new \RuntimeException('Membership history must be preserved');
        Schema::dropIfExists('doctor_clinic_membership_requests');
        DB::statement('DROP FUNCTION IF EXISTS nh_dcmr_history_guard() RESTRICT');
    }
};
