<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_airports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('airport_id')->constrained('airports')->cascadeOnDelete();
            $table->foreignId('owner_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->unsignedTinyInteger('runway_level')->default(1);
            $table->unsignedTinyInteger('passenger_terminal_level')->default(1);
            $table->unsignedTinyInteger('cargo_terminal_level')->default(1);
            $table->unsignedTinyInteger('transit_hub_level')->default(1);
            $table->unsignedSmallInteger('used_slots')->default(0);
            $table->unsignedSmallInteger('max_slots')->default(4);
            $table->unsignedSmallInteger('default_landing_fee_per_ton')->default(12);
            $table->decimal('default_revenue_share_pct', 5, 2)->default(12.00);
            $table->unsignedSmallInteger('default_transit_fee_per_pax')->default(25);
            $table->unsignedBigInteger('total_upgrade_invested')->default(0);
            $table->decimal('event_pax_multiplier', 5, 2)->default(1.00);
            $table->decimal('event_cargo_multiplier', 5, 2)->default(1.00);
            $table->timestamp('event_boost_until')->nullable();
            $table->timestamp('storm_until')->nullable();
            $table->timestamps();

            $table->unique(['game_match_id', 'airport_id']);
            $table->index(['game_match_id', 'owner_airline_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_airports');
    }
};
