<?php

use App\Support\UsdFormBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The InvoiceTrakUSD form fields as real columns, then a one-time fill of rows imported before they existed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patent_invoices_in', function (Blueprint $table) {
            $table->foreignId('entered_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('client_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('circle', 1)->nullable();
            $table->string('payment_terms', 120)->nullable();
            $table->unsignedSmallInteger('payment_days')->nullable();
            $table->string('service_code_2', 20)->nullable();
            $table->string('service_code_3', 20)->nullable();
        });

        UsdFormBackfill::run();
    }

    public function down(): void
    {
        Schema::table('patent_invoices_in', function (Blueprint $table) {
            $table->dropConstrainedForeignId('entered_by_id');
            $table->dropConstrainedForeignId('client_manager_id');
            $table->dropColumn(['circle', 'payment_terms', 'payment_days', 'service_code_2', 'service_code_3']);
        });
    }
};
