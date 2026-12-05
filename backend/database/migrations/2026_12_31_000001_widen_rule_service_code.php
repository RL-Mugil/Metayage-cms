<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Service codes can be up to 5 characters (TMRN, TMOR, TMINF …); deadline rules stored only 3. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deadline_rule_definitions') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE deadline_rule_definitions ALTER COLUMN service_code TYPE varchar(5)');
        }
    }

    public function down(): void
    {
    }
};
