<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('source', 32)->default('invoice');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'revoked_at']);
            $table->index(['subscription_id', 'revoked_at']);
            $table->index(['starts_at', 'ends_at']);
        });

        // Invariant 1: one settled invoice creates at most one entitlement
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS subscription_entitlements_invoice_unique ' .
            'ON subscription_entitlements (invoice_id) ' .
            'WHERE invoice_id IS NOT NULL'
        );

        // Invariant 2: one active complimentary period per subscription
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS subscription_entitlements_admin_period_unique ' .
            'ON subscription_entitlements (subscription_id, starts_at, ends_at) ' .
            "WHERE source = 'admin' AND revoked_at IS NULL"
        );

        // Invariant 3: one active legacy migration period per subscription
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS subscription_entitlements_legacy_period_unique ' .
            'ON subscription_entitlements (subscription_id, starts_at, ends_at) ' .
            "WHERE source = 'legacy_migration' AND revoked_at IS NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS subscription_entitlements_legacy_period_unique');
        DB::statement('DROP INDEX IF EXISTS subscription_entitlements_admin_period_unique');
        DB::statement('DROP INDEX IF EXISTS subscription_entitlements_invoice_unique');
        Schema::dropIfExists('subscription_entitlements');
    }
};
