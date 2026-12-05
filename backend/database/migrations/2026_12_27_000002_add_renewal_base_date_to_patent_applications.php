<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renewal fees of a PCT national-phase case count from the international filing date, not from the date the national
 * application was filed. When set, the renewal calendar of an office (config/renewal_calendars.php) counts from this
 * date instead of filing_date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patent_applications', function (Blueprint $table): void {
            $table->date('renewal_base_date')->nullable()->after('filing_date');
        });
    }

    public function down(): void
    {
        Schema::table('patent_applications', function (Blueprint $table): void {
            $table->dropColumn('renewal_base_date');
        });
    }
};
