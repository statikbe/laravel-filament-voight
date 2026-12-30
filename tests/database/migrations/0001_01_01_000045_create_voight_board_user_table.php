<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voight_board_user', function (Blueprint $table) {
            $table->foreignUlid('board_id')->constrained('voight_boards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            $table->primary(['board_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voight_board_user');
    }
};
