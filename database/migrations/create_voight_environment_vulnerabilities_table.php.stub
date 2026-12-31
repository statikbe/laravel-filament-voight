<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voight_environment_vulnerabilities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('environment_id')->constrained('voight_environments')->cascadeOnDelete();
            $table->foreignUlid('vulnerability_id')->constrained('voight_vulnerabilities')->cascadeOnDelete();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('fixed_at')->nullable();
            $table->timestamps();

            $table->unique(['environment_id', 'vulnerability_id'], 'voight_environment_vulnerabilities_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voight_environment_vulnerabilities');
    }
};
