<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_demand_pools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('origin_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('destination_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->unsignedInteger('distance_km');
            $table->unsignedInteger('economy_pax')->default(0);
            $table->unsignedInteger('business_pax')->default(0);
            $table->unsignedInteger('vip_pax')->default(0);
            $table->unsignedInteger('general_cargo_kg')->default(0);
            $table->unsignedInteger('express_cargo_kg')->default(0);
            $table->unsignedBigInteger('last_regenerated_game_min')->default(0);
            $table->timestamps();

            $table->unique(['game_match_id', 'origin_match_airport_id', 'destination_match_airport_id'], 'rdp_match_orig_dest_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_demand_pools');
    }
};
