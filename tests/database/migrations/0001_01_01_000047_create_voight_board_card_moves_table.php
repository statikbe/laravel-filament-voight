<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voight_board_card_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('board_id')->constrained('voight_boards')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('voight_projects')->cascadeOnDelete();
            $table->string('from_column');
            $table->string('to_column');
            $table->boolean('is_automatic')->default(false);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('audit_run_id')->nullable()->constrained('voight_audit_runs')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voight_board_card_moves');
    }
};
