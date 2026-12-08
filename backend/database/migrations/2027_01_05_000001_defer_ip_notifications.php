<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_notifications', function (Blueprint $table) {
            // Set while a person's quiet hours hold back the live alert / email copy.
            $table->timestamp('deliver_after')->nullable();
            $table->string('pending_delivery', 16)->nullable(); // alert | email | both
            $table->index(['deliver_after'], 'ip_notifications_deliver_after_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ip_notifications', function (Blueprint $table) {
            $table->dropIndex('ip_notifications_deliver_after_idx');
            $table->dropColumn(['deliver_after', 'pending_delivery']);
        });
    }
};
