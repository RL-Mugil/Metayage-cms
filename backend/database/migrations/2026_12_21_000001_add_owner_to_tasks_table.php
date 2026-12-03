<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who has to do a task: the firm (default, every existing task) or the client. A client sees every task on
 * their cases, but only client-owned ones get action buttons; firm tasks offer "ask us" requests instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('owner', 10)->default('firm')->after('status');
            $table->index('owner');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['owner']);
            $table->dropColumn('owner');
        });
    }
};
