<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class BackfillClinicDoctors extends Command
{
    protected $signature = 'norhnaim:backfill-clinic-doctors
                            {--dry-run : Показать план переноса без изменений}
                            {--execute : Выполнить перенос}
                            {--confirm= : Подтверждение BACKFILL-CLINIC-DOCTORS}
                            {--backup-confirmed : Подтвердить наличие проверенной резервной копии PostgreSQL}';

    protected $description = 'Перенос legacy-связей doctors.clinic_id в clinic_doctors с проверкой дополнительных рабочих связей';

    private const CONFIRMATION_PHRASE = 'BACKFILL-CLINIC-DOCTORS';

    private const TEST_CLINIC_RANGES = [
        [1, 90],
        [92, 95],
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
                $this->error('Для выполнения укажите --confirm=' . self::CONFIRMATION_PHRASE);
                return self::FAILURE;
            }

            if (!(bool) $this->option('backup-confirmed')) {
                $this->error('Перед переносом создайте и проверьте backup PostgreSQL, затем добавьте --backup-confirmed.');
                return self::FAILURE;
            }
        }

        if (DB::getDriverName() !== 'pgsql') {
            $this->error('Эта команда рассчитана на PostgreSQL.');
            return self::FAILURE;
        }

        foreach ([
            'doctors',
            'clinics',
            'clinic_doctors',
        ] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Не найдена обязательная таблица {$table}.");
                return self::FAILURE;
            }
        }

        foreach (['clinic_id', 'ready_for_telemedicine'] as $column) {
            if (!Schema::hasColumn('doctors', $column)) {
                $this->error("В doctors отсутствует обязательная колонка {$column}.");
                return self::FAILURE;
            }
        }

        $legacyRows = $this->legacyRows();

        if ($legacyRows === []) {
            $this->info('Нет врачей с заполненным doctors.clinic_id. Перенос не требуется.');
            return self::SUCCESS;
        }

        $validationErrors = $this->validateLegacyRows($legacyRows);

        if ($validationErrors !== []) {
            $this->error('Перенос остановлен: найдены некорректные legacy-связи.');
            $this->table(
                ['Doctor ID', 'Clinic ID', 'Причина'],
                $validationErrors
            );
            return self::FAILURE;
        }

        $operational = $this->collectOperationalPairs();
        $operationalReview = $this->classifyOperationalPairs($operational, $legacyRows);

        $plan = $this->buildPlan($legacyRows);

        $this->renderReport($legacyRows, $plan, $operationalReview);

        if ($operationalReview['additional_valid'] !== []) {
            $this->newLine();
            $this->warn(
                'Есть дополнительные действующие связи врач-клиника, которых нет в doctors.clinic_id. ' .
                'Команда не будет создавать их автоматически.'
            );

            $this->table(
                ['Doctor ID', 'Clinic ID', 'Источники'],
                $this->formatPairs($operationalReview['additional_valid'])
            );

            if ($execute) {
                $this->error('Сначала разберите дополнительные связи, затем повторите backfill.');
                return self::FAILURE;
            }
        }

        if ($operationalReview['orphan_doctors'] !== []) {
            $this->newLine();
            $this->warn('Найдены рабочие записи с doctor_id, для которого нет профиля doctors:');
            $this->table(
                ['Doctor ID', 'Clinic ID', 'Источники'],
                $this->formatPairs($operationalReview['orphan_doctors'])
            );
            $this->comment('Эти записи не переносятся. Они остаются для отдельного разбора.');
        }

        if ($operationalReview['missing_clinics'] !== []) {
            $this->newLine();
            $this->warn('Найдены рабочие записи со ссылками на отсутствующие клиники:');
            $this->table(
                ['Doctor ID', 'Clinic ID', 'Источники'],
                $this->formatPairs($operationalReview['missing_clinics'])
            );
        }

        if (!$execute) {
            $this->newLine();
            $this->comment('Dry-run завершён. База данных не изменялась.');
            $this->line(
                'Для выполнения после backup: php artisan norhnaim:backfill-clinic-doctors ' .
                '--execute --confirm=' . self::CONFIRMATION_PHRASE . ' --backup-confirmed'
            );
            return self::SUCCESS;
        }

        if ($operationalReview['additional_valid'] !== []) {
            return self::FAILURE;
        }

        try {
            $result = DB::transaction(function () use ($legacyRows): array {
                $currentRows = $this->legacyRows();
                $this->assertSameLegacySet($legacyRows, $currentRows);

                $currentErrors = $this->validateLegacyRows($currentRows);
                if ($currentErrors !== []) {
                    throw new RuntimeException('Legacy-связи изменились после dry-run.');
                }

                $inserted = 0;
                $alreadyLinked = 0;
                $primaryNotSet = [];

                foreach ($currentRows as $row) {
                    $existing = DB::table('clinic_doctors')
                        ->where('doctor_id', $row->doctor_id)
                        ->where('clinic_id', $row->clinic_id)
                        ->whereIn('status', ['active', 'suspended'])
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        $alreadyLinked++;
                        continue;
                    }

                    $hasPrimary = DB::table('clinic_doctors')
                        ->where('doctor_id', $row->doctor_id)
                        ->where('status', 'active')
                        ->where('is_primary', true)
                        ->exists();

                    $isPrimary = !$hasPrimary;

                    $now = now();

                    DB::table('clinic_doctors')->insert([
                        'clinic_id' => $row->clinic_id,
                        'doctor_id' => $row->doctor_id,
                        'status' => 'active',
                        'is_primary' => $isPrimary,
                        'position_title' => null,
                        'employment_type' => null,
                        'ready_for_telemedicine' => (bool) $row->ready_for_telemedicine,
                        'started_at' => null,
                        'ended_at' => null,
                        'created_by_user_id' => null,
                        'accepted_at' => null,
                        'source' => 'legacy',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $inserted++;

                    if (!$isPrimary) {
                        $primaryNotSet[] = (int) $row->doctor_id;
                    }
                }

                return [
                    'inserted' => $inserted,
                    'already_linked' => $alreadyLinked,
                    'primary_not_set' => $primaryNotSet,
                ];
            }, 1);

            $this->newLine();
            $this->info('Перенос legacy-связей завершён успешно.');

            $this->table(
                ['Операция', 'Количество'],
                [
                    ['Создано связей clinic_doctors', $result['inserted']],
                    ['Уже существовало активных/приостановленных связей', $result['already_linked']],
                    ['Всего legacy-связей обработано', count($legacyRows)],
                ]
            );

            if ($result['primary_not_set'] !== []) {
                $this->warn(
                    'Для врачей уже существует другая основная активная связь; is_primary не изменялся: ' .
                    implode(', ', $result['primary_not_set'])
                );
            }

            $this->comment('Исходные doctors.clinic_id и doctors.ready_for_telemedicine не изменялись.');
            $this->comment('Дополнительные рабочие, временные и исторические связи автоматически не создавались.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error('Перенос отменён, транзакция откачена: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    /**
     * Current legacy source of truth for the initial backfill.
     */
    private function legacyRows(): array
    {
        return DB::table('doctors as d')
            ->leftJoin('clinics as c', 'c.id', '=', 'd.clinic_id')
            ->whereNotNull('d.clinic_id')
            ->orderBy('d.id')
            ->get([
                'd.id as doctor_id',
                'd.user_id',
                'd.surname',
                'd.name',
                'd.profession',
                'd.clinic_id',
                'd.ready_for_telemedicine',
                'c.id as matched_clinic_id',
                'c.name as clinic_name',
                'c.system_code',
                'c.registration_status',
            ])
            ->all();
    }

    private function validateLegacyRows(array $rows): array
    {
        $errors = [];

        foreach ($rows as $row) {
            $doctorId = (int) $row->doctor_id;
            $clinicId = (int) $row->clinic_id;

            if ($row->matched_clinic_id === null) {
                $errors[] = [$doctorId, $clinicId, 'Клиника не существует'];
                continue;
            }

            if ($this->isTestClinicId($clinicId)) {
                $errors[] = [$doctorId, $clinicId, 'Это подтверждённый диапазон удалённых Faker-клиник'];
                continue;
            }

            if ($clinicId === 0 && $row->system_code !== 'private_practice') {
                $errors[] = [$doctorId, $clinicId, 'Для clinics.id = 0 отсутствует system_code = private_practice'];
                continue;
            }

            if ($clinicId !== 0
                && $row->registration_status !== null
                && $row->registration_status !== 'active') {
                $errors[] = [$doctorId, $clinicId, 'Клиника не имеет статуса active'];
            }
        }

        return $errors;
    }

    private function isTestClinicId(int $clinicId): bool
    {
        foreach (self::TEST_CLINIC_RANGES as [$from, $to]) {
            if ($clinicId >= $from && $clinicId <= $to) {
                return true;
            }
        }

        return false;
    }

    private function buildPlan(array $legacyRows): array
    {
        $plan = [];

        foreach ($legacyRows as $row) {
            $existing = DB::table('clinic_doctors')
                ->where('doctor_id', $row->doctor_id)
                ->where('clinic_id', $row->clinic_id)
                ->whereIn('status', ['active', 'suspended'])
                ->first();

            $plan[] = [
                'doctor_id' => (int) $row->doctor_id,
                'clinic_id' => (int) $row->clinic_id,
                'doctor_name' => trim(($row->surname ?? '') . ' ' . ($row->name ?? '')),
                'user_id' => $row->user_id,
                'clinic_name' => $row->clinic_name,
                'ready_for_telemedicine' => (bool) $row->ready_for_telemedicine,
                'action' => $existing ? 'Уже существует — пропустить' : 'Создать active / legacy',
            ];
        }

        return $plan;
    }

    private function collectOperationalPairs(): array
    {
        $pairs = [];

        // Stable operational assignments.
        $this->addSimplePairs($pairs, 'clinic_cabinets', 'clinic_id', 'doctor_id', 'clinic_cabinets.doctor_id', 'operational');
        $this->addSimplePairs($pairs, 'clinic_district_doctors', 'clinic_id', 'doctor_id', 'clinic_district_doctors', 'operational');
        $this->addSimplePairs($pairs, 'clinic_districts', 'clinic_id', 'doctor_id', 'clinic_districts.doctor_id', 'operational');
        $this->addSimplePairs($pairs, 'clinic_districts', 'clinic_id', 'home_visit_doctor_id', 'clinic_districts.home_visit_doctor_id', 'operational');
        $this->addSimplePairs($pairs, 'employee_work_schedules', 'clinic_id', 'employee_id', 'employee_work_schedules.employee_id', 'operational', 'employee_type');
        $this->addSimplePairs($pairs, 'employee_vacations', 'clinic_id', 'employee_id', 'employee_vacations.employee_id', 'operational', 'employee_type');
        $this->addSimplePairs($pairs, 'hospital_departments', 'clinic_id', 'head_doctor_id', 'hospital_departments.head_doctor_id', 'operational');
        $this->addSimplePairs($pairs, 'hospital_duties', 'clinic_id', 'employee_id', 'hospital_duties.employee_id', 'operational', 'employee_type');

        if (Schema::hasTable('hospital_department_doctors')
            && Schema::hasTable('hospital_departments')
            && Schema::hasColumn('hospital_department_doctors', 'doctor_id')
            && Schema::hasColumn('hospital_department_doctors', 'hospital_department_id')
            && Schema::hasColumn('hospital_departments', 'clinic_id')) {
            $rows = DB::table('hospital_department_doctors as hdd')
                ->join('hospital_departments as hd', 'hd.id', '=', 'hdd.hospital_department_id')
                ->whereNotNull('hd.clinic_id')
                ->whereNotNull('hdd.doctor_id')
                ->select(['hd.clinic_id', 'hdd.doctor_id'])
                ->distinct()
                ->get();

            $this->mergePairs($pairs, $rows, 'hospital_department_doctors', 'operational');
        }

        if (Schema::hasTable('clinics')
            && Schema::hasColumn('clinics', 'headmaster_id')) {
            $rows = DB::table('clinics')
                ->whereNotNull('headmaster_id')
                ->selectRaw('id AS clinic_id, headmaster_id AS doctor_id')
                ->get();

            $this->mergePairs($pairs, $rows, 'clinics.headmaster_id', 'operational');
        }

        // Temporary substitutions are reported separately and never promoted to employment links.
        $this->addSimplePairs($pairs, 'clinic_cabinets', 'clinic_id', 'replace_doctor_id', 'clinic_cabinets.replace_doctor_id', 'temporary');
        $this->addSimplePairs($pairs, 'clinic_districts', 'clinic_id', 'replaced_doctor_id', 'clinic_districts.replaced_doctor_id', 'temporary');
        $this->addSimplePairs($pairs, 'employee_vacations', 'clinic_id', 'replace_doctor_id', 'employee_vacations.replace_doctor_id', 'temporary');
        $this->addSimplePairs($pairs, 'doctor_schedule_replacements', 'clinic_id', 'base_doctor_id', 'doctor_schedule_replacements.base_doctor_id', 'temporary');
        $this->addSimplePairs($pairs, 'doctor_schedule_replacements', 'clinic_id', 'replacement_doctor_id', 'doctor_schedule_replacements.replacement_doctor_id', 'temporary');

        return $pairs;
    }

    private function addSimplePairs(
        array &$pairs,
        string $table,
        string $clinicColumn,
        string $doctorColumn,
        string $source,
        string $category,
        ?string $typeColumn = null
    ): void {
        if (!Schema::hasTable($table)
            || !Schema::hasColumn($table, $clinicColumn)
            || !Schema::hasColumn($table, $doctorColumn)) {
            return;
        }

        $query = DB::table($table)
            ->whereNotNull($clinicColumn)
            ->whereNotNull($doctorColumn);

        if ($typeColumn !== null && Schema::hasColumn($table, $typeColumn)) {
            $query->where($typeColumn, 'doctor');
        }

        $rows = $query
            ->select([
                $clinicColumn . ' as clinic_id',
                $doctorColumn . ' as doctor_id',
            ])
            ->distinct()
            ->get();

        $this->mergePairs($pairs, $rows, $source, $category);
    }

    private function mergePairs(array &$pairs, $rows, string $source, string $category): void
    {
        foreach ($rows as $row) {
            $doctorId = (int) $row->doctor_id;
            $clinicId = (int) $row->clinic_id;

            if ($doctorId <= 0 || $clinicId < 0) {
                continue;
            }

            $key = $doctorId . ':' . $clinicId;

            if (!isset($pairs[$key])) {
                $pairs[$key] = [
                    'doctor_id' => $doctorId,
                    'clinic_id' => $clinicId,
                    'sources' => [],
                    'categories' => [],
                ];
            }

            $pairs[$key]['sources'][$source] = true;
            $pairs[$key]['categories'][$category] = true;
        }
    }

    private function classifyOperationalPairs(array $pairs, array $legacyRows): array
    {
        $legacySet = [];

        foreach ($legacyRows as $row) {
            $legacySet[(int) $row->doctor_id . ':' . (int) $row->clinic_id] = true;
        }

        $doctorIds = array_values(array_unique(array_map(
            fn ($pair) => $pair['doctor_id'],
            array_values($pairs)
        )));

        $clinicIds = array_values(array_unique(array_map(
            fn ($pair) => $pair['clinic_id'],
            array_values($pairs)
        )));

        $existingDoctors = $doctorIds === []
            ? []
            : DB::table('doctors')->whereIn('id', $doctorIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $existingClinics = $clinicIds === []
            ? []
            : DB::table('clinics')->whereIn('id', $clinicIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $doctorSet = array_fill_keys($existingDoctors, true);
        $clinicSet = array_fill_keys($existingClinics, true);

        $result = [
            'additional_valid' => [],
            'orphan_doctors' => [],
            'missing_clinics' => [],
            'temporary' => [],
            'stale_test_clinics' => [],
        ];

        foreach ($pairs as $key => $pair) {
            $categories = array_keys($pair['categories']);

            if (in_array('temporary', $categories, true)) {
                $result['temporary'][] = $pair;
                continue;
            }

            if (isset($legacySet[$key])) {
                continue;
            }

            if ($this->isTestClinicId($pair['clinic_id'])) {
                $result['stale_test_clinics'][] = $pair;
                continue;
            }

            if (!isset($doctorSet[$pair['doctor_id']])) {
                $result['orphan_doctors'][] = $pair;
                continue;
            }

            if (!isset($clinicSet[$pair['clinic_id']])) {
                $result['missing_clinics'][] = $pair;
                continue;
            }

            $result['additional_valid'][] = $pair;
        }

        return $result;
    }

    private function renderReport(array $legacyRows, array $plan, array $operationalReview): void
    {
        $this->newLine();
        $this->info('NorhnaimMAS — перенос врачей в clinic_doctors');
        $this->line('Источник основного переноса: doctors.clinic_id.');
        $this->line('Клиники 1–90 и 92–95 запрещены как удалённые Faker-данные.');
        $this->line('clinics.id = 0 сохраняется как частная практика.');

        $this->newLine();
        $this->info('Основные legacy-связи: ' . count($legacyRows));

        $this->table(
            ['Doctor ID', 'Врач', 'User ID', 'Clinic ID', 'Клиника', 'Телемедицина', 'Действие'],
            array_map(fn ($row) => [
                $row['doctor_id'],
                $row['doctor_name'] !== '' ? $row['doctor_name'] : '—',
                $row['user_id'] ?? '—',
                $row['clinic_id'],
                $row['clinic_name'] ?? '—',
                $row['ready_for_telemedicine'] ? 'Да' : 'Нет',
                $row['action'],
            ], $plan)
        );

        $this->newLine();
        $this->info('Дополнительные связи из рабочих таблиц, не являющиеся источником автоматического переноса:');

        $this->table(
            ['Категория', 'Количество пар'],
            [
                ['Дополнительные действующие кандидаты', count($operationalReview['additional_valid'])],
                ['Записи без профиля doctors', count($operationalReview['orphan_doctors'])],
                ['Ссылки на отсутствующие клиники', count($operationalReview['missing_clinics'])],
                ['Временные назначения', count($operationalReview['temporary'])],
                ['Остаточные ссылки на Faker-клиники', count($operationalReview['stale_test_clinics'])],
            ]
        );

        if ($operationalReview['temporary'] !== []) {
            $this->comment('Временные замены не превращаются в постоянные связи clinic_doctors.');
        }

        if ($operationalReview['stale_test_clinics'] !== []) {
            $this->warn('Остались операционные ссылки на удалённые тестовые клиники. Они не переносятся.');
        }
    }

    private function formatPairs(array $pairs): array
    {
        return array_map(
            fn ($pair) => [
                $pair['doctor_id'],
                $pair['clinic_id'],
                implode(', ', array_keys($pair['sources'])),
            ],
            $pairs
        );
    }

    private function assertSameLegacySet(array $before, array $after): void
    {
        $makeSet = static function (array $rows): array {
            $set = [];

            foreach ($rows as $row) {
                $set[(int) $row->doctor_id . ':' . (int) $row->clinic_id] = true;
            }

            ksort($set);
            return $set;
        };

        if ($makeSet($before) !== $makeSet($after)) {
            throw new RuntimeException('Список doctors.clinic_id изменился после dry-run. Повторите команду.');
        }
    }
}
