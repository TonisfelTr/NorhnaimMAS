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
        Schema::create('medical_organization_license_clinics', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('medical_organization_id');

            $table->unsignedBigInteger('medical_organization_license_id');
            $table->unsignedBigInteger('clinic_id');

            // Address and medical activity covered by the license at this clinic.
            $table->text('activity_address')->nullable();
            $table->jsonb('activity_types')->nullable();

            $table->timestamps();

            $table->unique(
                ['medical_organization_license_id', 'clinic_id'],
                'molc_license_clinic_unique'
            );

            $table->index('clinic_id', 'molc_clinic_idx');

            $table->foreign(
                ['medical_organization_license_id', 'medical_organization_id'],
                'molc_license_org_fk'
            )->references(['id', 'medical_organization_id'])
                ->on('medical_organization_licenses')
                ->restrictOnDelete();

            $table->foreign(
                ['clinic_id', 'medical_organization_id'],
                'molc_clinic_org_fk'
            )->references(['id', 'medical_organization_id'])
                ->on('clinics')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                ALTER TABLE medical_organization_license_clinics
                ADD CONSTRAINT molc_not_private_practice_chk CHECK (clinic_id <> 0)
            ");

            DB::statement("
                COMMENT ON TABLE medical_organization_license_clinics IS
                'Связь медицинских лицензий с конкретными клиниками и адресами осуществления медицинской деятельности; системная частная практика не является лицензионной площадкой.'
            ");

            DB::statement("COMMENT ON COLUMN medical_organization_license_clinics.medical_organization_id IS 'Юридическая организация, которой принадлежат лицензия и клиника; составной внешний ключ запрещает связывать разные организации.'");
            DB::statement("COMMENT ON COLUMN medical_organization_license_clinics.activity_address IS 'Адрес места осуществления медицинской деятельности в рамках лицензии.'");
            DB::statement("COMMENT ON COLUMN medical_organization_license_clinics.activity_types IS 'Виды медицинской деятельности, разрешённые по лицензии для этой клиники.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_organization_license_clinics');
    }
};
