<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Realtime subscription security requires PostgreSQL.');
        }
        Schema::create('realtime_access_revisions', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
        });
        Schema::create('realtime_subscription_grants', function (Blueprint $table): void {
            $table->string('grant_key', 64)->primary();
            $table->unsignedBigInteger('revision');
            $table->bigInteger('valid_before')->nullable();
            $table->bigInteger('expires_at')->index();
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION norhnaim_rt_touch(p_user_id bigint) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF p_user_id IS NOT NULL THEN
        INSERT INTO realtime_access_revisions (user_id, revision) VALUES (p_user_id, 1)
        ON CONFLICT (user_id) DO UPDATE SET revision = realtime_access_revisions.revision + 1;
    END IF;
END;
$$;

CREATE OR REPLACE FUNCTION norhnaim_rt_related_change() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    previous_id bigint;
    current_id bigint;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        previous_id := (to_jsonb(OLD)->>TG_ARGV[0])::bigint;
        PERFORM norhnaim_rt_touch(previous_id);
    END IF;
    IF TG_OP <> 'DELETE' THEN
        current_id := (to_jsonb(NEW)->>TG_ARGV[0])::bigint;
        IF TG_OP = 'INSERT' OR current_id IS DISTINCT FROM previous_id THEN
            PERFORM norhnaim_rt_touch(current_id);
        END IF;
    END IF;
    RETURN NULL;
END;
$$;

CREATE TRIGGER norhnaim_rt_bans AFTER INSERT OR UPDATE OR DELETE ON banned
FOR EACH ROW EXECUTE FUNCTION norhnaim_rt_related_change('user_id');
CREATE TRIGGER norhnaim_rt_roles AFTER INSERT OR UPDATE OR DELETE ON model_has_roles
FOR EACH ROW EXECUTE FUNCTION norhnaim_rt_related_change('model_id');
CREATE TRIGGER norhnaim_rt_requests AFTER INSERT OR UPDATE OR DELETE ON registration_requests
FOR EACH ROW EXECUTE FUNCTION norhnaim_rt_related_change('user_id');
CREATE TRIGGER norhnaim_rt_users_identity AFTER INSERT OR DELETE ON users
FOR EACH ROW EXECUTE FUNCTION norhnaim_rt_related_change('id');
CREATE TRIGGER norhnaim_rt_users_access AFTER UPDATE OF email, email_verified_at, deleted_at, laboratory_clinic_id, password, remember_token ON users
FOR EACH ROW WHEN (
    OLD.email IS DISTINCT FROM NEW.email OR
    OLD.email_verified_at IS DISTINCT FROM NEW.email_verified_at OR
    OLD.deleted_at IS DISTINCT FROM NEW.deleted_at OR
    OLD.laboratory_clinic_id IS DISTINCT FROM NEW.laboratory_clinic_id OR
    OLD.password IS DISTINCT FROM NEW.password OR
    OLD.remember_token IS DISTINCT FROM NEW.remember_token
) EXECUTE FUNCTION norhnaim_rt_related_change('id');

CREATE OR REPLACE FUNCTION norhnaim_rt_role_definition() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    affected bigint;
BEGIN
    FOR affected IN SELECT DISTINCT model_id FROM model_has_roles WHERE role_id = NEW.id ORDER BY model_id LOOP
        PERFORM norhnaim_rt_touch(affected);
    END LOOP;
    RETURN NULL;
END;
$$;
CREATE TRIGGER norhnaim_rt_role_name AFTER UPDATE OF name, guard_name ON roles
FOR EACH ROW WHEN (OLD.name IS DISTINCT FROM NEW.name OR OLD.guard_name IS DISTINCT FROM NEW.guard_name)
EXECUTE FUNCTION norhnaim_rt_role_definition();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS norhnaim_rt_role_name ON roles;
DROP TRIGGER IF EXISTS norhnaim_rt_users_access ON users;
DROP TRIGGER IF EXISTS norhnaim_rt_users_identity ON users;
DROP TRIGGER IF EXISTS norhnaim_rt_requests ON registration_requests;
DROP TRIGGER IF EXISTS norhnaim_rt_roles ON model_has_roles;
DROP TRIGGER IF EXISTS norhnaim_rt_bans ON banned;
DROP FUNCTION IF EXISTS norhnaim_rt_role_definition();
DROP FUNCTION IF EXISTS norhnaim_rt_related_change();
DROP FUNCTION IF EXISTS norhnaim_rt_touch(bigint);
SQL);
        Schema::dropIfExists('realtime_subscription_grants');
        Schema::dropIfExists('realtime_access_revisions');
    }
};
