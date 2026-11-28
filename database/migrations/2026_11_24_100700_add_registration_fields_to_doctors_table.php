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
        Schema::table('doctors', function (Blueprint $table): void {
            // NULL означает legacy-профиль, созданный до появления самостоятельной регистрации.
            // Новый поток регистрации должен явно задавать draft/pending_review.
            $table->string('registration_status', 24)->nullable();

            $table->timestampTz('registration_submitted_at')->nullable();
            $table->timestampTz('registration_reviewed_at')->nullable();

            $table->foreignId('registration_reviewed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('registration_rejection_reason')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE doctors
                ADD CONSTRAINT doctors_registration_status_chk
                CHECK (
                    registration_status IS NULL
                    OR registration_status IN ('draft', 'pending_review', 'approved', 'rejected', 'suspended')
                )
            ");

            DB::statement("
                COMMENT ON TABLE doctors IS
                'Единые профессиональные профили врачей. Связь с несколькими клиниками хранится в clinic_doctors; clinic_id является legacy-полем на период перехода.'
            ");

            DB::statement("COMMENT ON COLUMN doctors.registration_status IS 'Статус самостоятельной регистрации врача. NULL означает существующий legacy-профиль, не проходивший новый поток регистрации.'");
            DB::statement("COMMENT ON COLUMN doctors.registration_submitted_at IS 'Дата отправки анкеты врача на проверку.'");
            DB::statement("COMMENT ON COLUMN doctors.registration_reviewed_at IS 'Дата решения по регистрации врача.'");
            DB::statement("COMMENT ON COLUMN doctors.registration_reviewed_by_user_id IS 'Администратор NorhnaimMAS, проверивший регистрацию врача.'");
            DB::statement("COMMENT ON COLUMN doctors.registration_rejection_reason IS 'Причина отклонения регистрации врача.'");
            DB::statement("COMMENT ON COLUMN doctors.clinic_id IS 'LEGACY: прежняя единственная клиника врача. Новые связи хранятся в clinic_doctors.'");
            DB::statement("COMMENT ON COLUMN doctors.ready_for_telemedicine IS 'LEGACY: прежняя общая готовность врача к телемедицине. Новая настройка хранится отдельно для каждой клиники в clinic_doctors.'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE doctors DROP CONSTRAINT IF EXISTS doctors_registration_status_chk');
        }

        Schema::table('doctors', function (Blueprint $table): void {
            $table->dropForeign(['registration_reviewed_by_user_id']);

            $table->dropColumn([
                'registration_status',
                'registration_submitted_at',
                'registration_reviewed_at',
                'registration_reviewed_by_user_id',
                'registration_rejection_reason',
            ]);
        });
    }
};
