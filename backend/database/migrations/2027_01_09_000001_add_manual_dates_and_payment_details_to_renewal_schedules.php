<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A renewal due date set by hand is locked so the auto-calculation (grant events, the daily calendar
 * sync, "paid through year" re-dating) never overwrites it; `computed_due_date` keeps what the rules
 * give so Unlock can restore it. Payment details are recorded per year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_schedules', function (Blueprint $table) {
            $table->boolean('due_date_locked')->default(false);
            $table->string('due_date_source', 10)->default('computed'); // computed | manual
            $table->date('computed_due_date')->nullable();
            $table->decimal('paid_amount', 14, 2)->nullable();
            $table->string('paid_currency', 3)->nullable();
            $table->decimal('paid_govt_fee', 14, 2)->nullable();
            $table->decimal('paid_professional_fee', 14, 2)->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->text('payment_notes')->nullable();
            $table->foreignId('paid_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('renewal_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by_id');
            $table->dropColumn(['due_date_locked', 'due_date_source', 'computed_due_date', 'paid_amount', 'paid_currency',
                'paid_govt_fee', 'paid_professional_fee', 'payment_reference', 'payment_notes']);
        });
    }
};
