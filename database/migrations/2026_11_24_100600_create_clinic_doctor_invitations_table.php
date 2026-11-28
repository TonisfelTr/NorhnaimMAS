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
        Schema::create('clinic_doctor_invitations', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('clinic_id')
                ->constrained('clinics')
                ->restrictOnDelete();

            // Если врач уже есть в системе, связываем приглашение с его профилем.
            // Если врача ещё нет, профиль будет создан после регистрации.
            $table->foreignId('doctor_id')
                ->nullable()
                ->constrained('doctors')
                ->nullOnDelete();

            $table->string('invited_email', 255)->nullable();
            $table->string('invited_phone', 50)->nullable();

            $table->char('token_hash', 64)->unique();

            // pending, accepted, expired, revoked.
            $table->string('status', 24)->default('pending');

            $table->foreignId('invited_by_user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('accepted_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->text('message')->nullable();

            $table->timestamps();

            $table->index(['clinic_id', 'status'], 'clinic_doc_inv_clinic_status_idx');
            $table->index(['doctor_id', 'status'], 'clinic_doc_inv_doctor_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE clinic_doctor_invitations
                ADD CONSTRAINT clinic_doc_inv_not_private_practice_chk
                CHECK (clinic_id <> 0)
            ");

            DB::statement("
                ALTER TABLE clinic_doctor_invitations
                ADD CONSTRAINT clinic_doc_inv_status_chk
                CHECK (status IN ('pending', 'accepted', 'expired', 'revoked'))
            ");

            DB::statement("
                ALTER TABLE clinic_doctor_invitations
                ADD CONSTRAINT clinic_doc_inv_target_chk
                CHECK (
                    doctor_id IS NOT NULL
                    OR invited_email IS NOT NULL
                    OR invited_phone IS NOT NULL
                )
            ");

            DB::statement("
                CREATE UNIQUE INDEX clinic_doc_inv_pending_doctor_unique
                ON clinic_doctor_invitations (clinic_id, doctor_id)
                WHERE status = 'pending' AND doctor_id IS NOT NULL
            ");

            DB::statement("
                CREATE UNIQUE INDEX clinic_doc_inv_pending_email_unique
                ON clinic_doctor_invitations (clinic_id, LOWER(invited_email))
                WHERE status = 'pending' AND invited_email IS NOT NULL
            ");

            DB::statement("
                COMMENT ON TABLE clinic_doctor_invitations IS
                'Приглашения врачей от медицинских клиник для присоединения к клинике после регистрации или входа в NorhnaimMAS.'
            ");

            DB::statement("COMMENT ON COLUMN clinic_doctor_invitations.token_hash IS 'Хеш одноразового токена приглашения; исходный токен в базе не хранится.'");
            DB::statement("COMMENT ON COLUMN clinic_doctor_invitations.doctor_id IS 'Профиль уже зарегистрированного врача, если он существует на момент приглашения.'");
            DB::statement("COMMENT ON COLUMN clinic_doctor_invitations.status IS 'Статус приглашения: pending, accepted, expired, revoked.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_doctor_invitations');
    }
};
