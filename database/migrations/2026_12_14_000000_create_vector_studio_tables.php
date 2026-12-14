<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vector_projects', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->timestamps();
        });
        Schema::create('vector_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('vector_projects')->cascadeOnDelete();
            $t->unsignedBigInteger('base_id')->nullable();
            $t->text('prompt');
            $t->string('model');
            $t->string('effort');
            $t->unsignedTinyInteger('budget');
            $t->unsignedTinyInteger('calls')->default(0);
            $t->string('status')->index();
            $t->json('images')->nullable();
            $t->longText('error')->nullable();
            $t->timestamps();
        });
        Schema::create('vector_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('vector_runs')->cascadeOnDelete();
            $t->unsignedTinyInteger('step');
            $t->longText('program')->nullable();
            $t->longText('scene');
            $t->json('files');
            $t->timestamps();
            $t->unique(['run_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vector_versions');
        Schema::dropIfExists('vector_runs');
        Schema::dropIfExists('vector_projects');
    }
};
