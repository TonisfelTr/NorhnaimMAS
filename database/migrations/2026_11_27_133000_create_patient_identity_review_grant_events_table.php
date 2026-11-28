<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('patient_identity_review_grant_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subject_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->string('target', 20);
            $table->string('action', 10);
            $table->string('reason_code', 30);
            $table->timestampTz('occurred_at');
            $table->index(['subject_user_id', 'clinic_id', 'target', 'id'], 'pir_grant_scope_idx');
        });
        DB::statement("ALTER TABLE patient_identity_review_grant_events ADD CONSTRAINT pir_grant_target_chk CHECK (target IN ('doctor', 'administration'))");
        DB::statement("ALTER TABLE patient_identity_review_grant_events ADD CONSTRAINT pir_grant_action_chk CHECK (action IN ('grant', 'revoke'))");
        DB::statement("ALTER TABLE patient_identity_review_grant_events ADD CONSTRAINT pir_grant_actor_chk CHECK (actor_user_id <> subject_user_id AND clinic_id > 0)");
        DB::statement("ALTER TABLE patient_identity_review_grant_events ADD CONSTRAINT pir_grant_reason_chk CHECK ((action = 'grant' AND reason_code = 'appointment') OR (action = 'revoke' AND reason_code IN ('withdrawal','staff_changed','security')))");
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_identity_review_grant_events');
    }
};
