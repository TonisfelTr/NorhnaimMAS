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
        Schema::create('laboratory_staff_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('laboratory_staff_id')->constrained('laboratory_staff')->cascadeOnDelete();
            $table->string('kind', 48);
            $table->string('title', 255);
            $table->string('series', 100)->nullable();
            $table->string('number', 160)->nullable();
            $table->date('issued_at')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('issuer', 500)->nullable();
            $table->string('speciality', 255)->nullable();
            $table->string('registry_number', 255)->nullable();
            $table->string('verification_status', 32)->default('pending');
            $table->string('verification_source', 32)->nullable();
            $table->text('verification_message')->nullable();
            $table->jsonb('verification_payload')->nullable();
            $table->timestampTz('verification_requested_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestamps();
            $table->index(['laboratory_staff_id', 'kind'], 'lab_staff_credentials_kind_idx');
            $table->index(['laboratory_staff_id', 'verification_status'], 'lab_staff_credentials_verify_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE laboratory_staff_credentials ADD CONSTRAINT lab_staff_credentials_status_chk CHECK (verification_status IN ('pending', 'verified', 'not_found', 'mismatch', 'manual_review', 'unavailable'))");
            DB::statement("COMMENT ON TABLE laboratory_staff_credentials IS 'Документы об образовании и квалификации сотрудников лабораторий.'");
            DB::statement("COMMENT ON COLUMN laboratory_staff_credentials.verification_status IS 'Статус проверки документа; наличие файла не подтверждает квалификацию.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratory_staff_credentials');
    }
};
