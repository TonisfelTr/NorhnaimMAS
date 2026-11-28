<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

class BackfillStaffRelations extends Command
{
    protected $signature = 'norhnaim:backfill-staff-relations
        {--dry-run : Только показать план, ничего не менять}
        {--execute : Выполнить перенос}
        {--confirm= : Требуемая строка подтверждения}
        {--backup-confirmed : Подтверждение наличия резервной копии}';

    protected $description = 'Безопасный перенос legacy-связей медсестёр и лабораторного персонала';

    public function handle(): int
    {
        foreach (['nurses', 'clinic_nurses', 'clinics', 'users', 'laboratory_staff', 'employee_vacations'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Не найдена обязательная таблица {$table}.");
                return self::FAILURE;
            }
        }

        $execute = (bool) $this->option('execute');

        if ($execute && $this->option('confirm') !== 'BACKFILL-STAFF-RELATIONS') {
            $this->error('Для выполнения укажите --confirm=BACKFILL-STAFF-RELATIONS.');
            return self::FAILURE;
        }

        if ($execute && !$this->option('backup-confirmed')) {
            $this->error('Перед выполнением подтвердите резервную копию через --backup-confirmed.');
            return self::FAILURE;
        }

        $nurseCandidates = [];
        foreach (DB::table('nurses')->whereNotNull('clinic_id')->orderBy('id')->get() as $nurse) {
            $clinicExists = DB::table('clinics')->where('id', $nurse->clinic_id)->exists();
            $alreadyLinked = DB::table('clinic_nurses')
                ->where('clinic_id', $nurse->clinic_id)
                ->where('nurse_id', $nurse->id)
                ->whereIn('status', ['active', 'suspended'])
                ->exists();

            $nurseCandidates[] = [
                'nurse_id' => (int) $nurse->id,
                'clinic_id' => (int) $nurse->clinic_id,
                'clinic_exists' => $clinicExists,
                'already_linked' => $alreadyLinked,
                'profession' => $nurse->profession,
                'created_at' => $nurse->created_at,
            ];
        }

        $legacyLaborants = [];
        User::query()->orderBy('id')->chunkById(100, function ($users) use (&$legacyLaborants): void {
            foreach ($users as $user) {
                $hasLegacyClinic = $user->laboratory_clinic_id !== null;
                $hasLaborantRole = $user->hasRole('laborant');

                if (!$hasLegacyClinic && !$hasLaborantRole) {
                    continue;
                }

                $profileExists = DB::table('laboratory_staff')->where('user_id', $user->id)->exists();

                $legacyLaborants[] = [
                    'user_id' => (int) $user->id,
                    'legacy_clinic_id' => $user->laboratory_clinic_id !== null ? (int) $user->laboratory_clinic_id : null,
                    'profile_exists' => $profileExists,
                    'login' => $user->getRawOriginal('login'),
                    'email' => $user->email,
                ];
            }
        });

        $orphanVacations = DB::table('employee_vacations as ev')
            ->leftJoin('nurses as n', 'n.id', '=', 'ev.employee_id')
            ->where('ev.employee_type', 'nurse')
            ->whereNull('n.id')
            ->orderBy('ev.id')
            ->get(['ev.id', 'ev.employee_id', 'ev.clinic_id', 'ev.date_from', 'ev.date_to']);

        $this->info('NorhnaimMAS — backfill связей медицинского персонала');
        $this->table(
            ['Nurse ID', 'Clinic ID', 'Clinic exists', 'Already linked', 'Profession'],
            array_map(fn (array $r) => [$r['nurse_id'], $r['clinic_id'], $r['clinic_exists'] ? 'Да' : 'Нет', $r['already_linked'] ? 'Да' : 'Нет', $r['profession'] ?? '—'], $nurseCandidates)
        );
        $this->table(
            ['User ID', 'Legacy clinic ID', 'Profile exists', 'Login', 'Email'],
            array_map(fn (array $r) => [$r['user_id'], $r['legacy_clinic_id'] ?? '—', $r['profile_exists'] ? 'Да' : 'Нет', $r['login'] ?? '—', $r['email'] ?? '—'], $legacyLaborants)
        );

        $this->warn('Отпуска nurse без профиля nurses: ' . $orphanVacations->count());
        if ($orphanVacations->isNotEmpty()) {
            $this->table(
                ['Vacation ID', 'Missing Nurse ID', 'Clinic ID', 'From', 'To'],
                $orphanVacations->map(fn ($r) => [$r->id, $r->employee_id, $r->clinic_id, $r->date_from, $r->date_to])->all()
            );
        }

        $nursesToCreate = collect($nurseCandidates)->filter(fn (array $r) => $r['clinic_exists'] && !$r['already_linked']);
        $profilesToCreate = collect($legacyLaborants)->filter(fn (array $r) => !$r['profile_exists']);

        $this->line('Новых связей clinic_nurses: ' . $nursesToCreate->count());
        $this->line('Новых профилей laboratory_staff: ' . $profilesToCreate->count());
        $this->line('Новых laboratory_staff_memberships: 0 — конкретная лаборатория пока не определена.');
        $this->line('users.laboratory_clinic_id не изменяется.');

        if (!$execute) {
            $this->comment('Dry-run завершён. База данных не изменялась.');
            $this->comment('Для выполнения после backup используйте --execute --confirm=BACKFILL-STAFF-RELATIONS --backup-confirmed.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($nursesToCreate, $profilesToCreate): void {
            Role::findOrCreate('nurses', 'web');

            // Роль добавляется существующим профилям без удаления других ролей.
            foreach (DB::table('nurses')->orderBy('id')->get(['user_id']) as $nurseAccount) {
                $nurseUser = User::query()->find($nurseAccount->user_id);
                if ($nurseUser) {
                    $nurseUser->assignRole('nurses');
                }
            }

            foreach ($nursesToCreate as $row) {
                $hasPrimary = DB::table('clinic_nurses')
                    ->where('nurse_id', $row['nurse_id'])
                    ->where('status', 'active')
                    ->where('is_primary', true)
                    ->exists();

                DB::table('clinic_nurses')->insert([
                    'clinic_id' => $row['clinic_id'],
                    'nurse_id' => $row['nurse_id'],
                    'status' => 'active',
                    'is_primary' => !$hasPrimary,
                    'position_title' => $row['profession'],
                    'employment_type' => null,
                    'started_at' => $row['created_at'] ? date('Y-m-d', strtotime((string) $row['created_at'])) : null,
                    'ended_at' => null,
                    'created_by_user_id' => null,
                    'accepted_at' => null,
                    'source' => 'legacy',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($profilesToCreate as $row) {
                DB::table('laboratory_staff')->insert([
                    'user_id' => $row['user_id'],
                    'name' => null,
                    'surname' => null,
                    'patronym' => null,
                    'birth_at' => null,
                    'phone' => null,
                    'profession' => null,
                    'education' => null,
                    'snils' => null,
                    'registration_status' => 'legacy_incomplete',
                    'registration_submitted_at' => null,
                    'registration_reviewed_at' => null,
                    'registration_reviewed_by_user_id' => null,
                    'registration_rejection_reason' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }, 3);

        $this->info('Перенос завершён.');
        $this->warn('Профили legacy-лаборантов созданы без выдуманных данных; членства ожидают сопоставления с конкретными лабораториями.');

        return self::SUCCESS;
    }
}
