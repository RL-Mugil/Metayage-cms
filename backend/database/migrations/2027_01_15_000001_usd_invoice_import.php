<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** USD register import: a fingerprint of what the import wrote, so a later import can tell an untouched row from one edited in the portal. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patent_invoices_in', function (Blueprint $table): void {
            $table->string('import_hash', 32)->nullable();
            $table->index(['source', 'invoice_uin']);
        });
    }

    public function down(): void
    {
        Schema::table('patent_invoices_in', function (Blueprint $table): void {
            $table->dropIndex(['source', 'invoice_uin']);
            $table->dropColumn('import_hash');
        });
    }
};
