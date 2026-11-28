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
        Schema::create('laboratories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->string('name', 255);
            $table->string('code', 64)->nullable();
            $table->string('location', 500)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('status', 24)->default('active');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['clinic_id', 'status'], 'laboratories_clinic_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE laboratories ADD CONSTRAINT laboratories_not_private_practice_chk CHECK (clinic_id <> 0)");
            DB::statement("ALTER TABLE laboratories ADD CONSTRAINT laboratories_status_chk CHECK (status IN ('active', 'suspended', 'archived'))");
            DB::statement("CREATE UNIQUE INDEX laboratories_clinic_code_unique ON laboratories (clinic_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL");
            DB::statement("CREATE UNIQUE INDEX laboratories_clinic_name_unique ON laboratories (clinic_id, LOWER(name)) WHERE deleted_at IS NULL");
            DB::statement("COMMENT ON TABLE laboratories IS 'Лабораторные подразделения. Каждая лаборатория принадлежит ровно одной клинике.'");
            DB::statement("COMMENT ON COLUMN laboratories.clinic_id IS 'Клиника-владелец лаборатории; лаборатория не является самостоятельной медицинской организацией.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratories');
    }
};
