<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class CleanupFakerClinics extends Command
{
    protected $signature = 'norhnaim:cleanup-faker-clinics
                            {--dry-run : Только показать план очистки}
                            {--execute : Выполнить очистку}
                            {--confirm= : Подтверждение DELETE-FAKER-CLINICS}
                            {--backup-confirmed : Подтвердить наличие проверенной резервной копии PostgreSQL}';

    protected $description = 'Безопасная очистка Faker-клиник с сохранением реальных пациентов и медицинской истории';

    private const CONFIRMATION_PHRASE = 'DELETE-FAKER-CLINICS';

    /**
     * Подтверждённые тестовые диапазоны.
     * Сохраняем clinics.id = 0, 91, 96.
     */
    private const TARGET_RANGES = [
        [1, 90],
        [92, 95],
    ];

    /**
     * Таблицы, которые очищаются вручную до удаления клиник.
     * Остальные дочерние строки удаляются существующими FK ON DELETE CASCADE.
     */
    private const EXPLICIT_CLINIC_CHILD_TABLES = [
        'clinic_tests',
        'clinic_work_shedules',
        'clinic_cabinets',
        'clinic_doctors',
        'clinic_doctor_invitations',
        'clinic_user_memberships',
        'medical_organization_license_clinics',
        'doctor_pricelists',
    ];

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = (bool) $this->option('dry-run');

        if ($execute && $dryRun) {
            $this->error('Нельзя одновременно использовать --dry-run и --execute.');
            return self::FAILURE;
        }

        if ($execute) {
            if ($this->option('confirm') !== self::CONFIRMATION_PHRASE) {
                $this->error('Не указано правильное подтверждение удаления.');
                return self::FAILURE;
            }

            if (!(bool) $this->option('backup-confirmed')) {
                $this->error('Сначала создайте и проверьте backup PostgreSQL, затем добавьте --backup-confirmed.');
                return self::FAILURE;
            }
        }

        if (!Schema::hasTable('clinics') || !Schema::hasTable('doctors')) {
            $this->error('Не найдены обязательные таблицы clinics или doctors.');
            return self::FAILURE;
        }

        $clinicIds = $this->targetClinicIds();

        if ($clinicIds === []) {
            $this->info('Тестовые клиники уже отсутствуют. Очистка не требуется.');
            return self::SUCCESS;
        }

        if (array_intersect([0, 91, 96], $clinicIds)) {
            $this->error('Защитная проверка не пройдена: защищённая клиника попала в список удаления.');
            return self::FAILURE;
        }

        $doctorIds = $this->testDoctorIds($clinicIds);
        $registryIds = $this->registryRecordIds($clinicIds);
        $encounterIds = $this->encounterIds($registryIds);
        $auditIds = $this->encounterAuditIds($encounterIds);
        $cabinetIds = $this->clinicCabinetIds($clinicIds);

        $report = $this->buildReport(
            $clinicIds,
            $doctorIds,
            $registryIds,
            $encounterIds,
            $auditIds,
            $cabinetIds
        );

        $this->renderReport($report);

        // Medical encounters are deleted only when they are demonstrably empty,
        // absent/not-held test records. Any clinical content stops execution.
        $unsafeEncounters = $this->unsafeEncounterRows($registryIds);

        if ($unsafeEncounters !== []) {
            $this->newLine();
            $this->error('Обнаружены медицинские карты с клиническими данными или иным статусом. Автоматическое удаление запрещено.');
            $this->table(
                ['Encounter ID', 'Registry ID', 'Attendance', 'Consultation', 'Completed', 'Diagnosis'],
                $unsafeEncounters
            );

            if ($execute) {
                return self::FAILURE;
            }

            $this->comment('Dry-run завершён. Эти карты требуют отдельной ручной проверки.');
        } else {
            $this->info('Медицинские карты проверены: все найденные карты пустые, absent / not_held, без завершённого приёма.');
        }

        if (!$execute) {
            $this->comment('Режим предварительного просмотра. База данных не изменялась.');
            $this->line(
                'Для выполнения после backup: php artisan norhnaim:cleanup-faker-clinics ' .
                '--execute --confirm=' . self::CONFIRMATION_PHRASE . ' --backup-confirmed'
            );
            return self::SUCCESS;
        }

        if ($unsafeEncounters !== []) {
            return self::FAILURE;
        }

        $clinicBlockers = $this->findRestrictBlockersForClinics($clinicIds);

        if ($clinicBlockers !== []) {
            $this->error('Очистка отменена: есть блокирующие FK на clinics.');
            $this->table(
                ['Таблица', 'Колонка', 'Строк'],
                array_map(
                    fn ($row) => [$row['table'], $row['column'], $row['count']],
                    $clinicBlockers
                )
            );
            return self::FAILURE;
        }

        $protectedChildren = $this->findProtectedChildClinics($clinicIds);

        if ($protectedChildren !== []) {
            $this->error('Очистка отменена: найдены дочерние клиники, не входящие в тестовый диапазон.');
            $this->table(['ID', 'Название', 'parent_clinic_id'], $protectedChildren);
            return self::FAILURE;
        }

        // Check for unknown FK dependencies on registry_records and medical_encounters.
        $registryBlockers = $this->findUnexpectedForeignKeyChildren(
            'registry_records',
            $registryIds,
            ['medical_encounters']
        );

        if ($registryBlockers !== []) {
            $this->error('Очистка отменена: у registry_records есть дополнительные FK-зависимости.');
            $this->table(['Таблица', 'Колонка', 'Строк'], $registryBlockers);
            return self::FAILURE;
        }

        $encounterBlockers = $this->findUnexpectedForeignKeyChildren(
            'medical_encounters',
            $encounterIds,
            ['medical_encounter_audits']
        );

        if ($encounterBlockers !== []) {
            $this->error('Очистка отменена: у medical_encounters есть дополнительные FK-зависимости.');
            $this->table(['Таблица', 'Колонка', 'Строк'], $encounterBlockers);
            return self::FAILURE;
        }

        $cabinetBlockers = $this->findUnexpectedForeignKeyChildren(
            'clinic_cabinets',
            $cabinetIds,
            ['patients', 'clinic_cabinet_schedules']
        );

        if ($cabinetBlockers !== []) {
            $this->error('Очистка отменена: у кабинетов есть дополнительные FK-зависимости.');
            $this->table(['Таблица', 'Колонка', 'Строк'], $cabinetBlockers);
            return self::FAILURE;
        }

        try {
            $deleted = DB::transaction(function () use (
                $clinicIds,
                $doctorIds,
                $registryIds,
                $encounterIds,
                $auditIds,
                $cabinetIds
            ): array {
                $lockedIds = DB::table('clinics')
                    ->whereIn('id', $clinicIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if ($lockedIds !== $clinicIds) {
                    throw new RuntimeException('Список клиник изменился. Повторите dry-run.');
                }

                // Recheck registry / encounter set inside transaction.
                $currentRegistryIds = $this->registryRecordIds($clinicIds);
                sort($currentRegistryIds);
                $expectedRegistryIds = $registryIds;
                sort($expectedRegistryIds);

                if ($currentRegistryIds !== $expectedRegistryIds) {
                    throw new RuntimeException('Набор тестовых записей регистратуры изменился. Повторите dry-run.');
                }

                $currentEncounterIds = $this->encounterIds($registryIds);
                sort($currentEncounterIds);
                $expectedEncounterIds = $encounterIds;
                sort($expectedEncounterIds);

                if ($currentEncounterIds !== $expectedEncounterIds) {
                    throw new RuntimeException('Набор медицинских карт изменился. Повторите dry-run.');
                }

                if ($this->unsafeEncounterRows($registryIds) !== []) {
                    throw new RuntimeException('Медицинская карта изменилась после dry-run. Удаление отменено.');
                }

                $currentCabinetIds = $this->clinicCabinetIds($clinicIds);
                sort($currentCabinetIds);
                $expectedCabinetIds = $cabinetIds;
                sort($expectedCabinetIds);

                if ($currentCabinetIds !== $expectedCabinetIds) {
                    throw new RuntimeException('Список кабинетов изменился после dry-run. Повторите предварительную проверку.');
                }

                $deleted = [
                    'medical_encounter_audits' => 0,
                    'medical_encounters' => 0,
                    'registry_records' => 0,
                    'explicit_clinic_children' => [],
                    'detached_patients' => 0,
                    'detached_patient_cabinets' => 0,
                    'detached_doctors' => 0,
                    'clinics' => 0,
                ];

                // 1. Delete audit rows first: FK RESTRICT -> medical_encounters.
                if ($auditIds !== [] && Schema::hasTable('medical_encounter_audits')) {
                    $deleted['medical_encounter_audits'] = DB::table('medical_encounter_audits')
                        ->whereIn('id', $auditIds)
                        ->delete();
                }

                // 2. Delete only empty absent/not_held encounters belonging to target registry records.
                if ($encounterIds !== [] && Schema::hasTable('medical_encounters')) {
                    $deleted['medical_encounters'] = DB::table('medical_encounters')
                        ->whereIn('id', $encounterIds)
                        ->delete();
                }

                // 3. Now registry records can be deleted: FK RESTRICT has been satisfied.
                if ($registryIds !== [] && Schema::hasTable('registry_records')) {
                    $deleted['registry_records'] = DB::table('registry_records')
                        ->whereIn('id', $registryIds)
                        ->delete();
                }

                // 4. Cabinets must be removed before clinic_buildings:
                // clinic_cabinets.building_id has ON DELETE RESTRICT.
                // Child clinic_cabinet_schedules are removed by FK ON DELETE CASCADE.
                if ($cabinetIds !== []
                    && Schema::hasTable('patients')
                    && Schema::hasColumn('patients', 'cabinet_id')) {
                    $deleted['detached_patient_cabinets'] = DB::table('patients')
                        ->whereIn('cabinet_id', $cabinetIds)
                        ->update(['cabinet_id' => null]);
                }

                if (Schema::hasTable('clinic_cabinets')
                    && Schema::hasColumn('clinic_cabinets', 'clinic_id')) {
                    $deleted['explicit_clinic_children']['clinic_cabinets'] =
                        DB::table('clinic_cabinets')
                            ->whereIn('clinic_id', $clinicIds)
                            ->delete();
                }

                // 5. Explicit clinic children that do not safely cascade or have NO ACTION.
                foreach (self::EXPLICIT_CLINIC_CHILD_TABLES as $table) {
                    if ($table === 'clinic_cabinets') {
                        continue;
                    }
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'clinic_id')) {
                        $deleted['explicit_clinic_children'][$table] = DB::table($table)
                            ->whereIn('clinic_id', $clinicIds)
                            ->delete();
                    }
                }

                // 6. Preserve patients; only remove their pointer to a deleted test clinic.
                if (Schema::hasTable('patients') && Schema::hasColumn('patients', 'clinic_id')) {
                    $deleted['detached_patients'] = DB::table('patients')
                        ->whereIn('clinic_id', $clinicIds)
                        ->update(['clinic_id' => null]);
                }

                // 7. Preserve doctor profiles and their medical references; detach only legacy clinic pointer.
                if (Schema::hasColumn('doctors', 'clinic_id')) {
                    $doctorUpdate = ['clinic_id' => null];

                    if (Schema::hasColumn('doctors', 'ready_for_telemedicine')) {
                        $doctorUpdate['ready_for_telemedicine'] = false;
                    }

                    $deleted['detached_doctors'] = DB::table('doctors')
                        ->whereIn('id', $doctorIds)
                        ->whereIn('clinic_id', $clinicIds)
                        ->update($doctorUpdate);
                }

                // 8. Delete clinics. Other normal child tables are handled by existing ON DELETE CASCADE.
                $deleted['clinics'] = DB::table('clinics')
                    ->whereIn('id', $clinicIds)
                    ->delete();

                if ($deleted['clinics'] !== count($clinicIds)) {
                    throw new RuntimeException(
                        'Ожидалось удалить ' . count($clinicIds) .
                        ' клиник, удалено ' . $deleted['clinics'] . '.'
                    );
                }

                return $deleted;
            }, 1);

            $this->newLine();
            $this->info('Очистка завершена успешно.');

            $this->table(
                ['Операция', 'Количество'],
                [
                    ['Удалено клиник', $deleted['clinics']],
                    ['Удалено аудитов медицинских карт', $deleted['medical_encounter_audits']],
                    ['Удалено медицинских карт', $deleted['medical_encounters']],
                    ['Удалено записей регистратуры', $deleted['registry_records']],
                    ['Отвязано пациентов от тестовых клиник', $deleted['detached_patients']],
                    ['Очищено ссылок пациентов на тестовые кабинеты', $deleted['detached_patient_cabinets']],
                    ['Отвязано профилей врачей от тестовых клиник', $deleted['detached_doctors']],
                ]
            );

            foreach ($deleted['explicit_clinic_children'] as $table => $count) {
                $this->line("Удалено из {$table}: {$count}");
            }

            $this->comment('Профили врачей и пациентов, лабораторные исследования, комиссии и консилиумы сохранены.');
            $this->comment('Клиники 0, 91 и 96 не затрагивались.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error('Очистка отменена, транзакция откачена: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function targetClinicIds(): array
    {
        return DB::table('clinics')
            ->where(function ($query): void {
                foreach (self::TARGET_RANGES as [$from, $to]) {
                    $query->orWhereBetween('id', [$from, $to]);
                }
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function testDoctorIds(array $clinicIds): array
    {
        return DB::table('doctors')
            ->whereIn('clinic_id', $clinicIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function registryRecordIds(array $clinicIds): array
    {
        if (!Schema::hasTable('registry_records') || !Schema::hasColumn('registry_records', 'clinic_id')) {
            return [];
        }

        return DB::table('registry_records')
            ->whereIn('clinic_id', $clinicIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function encounterIds(array $registryIds): array
    {
        if ($registryIds === [] || !Schema::hasTable('medical_encounters')) {
            return [];
        }

        return DB::table('medical_encounters')
            ->whereIn('registry_record_id', $registryIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function clinicCabinetIds(array $clinicIds): array
    {
        if ($clinicIds === []
            || !Schema::hasTable('clinic_cabinets')
            || !Schema::hasColumn('clinic_cabinets', 'clinic_id')) {
            return [];
        }

        return DB::table('clinic_cabinets')
            ->whereIn('clinic_id', $clinicIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function encounterAuditIds(array $encounterIds): array
    {
        if ($encounterIds === [] || !Schema::hasTable('medical_encounter_audits')) {
            return [];
        }

        return DB::table('medical_encounter_audits')
            ->whereIn('medical_encounter_id', $encounterIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * A medical encounter is auto-deletable only if it has no clinical content,
     * is absent/not_held, and has never been completed.
     */
    private function unsafeEncounterRows(array $registryIds): array
    {
        if ($registryIds === [] || !Schema::hasTable('medical_encounters')) {
            return [];
        }

        $rows = DB::table('medical_encounters')
            ->whereIn('registry_record_id', $registryIds)
            ->get();

        $unsafe = [];

        $clinicalFields = [
            'patient_condition',
            'disability_group',
            'disability_details',
            'complaints',
            'disease_history',
            'life_history',
            'social_history',
            'mental_status',
            'diagnosis_code',
            'diagnosis_title',
            'conclusion',
            'recommendations',
            'service_code',
            'service_name',
        ];

        foreach ($rows as $row) {
            $safe = ($row->attendance_status ?? null) === 'absent'
                && ($row->consultation_status ?? null) === 'not_held'
                && ($row->completed_at ?? null) === null;

            foreach ($clinicalFields as $field) {
                if (isset($row->{$field}) && trim((string) $row->{$field}) !== '') {
                    $safe = false;
                    break;
                }
            }

            if (!$safe) {
                $unsafe[] = [
                    $row->id,
                    $row->registry_record_id,
                    $row->attendance_status,
                    $row->consultation_status,
                    $row->completed_at ? 'yes' : 'no',
                    $row->diagnosis_code ?: '—',
                ];
            }
        }

        return $unsafe;
    }

    private function buildReport(
        array $clinicIds,
        array $doctorIds,
        array $registryIds,
        array $encounterIds,
        array $auditIds,
        array $cabinetIds
    ): array {
        $clinics = DB::table('clinics')
            ->whereIn('id', $clinicIds)
            ->orderBy('id')
            ->get(['id', 'name', 'clinic_type', 'parent_clinic_id']);

        $clinicScopedCounts = [];

        $tables = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('column_name', 'clinic_id')
            ->where('table_name', '<>', 'clinics')
            ->distinct()
            ->orderBy('table_name')
            ->pluck('table_name');

        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $count = DB::table($table)->whereIn('clinic_id', $clinicIds)->count();

            if ($count > 0) {
                $clinicScopedCounts[$table] = $count;
            }
        }

        $patientsRelated = 0;

        if (Schema::hasTable('patients')) {
            $patientsRelated = DB::table('patients')
                ->where(function ($query) use ($clinicIds, $doctorIds): void {
                    $query->whereIn('clinic_id', $clinicIds);

                    if ($doctorIds !== []) {
                        $query->orWhereIn('doctor_id', $doctorIds);
                    }
                })
                ->count();
        }

        $doctors = DB::table('doctors')
            ->whereIn('id', $doctorIds)
            ->orderBy('id')
            ->get(['id', 'user_id', 'clinic_id']);

        $encounters = Schema::hasTable('medical_encounters')
            ? DB::table('medical_encounters')
                ->whereIn('id', $encounterIds)
                ->get(['id', 'registry_record_id', 'attendance_status', 'consultation_status', 'completed_at', 'diagnosis_code'])
            : collect();

        return [
            'clinics' => $clinics,
            'clinic_scoped_counts' => $clinicScopedCounts,
            'patients_related' => $patientsRelated,
            'doctors' => $doctors,
            'registry_count' => count($registryIds),
            'encounters' => $encounters,
            'audit_count' => count($auditIds),
            'cabinet_count' => count($cabinetIds),
            'patients_with_target_cabinets' => ($cabinetIds !== [] && Schema::hasTable('patients'))
                ? DB::table('patients')->whereIn('cabinet_id', $cabinetIds)->count()
                : 0,
        ];
    }

    private function renderReport(array $report): void
    {
        $this->newLine();
        $this->info('NorhnaimMAS — аудит очистки Faker-клиник');
        $this->line('Удаляемые диапазоны: 1–90 и 92–95.');
        $this->line('Защищённые клиники: 0 (частная практика), 91 и 96.');

        $this->newLine();
        $this->info('Клиники: ' . $report['clinics']->count());

        $this->table(
            ['ID', 'Название', 'Тип', 'Родительская клиника'],
            $report['clinics']->map(fn ($row) => [
                $row->id,
                $row->name,
                $row->clinic_type,
                $row->parent_clinic_id ?? '—',
            ])->all()
        );

        $this->newLine();
        $this->info('Дочерние строки по clinic_id:');

        $this->table(
            ['Таблица', 'Количество'],
            collect($report['clinic_scoped_counts'])
                ->map(fn ($count, $table) => [$table, $count])
                ->values()
                ->all()
        );

        $this->newLine();
        $this->info('Профили врачей, которые будут отвязаны, но не удалены: ' . $report['doctors']->count());

        $this->table(
            ['Doctor ID', 'User ID', 'Текущий clinic_id'],
            $report['doctors']->map(fn ($row) => [
                $row->id,
                $row->user_id ?? '—',
                $row->clinic_id,
            ])->all()
        );

        $this->line('Пациенты, которые сохраняются: ' . $report['patients_related']);
        $this->line('Записи регистратуры для удаления: ' . $report['registry_count']);
        $this->line('Медицинские карты-кандидаты: ' . $report['encounters']->count());
        $this->line('Аудиты этих карт-кандидатов: ' . $report['audit_count']);
        $this->line('Кабинеты тестовых клиник: ' . $report['cabinet_count']);
        $this->line('Пациенты, у которых указан один из этих кабинетов: ' . $report['patients_with_target_cabinets']);

        if ($report['encounters']->isNotEmpty()) {
            $this->newLine();
            $this->info('Медицинские карты-кандидаты:');

            $this->table(
                ['Encounter ID', 'Registry ID', 'Attendance', 'Consultation', 'Completed', 'Diagnosis'],
                $report['encounters']->map(fn ($row) => [
                    $row->id,
                    $row->registry_record_id,
                    $row->attendance_status,
                    $row->consultation_status,
                    $row->completed_at ? 'yes' : 'no',
                    $row->diagnosis_code ?: '—',
                ])->all()
            );
        }

        $this->comment('Профили врачей, пациентов, лабораторные исследования, комиссии и консилиумы сохраняются.');
    }

    /**
     * Returns FKs referencing the target table, excluding explicitly handled child tables.
     */
    private function findUnexpectedForeignKeyChildren(
        string $parentTable,
        array $parentIds,
        array $allowedChildren
    ): array {
        if (DB::getDriverName() !== 'pgsql' || $parentIds === []) {
            return [];
        }

        $constraints = DB::select("
            SELECT DISTINCT
                child.relname AS table_name,
                a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_class child ON child.oid = c.conrelid
            JOIN pg_namespace ns ON ns.oid = child.relnamespace
            JOIN pg_attribute a
              ON a.attrelid = c.conrelid
             AND a.attnum = ANY(c.conkey)
            WHERE c.contype = 'f'
              AND c.confrelid = to_regclass(?)
              AND ns.nspname = 'public'
        ", ["public.{$parentTable}"]);

        $result = [];

        foreach ($constraints as $constraint) {
            if (in_array($constraint->table_name, $allowedChildren, true)) {
                continue;
            }

            if (!Schema::hasTable($constraint->table_name)
                || !Schema::hasColumn($constraint->table_name, $constraint->column_name)) {
                continue;
            }

            $count = DB::table($constraint->table_name)
                ->whereIn($constraint->column_name, $parentIds)
                ->count();

            if ($count > 0) {
                $result[] = [
                    $constraint->table_name,
                    $constraint->column_name,
                    $count,
                ];
            }
        }

        return $result;
    }

    private function findRestrictBlockersForClinics(array $clinicIds): array
    {
        if (DB::getDriverName() !== 'pgsql') {
            return [];
        }

        $constraints = DB::select("
            SELECT DISTINCT
                child.relname AS table_name,
                a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_class child ON child.oid = c.conrelid
            JOIN pg_namespace ns ON ns.oid = child.relnamespace
            JOIN pg_attribute a
              ON a.attrelid = c.conrelid
             AND a.attnum = ANY(c.conkey)
            WHERE c.contype = 'f'
              AND c.confrelid = 'public.clinics'::regclass
              AND ns.nspname = 'public'
              AND c.confdeltype IN ('a', 'r')
        ");

        $result = [];

        foreach ($constraints as $constraint) {
            if (in_array($constraint->table_name, self::EXPLICIT_CLINIC_CHILD_TABLES, true)) {
                continue;
            }

            if (!Schema::hasTable($constraint->table_name)
                || !Schema::hasColumn($constraint->table_name, $constraint->column_name)) {
                continue;
            }

            $count = DB::table($constraint->table_name)
                ->whereIn($constraint->column_name, $clinicIds)
                ->count();

            if ($count > 0) {
                $result[] = [
                    'table' => $constraint->table_name,
                    'column' => $constraint->column_name,
                    'count' => $count,
                ];
            }
        }

        return $result;
    }

    private function findProtectedChildClinics(array $clinicIds): array
    {
        if (!Schema::hasColumn('clinics', 'parent_clinic_id')) {
            return [];
        }

        return DB::table('clinics')
            ->whereIn('parent_clinic_id', $clinicIds)
            ->whereNotIn('id', $clinicIds)
            ->orderBy('id')
            ->get(['id', 'name', 'parent_clinic_id'])
            ->map(fn ($row) => [
                (int) $row->id,
                (string) $row->name,
                (int) $row->parent_clinic_id,
            ])
            ->all();
    }
}
