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
        Schema::table('clinics', function (Blueprint $table): void {
            // Nullable until each existing real clinic is mapped to its legal organization.
            $table->foreignId('medical_organization_id')->nullable();

            // System contexts are not legal organizations. clinic id 0 is private practice.
            $table->string('system_code', 32)->nullable();

            // KPP of a specific branch / separate subdivision, if applicable.
            $table->string('kpp', 9)->nullable();

            // New clinic registrations are reviewed; existing clinics are backfilled to active below.
            $table->string('registration_status', 24)->default('pending_review');

            $table->foreignId('registered_by_user_id')->nullable();
            $table->foreignId('registration_reviewed_by_user_id')->nullable();

            $table->timestampTz('registration_submitted_at')->nullable();
            $table->timestampTz('registration_reviewed_at')->nullable();
            $table->text('registration_rejection_reason')->nullable();

            $table->index('medical_organization_id', 'clinics_med_org_idx');
            $table->index('registration_status', 'clinics_reg_status_idx');

            $table->unique(['id', 'medical_organization_id'], 'clinics_id_med_org_unique');

            $table->foreign('medical_organization_id', 'clinics_med_org_fk')
                ->references('id')
                ->on('medical_organizations')
                ->restrictOnDelete();

            $table->foreign('registered_by_user_id', 'clinics_registered_by_user_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('registration_reviewed_by_user_id', 'clinics_reviewed_by_user_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        // Keep every existing clinic available. New rows keep the pending_review default.
        DB::table('clinics')->update(['registration_status' => 'active']);

        // The existing id=0 row is a system context for private practice, not a legal clinic.
        if (DB::table('clinics')->where('id', 0)->exists()) {
            DB::table('clinics')
                ->where('id', 0)
                ->update([
                    'system_code' => 'private_practice',
                    'medical_organization_id' => null,
                    'registration_status' => 'active',
                ]);
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                CREATE UNIQUE INDEX clinics_system_code_unique
                ON clinics (system_code)
                WHERE system_code IS NOT NULL
            ");

            DB::statement("
                ALTER TABLE clinics
                ADD CONSTRAINT clinics_registration_status_chk
                CHECK (registration_status IN ('draft', 'pending_review', 'active', 'rejected', 'suspended'))
            ");

            DB::statement("
                ALTER TABLE clinics
                ADD CONSTRAINT clinics_private_practice_org_chk
                CHECK (system_code <> 'private_practice' OR medical_organization_id IS NULL)
            ");

            DB::statement("
                COMMENT ON TABLE clinics IS
                'Медицинские площадки и филиалы, в которых ведётся приём пациентов, формируются расписания и кабинеты. Содержит системный контекст private_practice для частной практики.'
            ");

            DB::statement("COMMENT ON COLUMN clinics.medical_organization_id IS 'Юридическая медицинская организация, которой принадлежит реальная клиника. NULL допустим для legacy-клиник до сопоставления и для системного контекста частной практики.'");
            DB::statement("COMMENT ON COLUMN clinics.system_code IS 'Код системного контекста платформы; private_practice обозначает специальную запись clinics.id = 0 и не является юридической клиникой.'");
            DB::statement("COMMENT ON COLUMN clinics.kpp IS 'КПП конкретного филиала или обособленного подразделения, если применимо.'");
            DB::statement("COMMENT ON COLUMN clinics.registration_status IS 'Статус регистрации клиники: draft, pending_review, active, rejected, suspended.'");
            DB::statement("COMMENT ON COLUMN clinics.registered_by_user_id IS 'Пользователь, создавший клинику в кабинете медицинской организации.'");
            DB::statement("COMMENT ON COLUMN clinics.registration_reviewed_by_user_id IS 'Администратор NorhnaimMAS, проверивший регистрацию клиники.'");
            DB::statement("COMMENT ON COLUMN clinics.parent_clinic_id IS 'Связь стационара с головной клиникой/диспансером; не используется для связи с юридической организацией.'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE clinics DROP CONSTRAINT IF EXISTS clinics_registration_status_chk');
            DB::statement('ALTER TABLE clinics DROP CONSTRAINT IF EXISTS clinics_private_practice_org_chk');
            DB::statement('DROP INDEX IF EXISTS clinics_system_code_unique');
        }

        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropForeign('clinics_med_org_fk');
            $table->dropForeign('clinics_registered_by_user_fk');
            $table->dropForeign('clinics_reviewed_by_user_fk');

            $table->dropUnique('clinics_id_med_org_unique');
            $table->dropIndex('clinics_med_org_idx');
            $table->dropIndex('clinics_reg_status_idx');

            $table->dropColumn([
                'medical_organization_id',
                'system_code',
                'kpp',
                'registration_status',
                'registered_by_user_id',
                'registration_reviewed_by_user_id',
                'registration_submitted_at',
                'registration_reviewed_at',
                'registration_rejection_reason',
            ]);
        });
    }
};
