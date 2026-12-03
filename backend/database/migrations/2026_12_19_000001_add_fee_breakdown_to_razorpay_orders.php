<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table) {
            // Existing orders predate the checkout fee breakdown. Add nullable first,
            // backfill them from the original charged amount, then enforce the invariant.
            $table->decimal('invoice_amount', 15, 2)->nullable()->after('amount');
            $table->decimal('fee_amount', 15, 2)->default(0)->after('invoice_amount');
        });

        DB::table('razorpay_orders')
            ->whereNull('invoice_amount')
            ->update(['invoice_amount' => DB::raw('amount')]);

        Schema::table('razorpay_orders', function (Blueprint $table) {
            $table->decimal('invoice_amount', 15, 2)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table) {
            $table->dropColumn(['invoice_amount', 'fee_amount']);
        });
    }
};
