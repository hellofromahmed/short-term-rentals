<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->timestamp('conflicts_emailed_at')->nullable();
            $table->timestamp('checks_paused_at')->nullable();
            $table->timestamp('checks_paused_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn(['conflicts_emailed_at', 'checks_paused_at', 'checks_paused_notified_at']);
        });
    }
};
