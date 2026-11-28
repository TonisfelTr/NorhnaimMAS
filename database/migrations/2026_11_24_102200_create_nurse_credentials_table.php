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
        Schema::create('nurse_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nurse_id')->constrained('nurses')->cascadeOnDelete();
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
            $table->index(['nurse_id', 'kind'], 'nurse_credentials_nurse_kind_idx');
            $table->index(['nurse_id', 'verification_status'], 'nurse_credentials_nurse_verify_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE nurse_credentials ADD CONSTRAINT nurse_credentials_status_chk CHECK (verification_status IN ('pending', 'verified', 'not_found', 'mismatch', 'manual_review', 'unavailable'))");
            DB::statement("COMMENT ON TABLE nurse_credentials IS 'Профессиональные документы медсестёр и результаты проверки их подлинности.'");
            DB::statement("COMMENT ON COLUMN nurse_credentials.verification_status IS 'Статус проверки документа; загрузка файла сама по себе не подтверждает квалификацию.'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nurse_credentials');
    }
};
