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
        Schema::create('clinic_doctors', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('clinic_id')
                ->constrained('clinics')
                ->restrictOnDelete();

            $table->foreignId('doctor_id')
                ->constrained('doctors')
                ->restrictOnDelete();

            // active, suspended, ended.
            $table->string('status', 20);

            // У врача может быть только одна основная активная клиника.
            $table->boolean('is_primary')->default(false);

            // Должность и тип сотрудничества могут отличаться между клиниками.
            $table->string('position_title', 255)->nullable();
            $table->string('employment_type', 32)->nullable();

            // Готовность врача проводить телемедицинские приёмы именно в этой клинике.
            $table->boolean('ready_for_telemedicine')->default(false);

            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();

            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('accepted_at')->nullable();

            // legacy, manual, invitation, self_request, admin_import.
            $table->string('source', 24)->default('manual');

            $table->timestamps();

            $table->index(['doctor_id', 'status'], 'clinic_doctors_doctor_status_idx');
            $table->index(['clinic_id', 'status'], 'clinic_doctors_clinic_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Одна текущая связь врача с клиникой. После ended можно создать новый период работы.
            DB::statement("
                CREATE UNIQUE INDEX clinic_doctors_current_pair_unique
                ON clinic_doctors (clinic_id, doctor_id)
                WHERE status IN ('active', 'suspended')
            ");

            DB::statement("
                CREATE UNIQUE INDEX clinic_doctors_one_primary_unique
                ON clinic_doctors (doctor_id)
                WHERE is_primary = TRUE AND status = 'active'
            ");

            DB::statement("
                ALTER TABLE clinic_doctors
                ADD CONSTRAINT clinic_doctors_status_chk
                CHECK (status IN ('active', 'suspended', 'ended'))
            ");

            DB::statement("
                ALTER TABLE clinic_doctors
                ADD CONSTRAINT clinic_doctors_source_chk
                CHECK (source IN ('legacy', 'manual', 'invitation', 'self_request', 'admin_import'))
            ");

            DB::statement("
                ALTER TABLE clinic_doctors
                ADD CONSTRAINT clinic_doctors_primary_active_chk
                CHECK (is_primary = FALSE OR status = 'active')
            ");

            DB::statement("
                COMMENT ON TABLE clinic_doctors IS
                'Связи врачей с медицинскими клиниками и системным контекстом частной практики (clinics.id = 0), включая статус сотрудничества, должность, период работы и готовность к телемедицине.'
            ");

            DB::statement("COMMENT ON COLUMN clinic_doctors.clinic_id IS 'Клиника или системный контекст; clinics.id = 0 означает частную практику и не относится к medical_organizations.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.status IS 'Состояние сотрудничества врача с клиникой: active, suspended, ended.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.is_primary IS 'Признак основной клиники врача; у врача может быть только одна основная активная клиника.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.position_title IS 'Должность врача в конкретной клинике.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.employment_type IS 'Тип сотрудничества врача с конкретной клиникой.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.ready_for_telemedicine IS 'Разрешение врача проводить телемедицинские приёмы именно в этой клинике.'");
            DB::statement("COMMENT ON COLUMN clinic_doctors.source IS 'Источник создания связи врача с клиникой.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_doctors');
    }
};
