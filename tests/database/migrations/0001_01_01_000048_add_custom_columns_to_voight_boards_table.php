<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voight_boards', function (Blueprint $table) {
            $table->json('custom_columns')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voight_boards', function (Blueprint $table) {
            $table->dropColumn('custom_columns');
        });
    }
};
