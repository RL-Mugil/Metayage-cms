<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The granted independent claim(s), as plain text, shown collapsed on the client's patent page.
        Schema::table('invention_showcases', function (Blueprint $table) {
            $table->text('claims')->nullable()->after('uniqueness');
        });
    }

    public function down(): void
    {
        Schema::table('invention_showcases', function (Blueprint $table) {
            $table->dropColumn('claims');
        });
    }
};
