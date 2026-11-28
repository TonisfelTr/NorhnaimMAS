<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CONSTRAINT = 'hospital_department_doctors_doctor_unique';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne(
            "SELECT 1
             FROM pg_constraint
             WHERE conrelid = 'public.hospital_department_doctors'::regclass
               AND conname = ?",
            [self::CONSTRAINT]
        );

        if ($exists) {
            DB::statement(
                'ALTER TABLE hospital_department_doctors DROP CONSTRAINT ' . self::CONSTRAINT
            );
        }

        // hospital_department_doctors_pair_unique сохраняется:
        // один врач не может быть добавлен в одно отделение дважды,
        // но может работать в нескольких отделениях.
        DB::statement("
            COMMENT ON TABLE hospital_department_doctors IS
            'Связь врачей с отделениями стационара. Врач может состоять в нескольких отделениях; уникальна пара отделение-врач.'
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $duplicates = DB::table('hospital_department_doctors')
            ->select('doctor_id')
            ->groupBy('doctor_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicates) {
            throw new RuntimeException(
                'Rollback невозможен: есть врачи, связанные с несколькими отделениями. ' .
                'Сначала вручную устраните эти связи, затем повторите rollback.'
            );
        }

        DB::statement("
            ALTER TABLE hospital_department_doctors
            ADD CONSTRAINT hospital_department_doctors_doctor_unique UNIQUE (doctor_id)
        ");
    }
};
