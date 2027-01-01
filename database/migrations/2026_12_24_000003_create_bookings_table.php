<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();
            // VARBINARY on MySQL, so UIDs that differ in case or trailing spaces stay distinct.
            $table->binary('uid', length: 512);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['feed_id', 'uid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
