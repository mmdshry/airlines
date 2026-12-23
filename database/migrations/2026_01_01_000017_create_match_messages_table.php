<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('sender_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('recipient_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['game_match_id', 'recipient_airline_id', 'created_at'], 'mm_channel_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_messages');
    }
};
