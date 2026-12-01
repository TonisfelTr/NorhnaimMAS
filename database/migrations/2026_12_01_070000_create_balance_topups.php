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
        if (DB::getDriverName() !== 'pgsql') throw new RuntimeException('This financial migration requires PostgreSQL.');
        // Existing floating amounts are rounded to the nearest kopeck once. No account is reset.
        // PostgreSQL transactional DDL rolls the entire migration back on any error.
        foreach ([['users', 'balance'], ['balance_transactions', 'old_balance'], ['balance_transactions', 'new_balance']] as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE numeric(16,2) USING round({$column}::numeric, 2)");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT nh_{$table}_{$column}_finite CHECK ({$column} IS NOT NULL AND {$column} BETWEEN -99999999999999.99 AND 99999999999999.99)");
        }
        Schema::table('medical_organizations', function (Blueprint $table): void {
            $table->decimal('balance_rub', 16, 2)->default(0);
        });
        Schema::create('balance_topups', function (Blueprint $table): void {
            $table->uuid('id')->primary(); // Local request and provider idempotency key.
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('medical_organization_id')->nullable()->constrained('medical_organizations')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->string('shop_id', 64);
            $table->boolean('is_test');
            $table->uuid('provider_payment_id')->nullable()->unique();
            $table->string('status', 32)->default('created');
            $table->jsonb('checkout_payload')->nullable();
            $table->text('checkout_url')->nullable();
            $table->timestampTz('credited_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->index(['medical_organization_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE balance_topups ADD CONSTRAINT nh_topup_amount_chk CHECK (amount_minor BETWEEN 10000 AND 10000000 AND refunded_minor BETWEEN 0 AND amount_minor)");
        DB::statement("ALTER TABLE balance_topups ADD CONSTRAINT nh_topup_status_chk CHECK (status IN ('created','pending','waiting_for_capture','succeeded','canceled') AND (status = 'succeeded') = (credited_at IS NOT NULL) AND (credited_at IS NULL OR provider_payment_id IS NOT NULL))");
        Schema::create('balance_topup_refunds', function (Blueprint $table): void {
            $table->uuid('provider_refund_id')->primary();
            $table->uuid('balance_topup_id');
            $table->foreign('balance_topup_id')->references('id')->on('balance_topups')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();
        });
        DB::statement('ALTER TABLE balance_topup_refunds ADD CONSTRAINT nh_refund_amount_chk CHECK (amount_minor > 0)');
        Schema::table('balance_transactions', function (Blueprint $table): void {
            $table->string('billing_event_key', 80)->nullable()->unique();
            $table->uuid('balance_topup_id')->nullable();
            $table->foreign('balance_topup_id')->references('id')->on('balance_topups')->restrictOnDelete();
        });
        Schema::create('organization_balance_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_organization_id')->constrained('medical_organizations')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('balance_topup_id');
            $table->foreign('balance_topup_id')->references('id')->on('balance_topups')->restrictOnDelete();
            $table->string('billing_event_key', 80)->unique();
            $table->string('reason');
            $table->decimal('old_balance', 16, 2);
            $table->decimal('new_balance', 16, 2);
            $table->timestamps();
            $table->index(['medical_organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('balance_topups')->exists() || DB::table('organization_balance_transactions')->exists()) {
            throw new RuntimeException('Financial history exists; automatic destructive rollback is forbidden. Restore a reviewed backup or use a forward migration.');
        }
        Schema::dropIfExists('organization_balance_transactions');
        Schema::table('balance_transactions', function (Blueprint $table): void {
            $table->dropForeign(['balance_topup_id']);
            $table->dropUnique(['billing_event_key']);
            $table->dropColumn(['billing_event_key','balance_topup_id']);
        });
        Schema::dropIfExists('balance_topup_refunds');
        Schema::dropIfExists('balance_topups');
        Schema::table('medical_organizations', fn (Blueprint $table) => $table->dropColumn('balance_rub'));
        // Keep exact decimal money rather than reintroducing binary float precision loss.
        foreach ([['users', 'balance'], ['balance_transactions', 'old_balance'], ['balance_transactions', 'new_balance']] as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT nh_{$table}_{$column}_finite");
        }
    }
};
