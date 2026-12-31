<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voight_board_card_comments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('board_id')->constrained('voight_boards')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('voight_projects')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->nullable();

            $table->index(['board_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voight_board_card_comments');
    }
};
