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
        Schema::create('clinic_nurse_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('nurse_id')->nullable()->constrained('nurses')->nullOnDelete();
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
            $table->index(['clinic_id', 'status'], 'clinic_nurse_inv_clinic_status_idx');
            $table->index(['nurse_id', 'status'], 'clinic_nurse_inv_nurse_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE clinic_nurse_invitations ADD CONSTRAINT clinic_nurse_inv_status_chk CHECK (status IN ('pending', 'accepted', 'expired', 'revoked'))");
            DB::statement("ALTER TABLE clinic_nurse_invitations ADD CONSTRAINT clinic_nurse_inv_target_chk CHECK (nurse_id IS NOT NULL OR invited_email IS NOT NULL OR invited_phone IS NOT NULL)");
            DB::statement("CREATE UNIQUE INDEX clinic_nurse_inv_pending_nurse_unique ON clinic_nurse_invitations (clinic_id, nurse_id) WHERE status = 'pending' AND nurse_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX clinic_nurse_inv_pending_email_unique ON clinic_nurse_invitations (clinic_id, LOWER(invited_email)) WHERE status = 'pending' AND invited_email IS NOT NULL");
            DB::statement("COMMENT ON TABLE clinic_nurse_invitations IS 'Приглашения медсестёр для подключения к клинике.'");
            DB::statement("COMMENT ON COLUMN clinic_nurse_invitations.token_hash IS 'Хеш одноразового токена; исходный токен не хранится.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_nurse_invitations');
    }
};
