<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atc_transmissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('flight_id')->constrained('flights')->cascadeOnDelete();
            $table->foreignId('airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('match_airport_id')->nullable()->constrained('match_airports')->nullOnDelete();
            $table->string('phase', 32);
            $table->string('speaker', 24);
            $table->string('station_name', 96);
            $table->string('frequency', 16)->default('118.100');
            $table->string('message_en', 420);
            $table->string('message_fa', 420);
            $table->string('severity', 16)->default('info');
            $table->timestamps();

            $table->index(['flight_id', 'id'], 'atc_flight_seq_idx');
            $table->index(['game_match_id', 'id'], 'atc_match_seq_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atc_transmissions');
    }
};
