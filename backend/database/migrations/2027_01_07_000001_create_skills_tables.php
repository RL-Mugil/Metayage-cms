<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('category', 16);              // domain | office | service | language
            $table->string('code', 40);
            $table->string('name');
            $table->json('keywords')->nullable();        // domains: words matched in a matter's technology field
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['category', 'code']);
        });

        Schema::create('person_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('contractor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('level');         // 1 aware, 2 working, 3 strong, 4 expert
            $table->string('source', 10);                 // self | manager | derived
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'skill_id']);
            $table->unique(['contractor_id', 'skill_id']);
        });

        Schema::create('person_skill_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('matters');
            $table->decimal('hours', 9, 2)->default(0);
            $table->date('last_worked_on')->nullable();
            $table->timestamp('computed_at');
            $table->unique(['user_id', 'skill_id']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->foreignId('technology_skill_id')->nullable()->constrained('skills')->nullOnDelete();
        });

        \App\Services\Skills\SkillCatalog::sync();
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('technology_skill_id');
        });
        Schema::dropIfExists('person_skill_evidence');
        Schema::dropIfExists('person_skills');
        Schema::dropIfExists('skills');
    }
};
