<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditClinicOrganizationMigration extends Command
{
    protected $signature = 'norhnaim:clinic-organization-audit
                            {--json : Вывести результат в JSON}';

    protected $description = 'Read-only аудит существующих связей врачей и клиник перед переходом на multi-clinic архитектуру';

    public function handle(): int
    {
        $doctorCount = Schema::hasTable('doctors') ? DB::table('doctors')->count() : 0;
        $clinicCount = Schema::hasTable('clinics') ? DB::table('clinics')->count() : 0;

        $doctorsWithClinic = Schema::hasColumn('doctors', 'clinic_id')
            ? DB::table('doctors')->whereNotNull('clinic_id')->count()
            : 0;

        $doctorsWithoutClinic = Schema::hasColumn('doctors', 'clinic_id')
            ? DB::table('doctors')->whereNull('clinic_id')->count()
            : 0;

        $doctorsWithoutUser = Schema::hasColumn('doctors', 'user_id')
            ? DB::table('doctors')->whereNull('user_id')->count()
            : 0;

        $doctorsWithMissingClinic = 0;
        $missingClinicIds = [];

        if (
            Schema::hasTable('doctors')
            && Schema::hasTable('clinics')
            && Schema::hasColumn('doctors', 'clinic_id')
        ) {
            $doctorsWithMissingClinic = DB::table('doctors as d')
                ->leftJoin('clinics as c', 'c.id', '=', 'd.clinic_id')
                ->whereNotNull('d.clinic_id')
                ->whereNull('c.id')
                ->count();

            $missingClinicIds = DB::table('doctors as d')
                ->leftJoin('clinics as c', 'c.id', '=', 'd.clinic_id')
                ->whereNotNull('d.clinic_id')
                ->whereNull('c.id')
                ->distinct()
                ->orderBy('d.clinic_id')
                ->pluck('d.clinic_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $duplicateDoctorUserIds = [];
        if (Schema::hasColumn('doctors', 'user_id')) {
            $duplicateDoctorUserIds = DB::table('doctors')
                ->whereNotNull('user_id')
                ->select('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1')
                ->orderBy('user_id')
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $pairs = [];
        $sources = [];

        $this->collectPairs(
            'doctors',
            'clinic_id',
            'id',
            'legacy_doctors_clinic_id',
            $pairs,
            $sources,
            true
        );

        $this->collectPairs(
            'clinic_cabinets',
            'clinic_id',
            'doctor_id',
            'clinic_cabinets.doctor_id',
            $pairs,
            $sources
        );

        $this->collectPairs(
            'clinic_cabinets',
            'clinic_id',
            'replace_doctor_id',
            'clinic_cabinets.replace_doctor_id',
            $pairs,
            $sources
        );

        $this->collectPairs(
            'clinic_district_doctors',
            'clinic_id',
            'doctor_id',
            'clinic_district_doctors',
            $pairs,
            $sources
        );

        $this->collectPairs(
            'employee_work_schedules',
            'clinic_id',
            'employee_id',
            'employee_work_schedules.doctor',
            $pairs,
            $sources,
            false,
            fn ($query) => $query->where('employee_type', 'doctor')
        );

        $this->collectPairs(
            'doctor_schedule_replacements',
            'clinic_id',
            'base_doctor_id',
            'doctor_schedule_replacements.base_doctor_id',
            $pairs,
            $sources
        );

        $this->collectPairs(
            'doctor_schedule_replacements',
            'clinic_id',
            'replacement_doctor_id',
            'doctor_schedule_replacements.replacement_doctor_id',
            $pairs,
            $sources
        );

        if (
            Schema::hasTable('hospital_department_doctors')
            && Schema::hasTable('hospital_departments')
            && Schema::hasColumn('hospital_department_doctors', 'doctor_id')
            && Schema::hasColumn('hospital_department_doctors', 'hospital_department_id')
            && Schema::hasColumn('hospital_departments', 'clinic_id')
        ) {
            $rows = DB::table('hospital_department_doctors as hdd')
                ->join('hospital_departments as hd', 'hd.id', '=', 'hdd.hospital_department_id')
                ->select(['hd.clinic_id', 'hdd.doctor_id'])
                ->distinct()
                ->get();

            $this->addRows($rows, 'hospital_department_doctors', $pairs, $sources);
        }

        if (
            Schema::hasTable('hospital_departments')
            && Schema::hasColumn('hospital_departments', 'head_doctor_id')
            && Schema::hasColumn('hospital_departments', 'clinic_id')
        ) {
            $rows = DB::table('hospital_departments')
                ->whereNotNull('head_doctor_id')
                ->selectRaw('clinic_id, head_doctor_id AS doctor_id')
                ->distinct()
                ->get();

            $this->addRows($rows, 'hospital_departments.head_doctor_id', $pairs, $sources);
        }

        $clinicZeroExists = Schema::hasTable('clinics')
            && DB::table('clinics')->where('id', 0)->exists();

        $doctorsWithClinicZero = Schema::hasColumn('doctors', 'clinic_id')
            ? DB::table('doctors')->where('clinic_id', 0)->count()
            : 0;

        $legacyAdminAccessCount = Schema::hasTable('hospital_admin_clinic_accesses')
            ? DB::table('hospital_admin_clinic_accesses')->count()
            : 0;

        $data = [
            'branch_note' => 'Запустите команду на базе проекта из ветки fix/telemedicine-service.',
            'counts' => [
                'clinics' => $clinicCount,
                'doctors' => $doctorCount,
                'doctors_with_legacy_clinic_id' => $doctorsWithClinic,
                'doctors_without_legacy_clinic_id' => $doctorsWithoutClinic,
                'doctors_without_user_id' => $doctorsWithoutUser,
                'doctors_with_missing_clinic' => $doctorsWithMissingClinic,
                'doctors_with_clinic_id_zero' => $doctorsWithClinicZero,
                'clinic_id_zero_exists' => $clinicZeroExists,
                'distinct_clinic_doctor_pairs_across_sources' => count($pairs),
                'duplicate_doctor_user_ids_count' => count($duplicateDoctorUserIds),
                'legacy_hospital_admin_access_rows' => $legacyAdminAccessCount,
            ],
            'candidate_pairs_by_source' => $sources,
            'missing_clinic_ids' => $missingClinicIds,
            'duplicate_doctor_user_ids' => $duplicateDoctorUserIds,
            'new_schema_already_installed' => [
                'medical_organizations' => Schema::hasTable('medical_organizations'),
                'clinic_doctors' => Schema::hasTable('clinic_doctors'),
                'organization_memberships' => Schema::hasTable('organization_memberships'),
                'clinic_user_memberships' => Schema::hasTable('clinic_user_memberships'),
            ],
        ];

        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $this->info('Аудит завершён. Команда не изменяла базу данных.');

        $this->table(
            ['Показатель', 'Значение'],
            collect($data['counts'])
                ->map(fn ($value, $key) => [$key, is_bool($value) ? ($value ? 'да' : 'нет') : $value])
                ->values()
                ->all()
        );

        $this->newLine();
        $this->info('Кандидаты связей врач-клиника по источникам:');

        $this->table(
            ['Источник', 'Уникальных пар'],
            collect($sources)
                ->map(fn ($count, $source) => [$source, $count])
                ->values()
                ->all()
        );

        if ($missingClinicIds !== []) {
            $this->warn('Найдены clinic_id, которых нет в clinics: ' . implode(', ', $missingClinicIds));
        }

        if ($duplicateDoctorUserIds !== []) {
            $this->warn('Найдены user_id, связанные с несколькими профилями doctors: ' . implode(', ', $duplicateDoctorUserIds));
        }

        $this->comment('Следующий шаг — проверить этот отчёт и только затем выполнять backfill в clinic_doctors.');

        return self::SUCCESS;
    }

    private function collectPairs(
        string $table,
        string $clinicColumn,
        string $doctorColumn,
        string $source,
        array &$pairs,
        array &$sources,
        bool $doctorColumnIsId = false,
        ?callable $filter = null
    ): void {
        if (
            !Schema::hasTable($table)
            || !Schema::hasColumn($table, $clinicColumn)
            || !Schema::hasColumn($table, $doctorColumn)
        ) {
            return;
        }

        $query = DB::table($table)
            ->whereNotNull($clinicColumn)
            ->whereNotNull($doctorColumn);

        if ($filter !== null) {
            $filter($query);
        }

        $rows = $query
            ->select([
                $clinicColumn . ' as clinic_id',
                $doctorColumn . ' as doctor_id',
            ])
            ->distinct()
            ->get();

        if ($doctorColumnIsId) {
            // Для doctors: clinic_id + doctors.id — именно legacy-пара.
            $this->addRows($rows, $source, $pairs, $sources);
            return;
        }

        $this->addRows($rows, $source, $pairs, $sources);
    }

    private function addRows($rows, string $source, array &$pairs, array &$sources): void
    {
        $sourcePairs = [];

        foreach ($rows as $row) {
            $clinicId = (int) $row->clinic_id;
            $doctorId = (int) $row->doctor_id;

            if ($clinicId < 0 || $doctorId <= 0) {
                continue;
            }

            $key = $clinicId . ':' . $doctorId;
            $pairs[$key] = true;
            $sourcePairs[$key] = true;
        }

        $sources[$source] = count($sourcePairs);
    }
}
