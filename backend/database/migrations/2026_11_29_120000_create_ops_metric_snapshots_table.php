<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_metric_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('captured_at')->index();
            $table->unsignedInteger('memory_total_mb')->nullable();
            $table->unsignedInteger('memory_available_mb')->nullable();
            $table->unsignedSmallInteger('memory_used_percent')->nullable();
            $table->unsignedInteger('swap_total_mb')->nullable();
            $table->unsignedInteger('swap_free_mb')->nullable();
            $table->unsignedInteger('swap_used_percent')->nullable();
            $table->decimal('load_1', 8, 2)->nullable();
            $table->decimal('load_5', 8, 2)->nullable();
            $table->decimal('load_15', 8, 2)->nullable();
            $table->unsignedBigInteger('disk_total_bytes')->nullable();
            $table->unsignedBigInteger('disk_free_bytes')->nullable();
            $table->unsignedSmallInteger('disk_used_percent')->nullable();
            $table->boolean('health_ok')->default(true);
            $table->json('attention')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_metric_snapshots');
    }
};
