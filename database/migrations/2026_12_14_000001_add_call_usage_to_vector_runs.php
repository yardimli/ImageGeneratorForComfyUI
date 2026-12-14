<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vector_runs', fn (Blueprint $table) => $table->json('call_usage')->nullable());
    }

    public function down(): void
    {
        Schema::table('vector_runs', fn (Blueprint $table) => $table->dropColumn('call_usage'));
    }
};
