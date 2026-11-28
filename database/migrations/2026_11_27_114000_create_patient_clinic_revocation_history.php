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
        Schema::create('patient_clinic_revocation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('patient_clinic_id')->constrained('patient_clinics')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 24);
            $table->jsonb('previous_membership');
            $table->timestampTz('occurred_at');
            $table->index(['patient_id', 'clinic_id', 'id'], 'patient_clinic_revocation_pair_idx');
        });
        Schema::create('patient_clinic_revoked_visits', function (Blueprint $table): void {
            // Retain the ID even if an old scheduling path physically deletes a visit.
            // This is not a foreign key to the appointment; IDs must not be recycled.
            $table->unsignedBigInteger('registry_record_id')->primary();
            $table->foreignId('revocation_id')->constrained('patient_clinic_revocation_events')->restrictOnDelete();
            $table->index('revocation_id');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE patient_clinic_revocation_events
                ADD CONSTRAINT patient_clinic_revocation_clinic_chk CHECK (clinic_id > 0),
                ADD CONSTRAINT patient_clinic_revocation_action_chk CHECK (action IN ('detached','reattachment_guard'))");
        }
    }

    public function down(): void
    {
        if (DB::table('patient_clinic_revocation_events')->exists() || DB::table('patient_clinic_revoked_visits')->exists()) {
            throw new \RuntimeException('Откат невозможен: существует история отзыва прикреплений.');
        }
        Schema::dropIfExists('patient_clinic_revoked_visits');
        Schema::dropIfExists('patient_clinic_revocation_events');
    }
};
