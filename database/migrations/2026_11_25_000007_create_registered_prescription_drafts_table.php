<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Separate lifecycle: a draft must never be exposed by legacy issued-recipe queries.
        Schema::create('registered_prescription_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assignment_id')->unique()->constrained('patient_medication_assignments')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('quantity_unit', 80);
            $table->timestampTz('withdrawn_at')->nullable();
            $table->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE registered_prescription_drafts ADD CONSTRAINT registered_rx_draft_quantity_chk CHECK (quantity BETWEEN 1 AND 10000)');
        }
    }
    public function down(): void
    {
        if (DB::table('registered_prescription_drafts')->exists()) {
            throw new RuntimeException('Существуют черновики рецептов. Автоматическое удаление запрещено.');
        }
        Schema::dropIfExists('registered_prescription_drafts');
    }
};
