<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Enforce database-level uniqueness for confirmed provider transactions:
        // One provider transaction -> at most one confirmed Payment record.
        // Uses partial unique index so null provider_reference values are safe.
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS payments_provider_reference_unique ' .
            'ON payments (provider, provider_reference) ' .
            'WHERE provider_reference IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_provider_reference_unique');
    }
};
