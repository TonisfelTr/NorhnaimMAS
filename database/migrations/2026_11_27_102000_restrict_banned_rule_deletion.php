<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        // Never cascade deletion of a reason into active or historical bans.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE banned
                DROP CONSTRAINT fk_rule_id_in_banned_table,
                ADD CONSTRAINT fk_rule_id_in_banned_table
                FOREIGN KEY (rule_id) REFERENCES rules (id) ON DELETE RESTRICT');
            return;
        }

        Schema::table('banned', function (Blueprint $table): void {
            $table->dropForeign('fk_rule_id_in_banned_table');
        });
        Schema::table('banned', function (Blueprint $table): void {
            $table->foreign('rule_id', 'fk_rule_id_in_banned_table')
                ->references('id')->on('rules')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Rollback restores the legacy schema; do not roll back on a live system
        // while the directory is in use unless that consequence is intended.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE banned
                DROP CONSTRAINT fk_rule_id_in_banned_table,
                ADD CONSTRAINT fk_rule_id_in_banned_table
                FOREIGN KEY (rule_id) REFERENCES rules (id) ON DELETE CASCADE');
            return;
        }

        Schema::table('banned', function (Blueprint $table): void {
            $table->dropForeign('fk_rule_id_in_banned_table');
        });
        Schema::table('banned', function (Blueprint $table): void {
            $table->foreign('rule_id', 'fk_rule_id_in_banned_table')
                ->references('id')->on('rules')->cascadeOnDelete();
        });
    }
};
