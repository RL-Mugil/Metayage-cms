<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_invoice_forecast', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patent_invoice_in_id')->unique()->constrained('patent_invoices_in')->cascadeOnDelete();
            $table->foreignId('client_id')->index()->constrained()->cascadeOnDelete();
            $table->decimal('amount_inr', 14, 2);
            $table->date('due_on');
            $table->date('predicted_date');
            $table->date('slow_date');                      // 80% of this client's invoices were paid by this long after invoicing
            $table->decimal('probability_late', 4, 2);      // 0..1
            $table->string('confidence', 8);                // low | medium | high
            $table->string('basis', 12);                    // client | service | firm | promise
            $table->unsignedSmallInteger('sample_size');
            $table->boolean('promise_broken')->default(false);
            $table->decimal('priority', 14, 2);             // amount x probability late: who to chase first
            $table->timestamp('computed_at');
        });

        Schema::create('client_activity_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->date('activity_date');
            $table->unsignedSmallInteger('logins');
            $table->unique(['client_id', 'activity_date']);
        });

        Schema::create('client_health_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('score');
            $table->unsignedTinyInteger('previous_score')->nullable();
            $table->json('components');                     // {payment: 80, responsiveness: null, ...}
            $table->boolean('at_risk')->default(false);
            $table->boolean('growth_opportunity')->default(false);
            $table->json('reasons');
            $table->timestamp('computed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_health_scores');
        Schema::dropIfExists('client_activity_daily');
        Schema::dropIfExists('analytics_invoice_forecast');
    }
};
