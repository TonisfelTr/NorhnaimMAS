<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Переносит связи отделений со старых корпусов clinic_buildings
     * на новую таблицу hospital_buildings.
     *
     * Алгоритм:
     * 1. Удаляем существующий FK building_id, если он есть.
     * 2. Находим старые корпуса, используемые отделениями.
     * 3. Находим или создаём соответствующие корпуса hospital_buildings.
     * 4. Переносим building_id.
     * 5. Создаём новый FK на hospital_buildings.
     *
     * Поддерживает чистую базу, в которой первоначального FK нет.
     */
    public function up(): void
    {
        if (
            !Schema::hasTable('hospital_departments')
            || !Schema::hasTable('hospital_buildings')
        ) {
            return;
        }

        DB::transaction(function (): void {

            // Удаляем старый FK только при его фактическом наличии.
            $this->dropBuildingForeignKeys();

            $legacyBuildingIds = DB::table('hospital_departments')
                ->whereNotNull('building_id')
                ->pluck('building_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values();

            if ($legacyBuildingIds->isNotEmpty()) {

                if (!Schema::hasTable('clinic_buildings')) {
                    throw new \RuntimeException(
                        'Невозможно перенести корпуса: '
                        . 'таблица clinic_buildings отсутствует.'
                    );
                }

                $legacyBuildings = DB::table('clinic_buildings')
                    ->whereIn('id', $legacyBuildingIds->all())
                    ->get()
                    ->keyBy('id');

                foreach ($legacyBuildingIds as $legacyBuildingId) {

                    $legacy = $legacyBuildings->get($legacyBuildingId);

                    // Старый корпус отсутствует — не оставляем
                    // некорректную ссылку в building_id.
                    if (!$legacy) {
                        DB::table('hospital_departments')
                            ->where('building_id', $legacyBuildingId)
                            ->update(['building_id' => null]);

                        continue;
                    }

                    // Ищем соответствующий корпус по клинике и номеру.
                    $hospitalBuildingId = DB::table('hospital_buildings')
                        ->where('clinic_id', $legacy->clinic_id)
                        ->where('number', $legacy->number)
                        ->value('id');

                    // Если корпуса ещё нет — создаём его.
                    if (!$hospitalBuildingId) {
                        $hospitalBuildingId = DB::table(
                            'hospital_buildings'
                        )->insertGetId([
                            'clinic_id' => $legacy->clinic_id,
                            'number' => $legacy->number,
                            'name' => $legacy->name,
                            'address' => $legacy->address,
                            'enabled' => $legacy->enabled,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    // Переносим отделение на новый корпус.
                    DB::table('hospital_departments')
                        ->where('building_id', $legacyBuildingId)
                        ->update([
                            'building_id' => $hospitalBuildingId,
                        ]);
                }
            }

            // Создаём новый FK на hospital_buildings.
            $this->addBuildingForeignKey('hospital_buildings');
        });
    }

    /**
     * Откат переноса корпусов.
     *
     * Возвращает связи отделений на clinic_buildings.
     */
    public function down(): void
    {
        if (
            !Schema::hasTable('hospital_departments')
            || !Schema::hasTable('clinic_buildings')
        ) {
            return;
        }

        DB::transaction(function (): void {

            // Удаляем FK на hospital_buildings, если он существует.
            $this->dropBuildingForeignKeys();

            if (Schema::hasTable('hospital_buildings')) {

                $hospitalBuildingIds = DB::table('hospital_departments')
                    ->whereNotNull('building_id')
                    ->pluck('building_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique()
                    ->values();

                $hospitalBuildings = DB::table('hospital_buildings')
                    ->whereIn('id', $hospitalBuildingIds->all())
                    ->get()
                    ->keyBy('id');

                foreach ($hospitalBuildingIds as $hospitalBuildingId) {

                    $hospital = $hospitalBuildings->get(
                        $hospitalBuildingId
                    );

                    if (!$hospital) {
                        DB::table('hospital_departments')
                            ->where('building_id', $hospitalBuildingId)
                            ->update(['building_id' => null]);

                        continue;
                    }

                    // Сначала ищем по номеру корпуса.
                    $clinicBuildingId = DB::table('clinic_buildings')
                        ->where('clinic_id', $hospital->clinic_id)
                        ->where('number', $hospital->number)
                        ->value('id');

                    // Если не нашли — ищем по названию.
                    if (!$clinicBuildingId) {
                        $clinicBuildingId = DB::table('clinic_buildings')
                            ->where('clinic_id', $hospital->clinic_id)
                            ->where('name', $hospital->name)
                            ->value('id');
                    }

                    DB::table('hospital_departments')
                        ->where('building_id', $hospitalBuildingId)
                        ->update([
                            'building_id' => $clinicBuildingId ?: null,
                        ]);
                }

            } else {

                DB::table('hospital_departments')
                    ->whereNotNull('building_id')
                    ->update(['building_id' => null]);
            }

            // Восстанавливаем прежний FK на clinic_buildings.
            $this->addBuildingForeignKey('clinic_buildings');
        });
    }

    /**
     * Удаляет все существующие FK, связанные с колонкой building_id.
     *
     * Не предполагает заранее известное имя ограничения.
     * Работает как при отсутствии FK, так и при наличии старого FK.
     */
    private function dropBuildingForeignKeys(): void
    {
        if (
            !Schema::hasTable('hospital_departments')
            || !Schema::hasColumn('hospital_departments', 'building_id')
        ) {
            return;
        }

        $constraints = DB::select(<<<'SQL'
            SELECT DISTINCT c.conname
            FROM pg_constraint AS c
            INNER JOIN pg_attribute AS a
                ON a.attrelid = c.conrelid
                AND a.attnum = ANY(c.conkey)
            WHERE c.conrelid = to_regclass(?)
              AND c.contype = 'f'
              AND a.attname = ?
              AND NOT a.attisdropped
        SQL, [
            'public.hospital_departments',
            'building_id',
        ]);

        foreach ($constraints as $constraint) {

            // Имя получено из системного каталога PostgreSQL.
            // Экранируем его как SQL-идентификатор.
            $constraintName = '"'
                . str_replace('"', '""', (string) $constraint->conname)
                . '"';

            DB::statement(
                'ALTER TABLE public.hospital_departments '
                . 'DROP CONSTRAINT ' . $constraintName
            );
        }
    }

    /**
     * Создаёт внешний ключ building_id на указанную таблицу.
     */
    private function addBuildingForeignKey(string $referencedTable): void
    {
        if (
            !Schema::hasTable('hospital_departments')
            || !Schema::hasColumn('hospital_departments', 'building_id')
            || !Schema::hasTable($referencedTable)
        ) {
            return;
        }

        Schema::table(
            'hospital_departments',
            function (Blueprint $table) use ($referencedTable): void {
                $table->foreign('building_id')
                    ->references('id')
                    ->on($referencedTable)
                    ->nullOnDelete();
            }
        );
    }
};
