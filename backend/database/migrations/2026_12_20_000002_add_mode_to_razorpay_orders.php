<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table) {
            $table->string('mode', 10)->default('test')->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
