<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voight_board_project', function (Blueprint $table) {
            $table->foreignUlid('board_id')->constrained('voight_boards')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('voight_projects')->cascadeOnDelete();
            $table->string('column');
            $table->unsignedInteger('position');

            $table->primary(['board_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voight_board_project');
    }
};
