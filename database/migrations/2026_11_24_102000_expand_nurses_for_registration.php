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
        if (!Schema::hasTable('nurses')) {
            throw new RuntimeException('Таблица nurses отсутствует.');
        }

        Schema::table('nurses', function (Blueprint $table): void {
            if (!Schema::hasColumn('nurses', 'birth_at')) {
                $table->date('birth_at')->nullable()->comment('Дата рождения медсестры');
            }
            if (!Schema::hasColumn('nurses', 'phone')) {
                $table->string('phone', 50)->nullable()->comment('Телефон медсестры');
            }
            if (!Schema::hasColumn('nurses', 'snils')) {
                $table->string('snils', 32)->nullable()->comment('СНИЛС медсестры');
            }
            if (!Schema::hasColumn('nurses', 'speciality')) {
                $table->string('speciality', 255)->nullable()->comment('Профильная специальность медсестры');
            }
            if (!Schema::hasColumn('nurses', 'education')) {
                $table->text('education')->nullable()->comment('Сведения об образовании');
            }
            if (!Schema::hasColumn('nurses', 'registration_status')) {
                $table->string('registration_status', 32)->default('active');
            }
            if (!Schema::hasColumn('nurses', 'registration_submitted_at')) {
                $table->timestampTz('registration_submitted_at')->nullable();
            }
            if (!Schema::hasColumn('nurses', 'registration_reviewed_at')) {
                $table->timestampTz('registration_reviewed_at')->nullable();
            }
            if (!Schema::hasColumn('nurses', 'registration_reviewed_by_user_id')) {
                $table->unsignedBigInteger('registration_reviewed_by_user_id')->nullable();
            }
            if (!Schema::hasColumn('nurses', 'registration_rejection_reason')) {
                $table->text('registration_rejection_reason')->nullable();
            }
        });

        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Phase 4.1 рассчитана на PostgreSQL.');
        }

        // Регистрация без заранее выбранной клиники.
        DB::statement('ALTER TABLE public.nurses ALTER COLUMN clinic_id DROP NOT NULL');

        $duplicates = DB::select(<<<'SQL'
            SELECT user_id, COUNT(*) AS amount
            FROM public.nurses
            GROUP BY user_id
            HAVING COUNT(*) > 1
        SQL);

        if ($duplicates !== []) {
            throw new RuntimeException(
                'Нельзя установить уникальность nurses.user_id: '
                . json_encode($duplicates, JSON_UNESCAPED_UNICODE)
            );
        }

        $orphans = DB::select(<<<'SQL'
            SELECT n.id, n.user_id
            FROM public.nurses n
            LEFT JOIN public.users u ON u.id = n.user_id
            WHERE u.id IS NULL
        SQL);

        if ($orphans !== []) {
            throw new RuntimeException(
                'В nurses найдены ссылки на отсутствующих users: '
                . json_encode($orphans, JSON_UNESCAPED_UNICODE)
            );
        }

        $orphanClinics = DB::select(<<<'SQL'
            SELECT n.id, n.clinic_id
            FROM public.nurses n
            LEFT JOIN public.clinics c ON c.id = n.clinic_id
            WHERE n.clinic_id IS NOT NULL AND c.id IS NULL
        SQL);

        if ($orphanClinics !== []) {
            throw new RuntimeException(
                'В nurses найдены ссылки на отсутствующие clinics: '
                . json_encode($orphanClinics, JSON_UNESCAPED_UNICODE)
            );
        }

        $this->addForeignKey(
            'nurses_user_id_foreign',
            'FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE RESTRICT'
        );
        $this->addForeignKey(
            'nurses_clinic_id_foreign',
            'FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE SET NULL'
        );
        $this->addForeignKey(
            'nurses_registration_reviewed_by_user_id_foreign',
            'FOREIGN KEY (registration_reviewed_by_user_id) REFERENCES public.users(id) ON DELETE SET NULL'
        );

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS nurses_user_id_unique ON public.nurses (user_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS nurses_registration_status_idx ON public.nurses (registration_status)');
        $this->addCheck(
            'nurses_registration_status_chk',
            "CHECK (registration_status IN ('draft', 'pending_review', 'active', 'rejected', 'suspended', 'legacy_incomplete'))"
        );

        DB::statement("COMMENT ON TABLE public.nurses IS 'Профессиональные профили медсестёр. Место работы хранится в clinic_nurses; clinic_id оставлен для совместимости.'");
        DB::statement("COMMENT ON COLUMN public.nurses.user_id IS 'Единственный аккаунт пользователя, связанный с профилем медсестры.'");
        DB::statement("COMMENT ON COLUMN public.nurses.clinic_id IS 'Legacy-ссылка на основную клинику; новые связи хранятся в clinic_nurses.'");
        DB::statement("COMMENT ON COLUMN public.nurses.registration_status IS 'Статус регистрации и проверки профиля медсестры.'");
    }

    private function addForeignKey(string $name, string $definition): void
    {
        $exists = DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
            ['public.nurses', $name]
        );

        if (!$exists) {
            DB::statement('ALTER TABLE public.nurses ADD CONSTRAINT "' . $name . '" ' . $definition);
        }
    }

    private function addCheck(string $name, string $definition): void
    {
        $exists = DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
            ['public.nurses', $name]
        );

        if (!$exists) {
            DB::statement('ALTER TABLE public.nurses ADD CONSTRAINT "' . $name . '" ' . $definition);
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Откат расширения nurses автоматически запрещён: возможна потеря профилей и документов. '
            . 'Используйте резервную копию после отдельного аудита.'
        );
    }
};
