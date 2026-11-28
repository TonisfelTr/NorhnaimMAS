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
        Schema::table('doctors', function (Blueprint $table): void {
            $table->boolean('private_booking_enabled')->default(false);
        });
        Schema::create('private_practice_patients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('source', 24);
            $table->timestampTz('attached_at')->nullable();
            $table->timestampTz('detached_at')->nullable();
            $table->timestamps();
            $table->unique(['patient_id','doctor_id'], 'private_practice_patient_doctor_unique');
            $table->index(['doctor_id','is_active'], 'private_practice_doctor_active_idx');
        });
        // Only explicit, existing private-practice assignments, including inactive ones.
        // Do not infer patient access from patients.doctor_id or appointment history.
        DB::table('patient_clinics')->where('clinic_id',0)->whereNotNull('doctor_id')
            ->orderBy('id')->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('private_practice_patients')->insert([
                        'patient_id'=>$row->patient_id,'doctor_id'=>$row->doctor_id,
                        'is_active'=>$row->is_active,'source'=>'legacy',
                        'attached_at'=>$row->attached_at,'detached_at'=>$row->detached_at,
                        'created_at'=>$row->created_at ?? now(),'updated_at'=>$row->updated_at ?? now(),
                    ]);
                }
            });
        Schema::table('registry_records', function (Blueprint $table): void {
            $table->boolean('private_online_booking')->default(false);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE private_practice_patients ADD CONSTRAINT private_practice_source_chk CHECK (source IN ('legacy','self_booking'))");
            DB::statement("COMMENT ON TABLE private_practice_patients IS 'Явные прикрепления к отдельным частнопрактикующим врачам, не предоставляющие доступ к общей медицинской карте.'");
        }
    }

    public function down(): void
    {
        // Never discard self-booking data, including soft-deleted appointments.
        if (DB::table('registry_records')->where('private_online_booking',true)->exists()
            || DB::table('private_practice_patients')->where('source','self_booking')->exists()
            || DB::table('doctors')->where('private_booking_enabled',true)->exists()) {
            throw new \RuntimeException('Откат невозможен: существуют данные частной онлайн-записи.');
        }
        Schema::table('registry_records', fn (Blueprint $table) => $table->dropColumn('private_online_booking'));
        Schema::dropIfExists('private_practice_patients');
        Schema::table('doctors', fn (Blueprint $table) => $table->dropColumn('private_booking_enabled'));
    }
};
