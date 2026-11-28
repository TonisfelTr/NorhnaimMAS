<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('patient_representative_cabinet_access_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('account_id');
            $table->string('action', 32);
            $table->timestampTz('occurred_at');
            $table->foreign('account_id', 'prcae_account_fk')->references('id')->on('patient_representative_accounts')->restrictOnDelete();
            $table->index(['account_id','id'], 'prcae_account_idx');
            $table->index('occurred_at', 'prcae_occurred_idx');
        });
        DB::statement("ALTER TABLE patient_representative_cabinet_access_events ADD CONSTRAINT prcae_action_chk CHECK (action = 'identity_summary_opened')");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION nh_rep_cabinet_audit_guard()
RETURNS trigger LANGUAGE plpgsql AS $fn$
DECLARE
    confirmation record;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Representative cabinet audit is immutable' USING ERRCODE = '23514';
    END IF;
    SELECT status,verified_at,valid_until INTO confirmation FROM patient_representative_accounts
        WHERE id=NEW.account_id FOR UPDATE;
    IF NOT FOUND OR confirmation.status <> 'active' OR NEW.occurred_at < confirmation.verified_at
        OR NEW.occurred_at >= confirmation.valid_until THEN
        RAISE EXCEPTION 'Invalid representative cabinet audit scope' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$fn$;
CREATE TRIGGER nh_rep_cabinet_audit_guard BEFORE INSERT OR UPDATE OR DELETE
ON patient_representative_cabinet_access_events FOR EACH ROW EXECUTE FUNCTION nh_rep_cabinet_audit_guard();
SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_representative_cabinet_access_events')->exists()) {
            throw new \RuntimeException('Representative cabinet access history must be preserved.');
        }
        DB::statement('DROP TRIGGER nh_rep_cabinet_audit_guard ON patient_representative_cabinet_access_events');
        DB::statement('DROP FUNCTION nh_rep_cabinet_audit_guard() RESTRICT');
        Schema::drop('patient_representative_cabinet_access_events');
    }
};
