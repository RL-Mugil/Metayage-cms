<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The exact bytes of every signed report / payslip file we hand out, as a SHA-256, so the public
        // verify page can tell whether a file someone holds is one we issued (an edited copy will not match).
        Schema::create('issued_document_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('internal_document_signature_id')->constrained('internal_document_signatures')->cascadeOnDelete();
            $table->string('format', 10);
            $table->char('sha256', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['internal_document_signature_id', 'sha256'], 'issued_files_sig_hash_unique');
            $table->index('sha256');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issued_document_files');
    }
};
