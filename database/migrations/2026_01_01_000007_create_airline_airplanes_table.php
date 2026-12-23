<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airline_airplanes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('owner_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('operator_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('airplane_id')->constrained('airplanes')->cascadeOnDelete();
            $table->foreignId('current_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->string('callsign', 32);
            $table->string('cabin_layout', 24)->default('balanced');
            $table->unsignedSmallInteger('eco_seats')->default(0);
            $table->unsignedSmallInteger('biz_seats')->default(0);
            $table->unsignedSmallInteger('vip_seats')->default(0);
            $table->unsignedInteger('cargo_capacity_kg')->default(0);
            $table->decimal('condition', 5, 2)->default(100.00);
            $table->decimal('total_flight_hours', 10, 2)->default(0.00);
            $table->unsignedTinyInteger('auto_maintenance_threshold')->default(75);
            $table->string('status', 24)->default('idle')->index();
            $table->timestamp('maintenance_ends_at')->nullable();
            $table->unsignedBigInteger('purchase_value');
            $table->unsignedBigInteger('sale_price')->nullable();
            $table->boolean('is_starter')->default(false);
            $table->timestamps();

            $table->unique(['game_match_id', 'callsign']);
            $table->index(['game_match_id', 'operator_airline_id', 'status']);
            $table->index(['game_match_id', 'owner_airline_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airline_airplanes');
    }
};
