<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The "why this patent matters" page a client sees under My IP Assets: one record per invention
        // (shared by every country it is filed in), written by staff and hidden from the client until published.
        Schema::create('invention_showcases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firm_id')->nullable()->constrained('firms')->nullOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('invention_number', 64);          // projects.invention_number, or "_id_{project id}" for legacy rows without one
            $table->string('main_figure_path')->nullable();  // public disk
            $table->text('abstract')->nullable();
            $table->text('applications')->nullable();
            $table->text('advantages')->nullable();
            $table->text('uniqueness')->nullable();
            $table->boolean('published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('ai_drafted_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'invention_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invention_showcases');
    }
};
