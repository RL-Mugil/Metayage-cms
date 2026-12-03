<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('integrations')->updateOrInsert(['slug' => 'epo_ops'], [
            'name' => 'EPO Open Patent Services', 'description' => 'European Patent Office data: grant and publication dates for EP cases, proposed to staff for approval',
            'category' => 'IP Offices', 'initials' => 'EP', 'color' => 'bg-blue-700',
            'connected' => false, 'last_sync' => null, 'sync_freq' => 'Daily', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Changes found at an external source wait here for a staff member; nothing alters a case until approved.
        Schema::create('external_sync_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firm_id')->nullable()->constrained('firms')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->foreignId('patent_application_id')->nullable()->constrained('patent_applications')->cascadeOnDelete();
            $table->string('source', 32)->default('epo_ops');
            $table->string('kind', 32);                 // event | needs_match
            $table->string('event_type', 64)->nullable(); // granted | published
            $table->date('proposed_date')->nullable();
            $table->date('current_date')->nullable();
            $table->string('reference', 64);            // e.g. EP3523456B1 — with the application and kind, identifies the proposal
            $table->json('payload')->nullable();
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['patent_application_id', 'kind', 'event_type', 'reference'], 'ext_sync_unique');
            $table->index(['status', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_sync_proposals');
        DB::table('integrations')->where('slug', 'epo_ops')->delete();
    }
};
