<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laboratory_staff_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('laboratory_id')->constrained('laboratories')->restrictOnDelete();
            $table->foreignId('laboratory_staff_id')->nullable()->constrained('laboratory_staff')->nullOnDelete();
            $table->string('invited_email', 255)->nullable();
            $table->string('invited_phone', 50)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->string('status', 24)->default('pending');
            $table->foreignId('invited_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
            $table->index(['laboratory_id', 'status'], 'lab_staff_inv_lab_status_idx');
            $table->index(['laboratory_staff_id', 'status'], 'lab_staff_inv_staff_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE laboratory_staff_invitations ADD CONSTRAINT lab_staff_inv_status_chk CHECK (status IN ('pending', 'accepted', 'expired', 'revoked'))");
            DB::statement("ALTER TABLE laboratory_staff_invitations ADD CONSTRAINT lab_staff_inv_target_chk CHECK (laboratory_staff_id IS NOT NULL OR invited_email IS NOT NULL OR invited_phone IS NOT NULL)");
            DB::statement("CREATE UNIQUE INDEX lab_staff_inv_pending_profile_unique ON laboratory_staff_invitations (laboratory_id, laboratory_staff_id) WHERE status = 'pending' AND laboratory_staff_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX lab_staff_inv_pending_email_unique ON laboratory_staff_invitations (laboratory_id, LOWER(invited_email)) WHERE status = 'pending' AND invited_email IS NOT NULL");
            DB::statement("COMMENT ON TABLE laboratory_staff_invitations IS 'Приглашения сотрудников для подключения к конкретной лаборатории.'");
            DB::statement("COMMENT ON COLUMN laboratory_staff_invitations.token_hash IS 'Хеш одноразового токена; исходный токен не хранится.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratory_staff_invitations');
    }
};
