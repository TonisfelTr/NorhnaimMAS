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
        Schema::table('clinics', function (Blueprint $table): void {
            // Existing and new clinics use a shared price list by default.
            // Individual doctor price lists must be explicitly enabled by the clinic.
            $table->string('pricelist_mode', 20)->default('common');
        });

        Schema::create('clinic_pricelists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')
                ->constrained('clinics')
                ->restrictOnDelete();
            $table->string('name', 255);
            $table->unsignedInteger('price');
            $table->unsignedInteger('discount_price')->default(0);
            $table->string('group', 120)->nullable();
            $table->timestamps();
            $table->index(['clinic_id', 'group', 'name'], 'clinic_pricelists_scope_name_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE clinics ADD CONSTRAINT clinics_pricelist_mode_check CHECK (pricelist_mode IN ('common', 'individual'))");
            DB::statement("COMMENT ON COLUMN clinics.pricelist_mode IS 'Режим прайс-листа клиники: common — врачи используют единый прайс клиники; individual — клиника разрешает врачам вести личные прайсы.'");
            DB::statement("COMMENT ON TABLE clinic_pricelists IS 'Единый прайс-лист клиники, используемый при clinics.pricelist_mode = common.'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE clinics DROP CONSTRAINT IF EXISTS clinics_pricelist_mode_check');
        }

        Schema::dropIfExists('clinic_pricelists');
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn('pricelist_mode');
        });
    }
};
