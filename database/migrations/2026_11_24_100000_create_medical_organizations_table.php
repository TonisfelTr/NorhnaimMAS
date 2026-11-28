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
        Schema::create('medical_organizations', function (Blueprint $table): void {
            $table->id();

            // Тип юридического лица: legal_entity или individual_entrepreneur.
            $table->string('organization_type', 32);

            $table->string('name', 500);
            $table->string('short_name', 255)->nullable();

            // Российские регистрационные реквизиты.
            $table->string('inn', 12)->nullable();
            $table->string('ogrn', 15)->nullable();
            $table->string('kpp', 9)->nullable();

            $table->text('legal_address')->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->string('contact_email', 255)->nullable();

            // draft, pending_review, active, rejected, suspended.
            $table->string('status', 24)->default('draft');
            $table->text('rejection_reason')->nullable();

            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('reviewed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('reviewed_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'created_at'], 'medical_org_status_created_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE medical_organizations
                ADD CONSTRAINT medical_org_type_chk
                CHECK (organization_type IN ('legal_entity', 'individual_entrepreneur'))
            ");

            DB::statement("
                ALTER TABLE medical_organizations
                ADD CONSTRAINT medical_org_status_chk
                CHECK (status IN ('draft', 'pending_review', 'active', 'rejected', 'suspended'))
            ");

            // Не допускаем две действующие/ожидающие заявки с одинаковым ИНН или ОГРН.
            // Отклонённую заявку можно подать повторно.
            DB::statement("
                CREATE UNIQUE INDEX medical_org_inn_active_unique
                ON medical_organizations (inn)
                WHERE inn IS NOT NULL
                  AND status <> 'rejected'
                  AND deleted_at IS NULL
            ");

            DB::statement("
                CREATE UNIQUE INDEX medical_org_ogrn_active_unique
                ON medical_organizations (ogrn)
                WHERE ogrn IS NOT NULL
                  AND status <> 'rejected'
                  AND deleted_at IS NULL
            ");

            DB::statement("
                COMMENT ON TABLE medical_organizations IS
                'Юридические медицинские организации и индивидуальные предприниматели, зарегистрированные в NorhnaimMAS.'
            ");

            DB::statement("COMMENT ON COLUMN medical_organizations.organization_type IS 'Тип организации: legal_entity или individual_entrepreneur.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.inn IS 'ИНН юридической организации или индивидуального предпринимателя.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.ogrn IS 'ОГРН юридического лица или ОГРНИП индивидуального предпринимателя.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.kpp IS 'Основной КПП юридического лица, если применимо.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.status IS 'Статус регистрации организации: draft, pending_review, active, rejected, suspended.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.created_by_user_id IS 'Пользователь, создавший заявку на регистрацию организации.'");
            DB::statement("COMMENT ON COLUMN medical_organizations.reviewed_by_user_id IS 'Администратор NorhnaimMAS, проверивший организацию.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_organizations');
    }
};
