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
        Schema::create('clinic_user_memberships', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('clinic_id')
                ->constrained('clinics')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            // clinic_admin, registrar, scheduler, billing_manager, viewer.
            $table->string('role', 32);

            // active, suspended, ended.
            $table->string('status', 24);

            $table->foreignId('granted_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('accepted_at')->nullable();
            $table->timestamps();

            $table->unique(['clinic_id', 'user_id'], 'clinic_user_membership_unique');
            $table->index(['user_id', 'status'], 'clinic_user_membership_user_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE clinic_user_memberships
                ADD CONSTRAINT clinic_user_membership_not_private_practice_chk
                CHECK (clinic_id <> 0)
            ");

            DB::statement("
                ALTER TABLE clinic_user_memberships
                ADD CONSTRAINT clinic_user_membership_role_chk
                CHECK (role IN ('clinic_admin', 'registrar', 'scheduler', 'billing_manager', 'viewer'))
            ");

            DB::statement("
                ALTER TABLE clinic_user_memberships
                ADD CONSTRAINT clinic_user_membership_status_chk
                CHECK (status IN ('active', 'suspended', 'ended'))
            ");

            DB::statement("
                COMMENT ON TABLE clinic_user_memberships IS
                'Пользователи, имеющие локальные административные и операционные права доступа к конкретным клиникам.'
            ");

            DB::statement("COMMENT ON COLUMN clinic_user_memberships.role IS 'Роль пользователя внутри конкретной клиники.'");
            DB::statement("COMMENT ON COLUMN clinic_user_memberships.status IS 'Состояние доступа пользователя к конкретной клинике.'");
        }

        // Переносим существующие явные доступы администраторов клиник.
        // Старую таблицу не удаляем: действующий код пока может её использовать.
        if (Schema::hasTable('hospital_admin_clinic_accesses')) {
            DB::table('hospital_admin_clinic_accesses')
                ->select(['clinic_id', 'user_id', 'created_at', 'updated_at'])
                ->where('clinic_id', '<>', 0)
                ->orderBy('id')
                ->chunk(500, function ($rows): void {
                    $now = now();
                    $payload = [];

                    foreach ($rows as $row) {
                        $payload[] = [
                            'clinic_id' => $row->clinic_id,
                            'user_id' => $row->user_id,
                            'role' => 'clinic_admin',
                            'status' => 'active',
                            'granted_by_user_id' => null,
                            'accepted_at' => $row->created_at ?? $now,
                            'created_at' => $row->created_at ?? $now,
                            'updated_at' => $row->updated_at ?? $now,
                        ];
                    }

                    if ($payload !== []) {
                        DB::table('clinic_user_memberships')->insertOrIgnore($payload);
                    }
                });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("
                    COMMENT ON TABLE hospital_admin_clinic_accesses IS
                    'Legacy-таблица индивидуальных доступов администраторов к клиникам; данные перенесены в clinic_user_memberships для обратной совместимости.'
                ");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE clinic_user_memberships DROP CONSTRAINT IF EXISTS clinic_user_membership_not_private_practice_chk');
        }

        // Legacy hospital_admin_clinic_accesses остаётся нетронутой.
        Schema::dropIfExists('clinic_user_memberships');
    }
};
