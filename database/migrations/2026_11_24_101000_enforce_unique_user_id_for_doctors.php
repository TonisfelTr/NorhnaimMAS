<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // User::doctor() is a HasOne relation. Enforce that one user account
        // cannot be attached to multiple doctor profiles.
        $duplicates = DB::select("
            SELECT user_id, COUNT(*) AS profiles_count,
                   ARRAY_AGG(id ORDER BY id) AS doctor_ids
            FROM doctors
            WHERE user_id IS NOT NULL
            GROUP BY user_id
            HAVING COUNT(*) > 1
            ORDER BY user_id
            LIMIT 20
        ");

        if ($duplicates !== []) {
            $details = collect($duplicates)
                ->map(fn ($row) => "user_id={$row->user_id}, doctor_ids={$row->doctor_ids}")
                ->implode('; ');

            throw new RuntimeException(
                'Нельзя установить уникальность doctors.user_id: обнаружены дубли. ' .
                'Сначала разберите профили вручную. ' . $details
            );
        }

        DB::statement("
            CREATE UNIQUE INDEX doctors_user_id_unique
            ON doctors (user_id)
            WHERE user_id IS NOT NULL
        ");

        DB::statement("
            COMMENT ON COLUMN doctors.user_id IS
            'Единственная учётная запись пользователя NorhnaimMAS, связанная с этим профессиональным профилем врача. Один пользователь может иметь не более одного профиля врача.'
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS doctors_user_id_unique');
        }
    }
};
