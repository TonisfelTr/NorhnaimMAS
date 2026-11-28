<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'lab_researches',
        'lab_research_templates',
        'employee_work_schedules',
        'employee_vacations',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName)) {
                throw new RuntimeException("Обязательная таблица {$tableName} отсутствует.");
            }

            if (!Schema::hasColumn($tableName, 'laboratory_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->unsignedBigInteger('laboratory_id')->nullable();
                });
            }
        }

        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Phase 4.1 рассчитана на PostgreSQL.');
        }

        foreach (self::TABLES as $tableName) {
            $fkName = $tableName . '_laboratory_id_foreign';
            $indexName = $tableName . '_laboratory_id_idx';

            $exists = DB::selectOne(
                'SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
                ['public.' . $tableName, $fkName]
            );

            if (!$exists) {
                DB::statement(
                    'ALTER TABLE public."' . $tableName . '" '
                    . 'ADD CONSTRAINT "' . $fkName . '" '
                    . 'FOREIGN KEY (laboratory_id) REFERENCES public.laboratories(id) ON DELETE RESTRICT'
                );
            }

            DB::statement(
                'CREATE INDEX IF NOT EXISTS "' . $indexName . '" '
                . 'ON public."' . $tableName . '" (laboratory_id)'
            );

            DB::statement(
                'COMMENT ON COLUMN public."' . $tableName . '".laboratory_id '
                . "IS 'Конкретная лаборатория записи; NULL означает, что старая запись ещё не сопоставлена.'"
            );
        }

        $this->addCheckIfMissing(
            'employee_work_schedules',
            'employee_work_schedules_laboratory_employee_type_chk',
            "CHECK (laboratory_id IS NULL OR employee_type = 'laborant')"
        );
        $this->addCheckIfMissing(
            'employee_vacations',
            'employee_vacations_laboratory_employee_type_chk',
            "CHECK (laboratory_id IS NULL OR employee_type = 'laborant')"
        );
    }

    private function addCheckIfMissing(string $table, string $name, string $definition): void
    {
        $exists = DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
            ['public.' . $table, $name]
        );

        if (!$exists) {
            DB::statement(
                'ALTER TABLE public."' . $table . '" ADD CONSTRAINT "' . $name . '" ' . $definition
            );
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Откат laboratory_id автоматически запрещён: сначала выполните аудит и резервное копирование.'
        );
    }
};
