<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compliance_items', function (Blueprint $table) {
            // verified (confirmed at the office), rule (computed from a legal rule), manual (entered by staff), unverified (payment/status never confirmed), invalid (cannot apply to this case; hidden)
            $table->string('verification', 20)->default('manual')->index();
            $table->string('verified_basis', 200)->nullable();
            $table->timestamp('verified_at')->nullable();
        });
        Schema::table('external_sync_proposals', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compliance_items', fn (Blueprint $t) => $t->dropColumn(['verification', 'verified_basis', 'verified_at']));
        Schema::table('external_sync_proposals', fn (Blueprint $t) => $t->dropColumn('notified_at'));
    }
};
