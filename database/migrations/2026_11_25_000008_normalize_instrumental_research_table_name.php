<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $legacy = Schema::hasTable('instrumental_research');
        $canonical = Schema::hasTable('instrumental_researches');

        if ($legacy && $canonical) {
            throw new \RuntimeException(
                'Both instrumental research tables exist. '
                . 'Manual reconciliation is required.'
            );
        }

        if ($canonical) {
            return;
        }

        if (!$legacy) {
            throw new \RuntimeException(
                'Instrumental research table not found.'
            );
        }

        Schema::rename(
            'instrumental_research',
            'instrumental_researches'
        );
    }

    public function down(): void
    {
        throw new \RuntimeException(
            'This normalization migration is forward-only. '
            . 'Automatic rollback may break existing installations.'
        );
    }
};
