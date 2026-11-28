<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') throw new RuntimeException('Миграция рассчитана на PostgreSQL.');
        DB::statement('ALTER TABLE users ALTER COLUMN email_verified_at DROP NOT NULL');
        // Существующие значения не изменяются. Новая регистрация явно записывает NULL.
    }
    public function down(): void
    {
        throw new RuntimeException('Автоматический откат запрещён: могут существовать неподтверждённые аккаунты.');
    }
};
