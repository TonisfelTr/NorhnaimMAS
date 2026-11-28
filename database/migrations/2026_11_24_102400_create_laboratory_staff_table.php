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
        Schema::create('laboratory_staff', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            // Nullable для legacy-аккаунта без ФИО; новая регистрация требует ФИО.
            $table->string('name', 255)->nullable();
            $table->string('surname', 255)->nullable();
            $table->string('patronym', 255)->nullable();
            $table->date('birth_at')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('profession', 255)->nullable();
            $table->text('education')->nullable();
            $table->string('snils', 32)->nullable();
            $table->string('registration_status', 32)->default('pending_review');
            $table->timestampTz('registration_submitted_at')->nullable();
            $table->timestampTz('registration_reviewed_at')->nullable();
            $table->foreignId('registration_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('registration_rejection_reason')->nullable();
            $table->timestamps();
            $table->index('registration_status', 'laboratory_staff_registration_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE laboratory_staff ADD CONSTRAINT laboratory_staff_registration_status_chk CHECK (registration_status IN ('draft', 'pending_review', 'active', 'rejected', 'suspended', 'legacy_incomplete'))");
            DB::statement("COMMENT ON TABLE laboratory_staff IS 'Профессиональные профили сотрудников лабораторий. Один профиль связан с одним аккаунтом и может иметь несколько членств.'");
            DB::statement("COMMENT ON COLUMN laboratory_staff.registration_status IS 'Статус регистрации и проверки профиля сотрудника лаборатории.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratory_staff');
    }
};
