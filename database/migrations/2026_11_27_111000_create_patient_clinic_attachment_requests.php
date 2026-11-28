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
        Schema::create('patient_clinic_attachment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            // Only membership metadata, never a copy of the medical chart.
            $table->jsonb('previous_membership')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index(['clinic_id', 'status', 'id'], 'patient_attachment_requests_clinic_status_idx');
            $table->index(['patient_id', 'id'], 'patient_attachment_requests_patient_idx');
        });

        DB::statement("CREATE UNIQUE INDEX patient_attachment_requests_pending_unique
            ON patient_clinic_attachment_requests (patient_id, clinic_id)
            WHERE status = 'pending'");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE patient_clinic_attachment_requests
                ADD CONSTRAINT patient_attachment_requests_clinic_chk CHECK (clinic_id > 0),
                ADD CONSTRAINT patient_attachment_requests_state_chk CHECK (
                    (status = 'pending' AND decided_by_user_id IS NULL AND decided_at IS NULL)
                    OR (status IN ('approved', 'rejected', 'withdrawn')
                        AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
                ),
                ADD CONSTRAINT patient_attachment_requests_actor_chk CHECK (
                    (status = 'pending')
                    OR (status = 'withdrawn' AND decided_by_user_id = requested_by_user_id)
                    OR (status IN ('approved', 'rejected') AND decided_by_user_id <> requested_by_user_id)
                )");
        }
    }

    public function down(): void
    {
        if (DB::table('patient_clinic_attachment_requests')->exists()) {
            throw new \RuntimeException('Откат невозможен: существует история заявок на прикрепление.');
        }
        Schema::dropIfExists('patient_clinic_attachment_requests');
    }
};
