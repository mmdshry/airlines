<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->foreignId('match_airport_id')->nullable()->constrained('match_airports')->nullOnDelete();
            $table->foreignId('flight_id')->nullable()->constrained('flights')->nullOnDelete();
            $table->string('type', 32)->index();
            $table->string('severity', 16)->default('info');
            $table->string('title_fa');
            $table->text('description_fa');
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['game_match_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_events');
    }
};
