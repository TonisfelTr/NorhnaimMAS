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
        Schema::table('doctor_pricelists', function (Blueprint $table): void {
            // NULL означает общий legacy-прайс врача.
            // Новые цены конкретной клиники будут иметь clinic_id.
            $table->foreignId('clinic_id')->nullable();

            $table->foreign('clinic_id', 'doctor_pricelists_clinic_fk')
                ->references('id')
                ->on('clinics')
                ->restrictOnDelete();

            $table->index(
                ['clinic_id', 'doctor_id'],
                'doctor_pricelists_clinic_doctor_idx'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                COMMENT ON TABLE doctor_pricelists IS
                'Прайс-листы услуг врачей. clinic_id NULL обозначает общий legacy-прайс, заполненный clinic_id — цену для конкретной клиники.'
            ");

            DB::statement("COMMENT ON COLUMN doctor_pricelists.clinic_id IS 'Клиника, для которой действует цена. NULL — общий прайс врача.'");
        }
    }

    public function down(): void
    {
        Schema::table('doctor_pricelists', function (Blueprint $table): void {
            $table->dropForeign('doctor_pricelists_clinic_fk');
            $table->dropIndex('doctor_pricelists_clinic_doctor_idx');
            $table->dropColumn('clinic_id');
        });
    }
};
