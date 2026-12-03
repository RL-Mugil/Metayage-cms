<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('razorpay_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patent_invoice_in_id')->constrained('patent_invoices_in')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('razorpay_order_id')->unique();
            $table->string('razorpay_payment_id')->nullable()->unique();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 5)->default('INR');
            $table->string('status', 20)->default('created');
            $table->string('signature')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'patent_invoice_in_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('razorpay_orders'); }
};
