<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Service codes can be up to 5 characters; transition rules stored only 3. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_transition_rules') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE service_transition_rules ALTER COLUMN from_service_code TYPE varchar(5)');
            DB::statement('ALTER TABLE service_transition_rules ALTER COLUMN to_service_code TYPE varchar(5)');
        }
    }

    public function down(): void
    {
    }
};
