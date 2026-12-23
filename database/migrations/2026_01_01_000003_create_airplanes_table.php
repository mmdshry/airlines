<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airplanes', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name')->unique();
            $table->string('manufacturer');
            $table->string('category', 24)->index();
            $table->string('era', 24)->index();
            $table->string('icon_class', 24)->default('narrowbody');
            $table->unsignedInteger('range_km');
            $table->unsignedInteger('speed_kmh');
            $table->unsignedInteger('cruise_altitude_ft')->default(36000);
            $table->unsignedInteger('base_seats')->default(0);
            $table->unsignedInteger('belly_cargo_kg')->default(0);
            $table->unsignedInteger('cargo_capacity_kg')->default(0);
            $table->unsignedInteger('mtow_tons');
            $table->decimal('fuel_burn_kg_per_km', 6, 2);
            $table->unsignedTinyInteger('min_runway_level')->default(1);
            $table->unsignedTinyInteger('comfort_rating')->default(75);
            $table->unsignedBigInteger('purchase_price');
            $table->unsignedInteger('maintenance_cost_per_hour')->default(500);
            $table->unsignedSmallInteger('turnaround_minutes')->default(50);
            $table->boolean('is_used_market_only')->default(false)->index();
            $table->string('image')->nullable();
            $table->string('norebbo_image_url')->nullable();
            $table->string('norebbo_source_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airplanes');
    }
};
