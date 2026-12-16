<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voight_vulnerabilities', function (Blueprint $table) {
            $table->timestamp('alerted_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('voight_vulnerabilities', function (Blueprint $table) {
            $table->dropIndex(['alerted_at']);
            $table->dropColumn('alerted_at');
        });
    }
};
