<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vector_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('repair_of')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vector_runs', function (Blueprint $table) {
            $table->dropColumn('repair_of');
        });
    }
};
