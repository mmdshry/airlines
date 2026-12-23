<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_weather_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_match_id')->unique()->constrained('game_matches')->cascadeOnDelete();
            $table->json('hub_metars_json')->nullable();
            $table->json('diversion_metars_json')->nullable();
            $table->json('enroute_storms_json')->nullable();
            $table->json('jetstream_json')->nullable();
            $table->timestamp('last_updated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_weather_states');
    }
};
