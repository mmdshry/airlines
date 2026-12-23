<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('route_contract_id')->nullable()->constrained('route_contracts')->nullOnDelete();
            $table->foreignId('flight_schedule_id')->nullable()->constrained('flight_schedules')->nullOnDelete();
            $table->foreignId('freight_order_id')->nullable()->constrained('freight_orders')->nullOnDelete();
            $table->foreignId('airline_airplane_id')->constrained('airline_airplanes')->cascadeOnDelete();
            $table->foreignId('origin_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('destination_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->string('flight_number', 16);
            $table->string('flight_type', 24)->default('scheduled');
            $table->unsignedInteger('distance_km');
            $table->unsignedInteger('duration_game_minutes');
            $table->decimal('eco_price', 10, 2)->default(0);
            $table->decimal('biz_price', 10, 2)->default(0);
            $table->decimal('vip_price', 10, 2)->default(0);
            $table->decimal('general_cargo_rate', 8, 2)->default(0);
            $table->decimal('express_cargo_rate', 8, 2)->default(0);
            $table->unsignedSmallInteger('booked_eco')->default(0);
            $table->unsignedSmallInteger('booked_biz')->default(0);
            $table->unsignedSmallInteger('booked_vip')->default(0);
            $table->unsignedInteger('booked_general_cargo_kg')->default(0);
            $table->unsignedInteger('booked_express_cargo_kg')->default(0);
            $table->unsignedSmallInteger('transit_pax')->default(0);
            $table->unsignedInteger('transit_cargo_kg')->default(0);
            $table->bigInteger('gross_revenue')->default(0);
            $table->bigInteger('fuel_cost')->default(0);
            $table->bigInteger('landing_fee_cost')->default(0);
            $table->bigInteger('service_fee_cost')->default(0);
            $table->bigInteger('transit_fee_cost')->default(0);
            $table->bigInteger('crew_cost')->default(0);
            $table->bigInteger('net_profit')->default(0);
            $table->boolean('is_revenue_settled')->default(false);
            $table->timestamp('departed_at')->index();
            $table->timestamp('landed_at')->index();
            $table->string('status', 24)->default('scheduled')->index();
            $table->unsignedSmallInteger('delay_minutes')->default(0);
            $table->string('delay_reason')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['game_match_id', 'status', 'departed_at'], 'fl_match_status_dep_idx');
            $table->index(['game_match_id', 'status', 'landed_at'], 'fl_match_status_land_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flights');
    }
};
