<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('register_payments', function (Blueprint $table) {
            $table->timestampTz('voided_at')->nullable()->after('updated_at');
            $table->foreignId('voided_by_id')->nullable()->after('voided_at')->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable()->after('voided_by_id');
            $table->index(['voided_at']);
        });
    }

    public function down(): void
    {
        Schema::table('register_payments', function (Blueprint $table) {
            $table->dropForeign(['voided_by_id']);
            $table->dropIndex(['voided_at']);
            $table->dropColumn(['voided_at', 'voided_by_id', 'void_reason']);
        });
    }
};
