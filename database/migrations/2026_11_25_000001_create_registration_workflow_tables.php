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
        Schema::create('registration_requests', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('clinic_id')
                ->nullable()
                ->constrained('clinics')
                ->restrictOnDelete();

            // patient, doctor, private_doctor,
            // clinic, laborant, registrar.
            $table->string('request_type', 40);

            // pending, verifying, manual_review,
            // awaiting_clinic, approved, rejected.
            $table->string('status', 32)
                ->default('pending');

            // Дополнительные сведения заявки.
            // Пароли и токены здесь не хранятся.
            $table->jsonb('payload')->nullable();

            $table->text('review_comment')->nullable();

            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('reviewed_at')
                ->nullable();

            $table->timestampTz('submitted_at')
                ->useCurrent();

            $table->timestamps();

            $table->index(
                ['request_type', 'status'],
                'registration_requests_type_status_idx'
            );

            $table->index(
                ['user_id', 'status'],
                'registration_requests_user_status_idx'
            );

            $table->index(
                ['clinic_id', 'request_type', 'status'],
                'registration_requests_clinic_idx'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                COMMENT ON TABLE registration_requests IS
                'Заявки пользователей на регистрацию и получение профессионального доступа.'
            ");

            DB::statement("
                COMMENT ON COLUMN registration_requests.request_type IS
                'Тип регистрации пользователя.'
            ");

            DB::statement("
                COMMENT ON COLUMN registration_requests.status IS
                'Текущее состояние рассмотрения заявки.'
            ");

            DB::statement("
                COMMENT ON COLUMN registration_requests.clinic_id IS
                'Клиника, к которой относится заявка, если применимо.'
            ");

            DB::statement("
                COMMENT ON COLUMN registration_requests.payload IS
                'Дополнительные сведения заявки без паролей и токенов авторизации.'
            ");
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('registration_requests')
            && DB::table('registration_requests')->exists()
        ) {
            throw new \RuntimeException(
                'Невозможно удалить таблицу: существуют заявки на регистрацию.'
            );
        }

        Schema::dropIfExists('registration_requests');
    }
};
