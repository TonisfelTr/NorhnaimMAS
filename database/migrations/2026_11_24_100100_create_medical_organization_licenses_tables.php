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
        Schema::create('medical_organization_licenses', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('medical_organization_id')
                ->constrained('medical_organizations')
                ->restrictOnDelete();

            $table->string('license_number', 100);
            $table->string('registry_number', 100)->nullable();
            $table->text('issuer')->nullable();
            $table->date('issued_at')->nullable();
            $table->date('valid_until')->nullable();

            // draft, pending_review, active, rejected, suspended, expired.
            $table->string('status', 24)->default('draft');

            $table->string('verification_source', 32)->nullable();
            $table->jsonb('verification_payload')->nullable();

            $table->foreignId('verified_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('verified_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['medical_organization_id', 'license_number'],
                'mol_org_number_unique'
            );

            // Composite key allows license-clinic mapping to enforce the same legal organization.
            $table->unique(['id', 'medical_organization_id'], 'mol_id_org_unique');
            $table->index(['medical_organization_id', 'status'], 'mol_org_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE medical_organization_licenses
                ADD CONSTRAINT mol_status_chk
                CHECK (status IN ('draft', 'pending_review', 'active', 'rejected', 'suspended', 'expired'))
            ");

            DB::statement("
                COMMENT ON TABLE medical_organization_licenses IS
                'Медицинские лицензии юридических организаций и индивидуальных предпринимателей.'
            ");

            DB::statement("COMMENT ON COLUMN medical_organization_licenses.license_number IS 'Номер лицензии на медицинскую деятельность.'");
            DB::statement("COMMENT ON COLUMN medical_organization_licenses.registry_number IS 'Регистрационный номер лицензии в государственном реестре, если отличается от номера лицензии.'");
            DB::statement("COMMENT ON COLUMN medical_organization_licenses.status IS 'Статус проверки и действия лицензии.'");
            DB::statement("COMMENT ON COLUMN medical_organization_licenses.verification_payload IS 'Ответ внешнего источника проверки лицензии в формате JSON.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_organization_licenses');
    }
};
