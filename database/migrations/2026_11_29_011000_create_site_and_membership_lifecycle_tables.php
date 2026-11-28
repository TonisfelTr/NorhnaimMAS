<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName()!=='pgsql') throw new \RuntimeException('PostgreSQL required');
        Schema::create('organization_site_registration_requests',function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('medical_organizations')->restrictOnDelete();
            $t->unsignedBigInteger('license_id');
            $t->foreign(['license_id','organization_id'],'osrr_license_org_fk')->references(['id','medical_organization_id'])->on('medical_organization_licenses')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->char('address_key',64);$t->string('name',200);$t->string('city',100);$t->text('address');$t->string('kpp',9)->nullable();$t->string('timezone',100);
            $t->jsonb('activity_types');$t->char('evidence_digest',64);
            $t->string('status',20)->default('pending');$t->unsignedBigInteger('clinic_id')->nullable()->unique();
            $t->foreign(['clinic_id','organization_id'],'osrr_clinic_org_fk')->references(['id','medical_organization_id'])->on('clinics')->restrictOnDelete();
            $t->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('review_reference',255)->nullable();$t->timestampTz('decided_at')->nullable();$t->timestampTz('created_at');
            $t->index(['user_id','status','id'],'osrr_user_status_idx');$t->index(['status','id'],'osrr_status_idx');
        });
        Schema::create('doctor_clinic_membership_end_events',function (Blueprint $t): void {
            $t->id();
            $t->foreignId('membership_id')->unique()->constrained('clinic_doctors')->restrictOnDelete();
            $t->foreignId('request_id')->unique()->constrained('doctor_clinic_membership_requests')->restrictOnDelete();
            $t->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $t->string('reason_code',32);$t->timestampTz('occurred_at');
        });
        DB::unprepared(<<<'SQL'
CREATE UNIQUE INDEX osrr_one_address_idx ON organization_site_registration_requests(organization_id,address_key) WHERE status IN ('pending','approved');
ALTER TABLE organization_site_registration_requests ADD CONSTRAINT osrr_payload_chk CHECK (
    length(trim(name))>0 AND length(trim(city))>0 AND length(trim(address))>0 AND jsonb_typeof(activity_types)='array' AND jsonb_array_length(activity_types)>0);
ALTER TABLE organization_site_registration_requests ADD CONSTRAINT osrr_state_chk CHECK (
    (status='pending' AND clinic_id IS NULL AND reviewed_by_user_id IS NULL AND review_reference IS NULL AND decided_at IS NULL)
    OR (status='withdrawn' AND clinic_id IS NULL AND reviewed_by_user_id IS NULL AND review_reference IS NULL AND decided_at IS NOT NULL)
    OR (status='rejected' AND clinic_id IS NULL AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id<>user_id AND decided_at IS NOT NULL)
    OR (status='approved' AND clinic_id>0 AND clinic_id IS NOT NULL AND reviewed_by_user_id IS NOT NULL AND reviewed_by_user_id<>user_id AND review_reference IS NOT NULL AND length(trim(review_reference))>0 AND decided_at IS NOT NULL));
CREATE OR REPLACE FUNCTION nh_org_site_history_guard() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Site request history is retained' USING ERRCODE='23514'; END IF;
    IF TG_OP='INSERT' THEN
        IF NEW.status<>'pending' THEN RAISE EXCEPTION 'Site request must start pending' USING ERRCODE='23514'; END IF;
        RETURN NEW;
    END IF;
    IF OLD.status<>'pending' OR NEW.status='pending' OR NEW.decided_at<OLD.created_at
       OR (to_jsonb(NEW)-ARRAY['status','clinic_id','reviewed_by_user_id','review_reference','decided_at']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','clinic_id','reviewed_by_user_id','review_reference','decided_at']) THEN
        RAISE EXCEPTION 'Invalid site request transition' USING ERRCODE='23514';
    END IF;
    IF NEW.status='approved' AND NOT EXISTS (
        SELECT 1 FROM clinics c JOIN medical_organization_license_clinics s ON s.clinic_id=c.id AND s.medical_organization_id=c.medical_organization_id
        JOIN clinic_user_memberships m ON m.clinic_id=c.id
        WHERE c.id=NEW.clinic_id AND c.medical_organization_id=NEW.organization_id AND c.id>0 AND c.clinic_type='outpatient'
          AND c.registration_status='active' AND c.parent_clinic_id IS NULL AND c.name=NEW.name AND c.address=NEW.address AND c.timezone=NEW.timezone
          AND c.registered_by_user_id=NEW.user_id AND c.registration_reviewed_by_user_id=NEW.reviewed_by_user_id
          AND s.medical_organization_license_id=NEW.license_id AND s.activity_address=NEW.address AND s.activity_types=NEW.activity_types
          AND m.user_id=NEW.user_id AND m.role='clinic_admin' AND m.status='active' AND m.granted_by_user_id=NEW.reviewed_by_user_id
    ) THEN RAISE EXCEPTION 'Site approval scope mismatch' USING ERRCODE='23514'; END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_org_site_history_guard BEFORE INSERT OR UPDATE OR DELETE ON organization_site_registration_requests FOR EACH ROW EXECUTE FUNCTION nh_org_site_history_guard();
ALTER TABLE doctor_clinic_membership_end_events ADD CONSTRAINT dcmee_reason_chk CHECK (reason_code IN ('doctor_termination','clinic_termination'));
CREATE OR REPLACE FUNCTION nh_dcmee_history_guard() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_OP<>'INSERT' THEN RAISE EXCEPTION 'Membership end history is retained' USING ERRCODE='23514'; END IF;
    IF NOT EXISTS (
        SELECT 1 FROM doctor_clinic_membership_requests r JOIN clinic_doctors m ON m.id=r.membership_id
        WHERE r.id=NEW.request_id AND r.status='approved' AND m.id=NEW.membership_id AND m.doctor_id=r.doctor_id AND m.clinic_id=r.clinic_id
          AND m.status='ended' AND m.is_primary=FALSE AND m.ready_for_telemedicine=FALSE AND m.ended_at IS NOT NULL AND m.source='self_request'
          AND NEW.occurred_at>=r.decided_at AND ((NEW.reason_code='doctor_termination' AND NEW.actor_user_id=r.user_id) OR (NEW.reason_code='clinic_termination' AND NEW.actor_user_id<>r.user_id))
    ) THEN RAISE EXCEPTION 'Membership end scope mismatch' USING ERRCODE='23514'; END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_dcmee_history_guard BEFORE INSERT OR UPDATE OR DELETE ON doctor_clinic_membership_end_events FOR EACH ROW EXECUTE FUNCTION nh_dcmee_history_guard();
CREATE OR REPLACE FUNCTION nh_ended_membership_guard() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF TG_OP<>'INSERT' THEN
        IF EXISTS (SELECT 1 FROM doctor_clinic_membership_end_events WHERE membership_id=OLD.id) THEN
            IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Ended membership history is retained' USING ERRCODE='23514'; END IF;
            IF NEW IS DISTINCT FROM OLD THEN RAISE EXCEPTION 'Ended membership cannot be changed' USING ERRCODE='23514'; END IF;
        END IF;
        IF TG_OP='DELETE' THEN RETURN OLD; END IF;
    END IF;
    IF NEW.status IN ('active','suspended') AND EXISTS (
        SELECT 1 FROM doctor_clinic_membership_end_events e JOIN doctor_clinic_membership_requests r ON r.id=e.request_id
        WHERE r.doctor_id=NEW.doctor_id AND r.clinic_id=NEW.clinic_id
    ) THEN RAISE EXCEPTION 'New period after termination requires separate review' USING ERRCODE='23514'; END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_ended_membership_guard BEFORE INSERT OR UPDATE OR DELETE ON clinic_doctors FOR EACH ROW EXECUTE FUNCTION nh_ended_membership_guard();
SQL);
    }

    public function down(): void
    {
        if (DB::table('organization_site_registration_requests')->exists() || DB::table('doctor_clinic_membership_end_events')->exists()) throw new \RuntimeException('Site or membership history must be preserved');
        DB::statement('DROP TRIGGER IF EXISTS nh_ended_membership_guard ON clinic_doctors');
        Schema::dropIfExists('doctor_clinic_membership_end_events');
        Schema::dropIfExists('organization_site_registration_requests');
        foreach (['nh_ended_membership_guard','nh_dcmee_history_guard','nh_org_site_history_guard'] as $name) DB::statement("DROP FUNCTION IF EXISTS $name() RESTRICT");
    }
};
