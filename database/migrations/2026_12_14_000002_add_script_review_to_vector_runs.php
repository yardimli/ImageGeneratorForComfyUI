<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vector_runs', function (Blueprint $table) {
            $table->longText('pending_program')->nullable();
            $table->char('approved_digest', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vector_runs', fn (Blueprint $table) => $table->dropColumn(['pending_program', 'approved_digest']));
    }
};
