<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Создаёт реестр отпусков и отсутствий сотрудников.
     *
     * employee_id является полиморфной ссылкой:
     * в зависимости от employee_type указывает на doctors или nurses.
     *
     * Поля replace_doctor_id и replace_nurse_id добавляются
     * следующей миграцией 153000.
     */
    public function up(): void
    {
        if (Schema::hasTable('employee_vacations')) {
            $requiredColumns = [
                'id',
                'clinic_id',
                'employee_type',
                'employee_id',
                'vacation_type',
                'date_from',
                'date_to',
                'status',
                'comment',
                'created_at',
                'updated_at',
            ];

            $missingColumns = array_filter(
                $requiredColumns,
                static fn (string $column): bool =>
                    !Schema::hasColumn('employee_vacations', $column)
            );

            if ($missingColumns !== []) {
                throw new RuntimeException(
                    'Таблица employee_vacations уже существует, '
                    . 'но в ней отсутствуют обязательные поля: '
                    . implode(', ', $missingColumns)
                );
            }

            // Таблица уже существует. Сохраняем её данные и структуру.
            return;
        }

        Schema::create('employee_vacations', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('clinic_id')
                ->comment('ID клиники');

            $table->string('employee_type', 20)
                ->comment('Тип сотрудника: doctor или nurse');

            $table->unsignedBigInteger('employee_id')
                ->comment('ID сотрудника');

            $table->string('vacation_type', 40)
                ->default('annual')
                ->comment('Тип отсутствия');

            $table->date('date_from')
                ->comment('Дата начала отсутствия');

            $table->date('date_to')
                ->comment('Дата окончания отсутствия');

            $table->string('status', 24)
                ->default('planned')
                ->comment('Статус отсутствия');

            $table->text('comment')
                ->nullable()
                ->comment('Комментарий');

            $table->timestamps(0);

            $table->index(
                ['clinic_id', 'date_from', 'date_to'],
                'employee_vacations_clinic_id_date_from_date_to_index'
            );

            $table->index(
                ['employee_type', 'employee_id'],
                'employee_vacations_employee_type_employee_id_index'
            );
        });
    }

    /**
     * Не удаляем таблицу при откате.
     *
     * Эта миграция восстанавливает отсутствующую историю создания
     * и может быть применена к базе, где таблица уже существовала.
     * Автоматическое удаление такой таблицы может привести к потере данных.
     */
    public function down(): void
    {
        // Намеренно оставляем таблицу и её данные.
    }
};
