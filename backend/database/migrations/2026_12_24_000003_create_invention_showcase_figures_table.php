<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extra images for a showcase (beyond its main figure): more drawings, photos, a product shot.
        Schema::create('invention_showcase_figures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firm_id')->nullable()->constrained('firms')->nullOnDelete();
            $table->foreignId('showcase_id')->constrained('invention_showcases')->cascadeOnDelete();
            $table->string('path');                       // public disk
            $table->string('caption', 160)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['showcase_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invention_showcase_figures');
    }
};
