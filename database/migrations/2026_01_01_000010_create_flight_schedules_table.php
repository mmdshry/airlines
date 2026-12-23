<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flight_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('route_contract_id')->constrained('route_contracts')->cascadeOnDelete();
            $table->foreignId('airline_airplane_id')->constrained('airline_airplanes')->cascadeOnDelete();
            $table->foreignId('outbound_origin_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('outbound_destination_id')->constrained('match_airports')->cascadeOnDelete();
            $table->decimal('eco_price', 10, 2)->default(0);
            $table->decimal('biz_price', 10, 2)->default(0);
            $table->decimal('vip_price', 10, 2)->default(0);
            $table->decimal('general_cargo_rate_per_kg', 8, 2)->default(0);
            $table->decimal('express_cargo_rate_per_kg', 8, 2)->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->string('next_leg', 16)->default('outbound');
            $table->timestamp('next_departure_at')->nullable()->index();
            $table->timestamps();

            $table->index(['game_match_id', 'is_active', 'next_departure_at'], 'fs_match_active_dep_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flight_schedules');
    }
};
