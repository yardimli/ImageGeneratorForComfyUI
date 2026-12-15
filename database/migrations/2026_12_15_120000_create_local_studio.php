<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_studio_projects', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->timestamps();
        });
        Schema::create('local_studio_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('local_studio_projects')->cascadeOnDelete();
            $t->uuid('request_id')->unique();
            $t->timestamps();
        });
        Schema::create('local_studio_generations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('local_studio_projects')->cascadeOnDelete();
            $t->foreignId('batch_id')->constrained('local_studio_batches')->cascadeOnDelete();
            $t->uuid('request_id')->unique();
            $t->string('remote_id')->nullable();
            $t->string('kind', 16);
            $t->string('status', 24)->index();
            $t->string('engine');
            $t->unsignedInteger('version');
            $t->text('prompt');
            $t->json('parameters');
            $t->json('inputs');
            $t->unsignedBigInteger('seed');
            $t->boolean('cancel_requested')->default(false);
            $t->unsignedInteger('position')->nullable();
            $t->unsignedTinyInteger('progress')->default(0);
            $t->text('error')->nullable();
            $t->timestamps();
        });
        Schema::create('local_studio_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('local_studio_projects')->cascadeOnDelete();
            $t->foreignId('generation_id')->nullable()->unique()->constrained('local_studio_generations')->cascadeOnDelete();
            $t->string('kind', 16);
            $t->string('name');
            $t->string('path');
            $t->string('mime');
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->timestamps();
        });
        Schema::create('local_studio_queue', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        foreach (['queue', 'assets', 'generations', 'batches', 'projects'] as $name) {
            Schema::dropIfExists('local_studio_'.$name);
        }
    }
};
