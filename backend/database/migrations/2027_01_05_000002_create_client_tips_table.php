<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_tips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('rule', 40);                 // renewals | national_phase | priority | ...
            $table->unsignedSmallInteger('window_days'); // 30 / 90 / 180
            $table->string('dedupe_key', 120)->index();
            $table->string('title');
            $table->text('body');
            $table->json('items')->nullable();           // [{project_id, docket_number, due_date, label}]
            $table->string('status', 16)->default('draft')->index(); // draft | sent | dismissed
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_tips');
    }
};
