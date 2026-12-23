<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diversion_airports', function (Blueprint $table): void {
            $table->id();
            $table->string('iata_code', 4)->unique();
            $table->string('icao_code', 5)->unique();
            $table->string('name');
            $table->string('name_fa');
            $table->string('city_fa');
            $table->string('country_fa');
            $table->string('country_code', 4)->index();
            $table->string('region', 32)->default('global')->index();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->smallInteger('elevation_ft')->default(0);
            $table->string('runway_id', 8);
            $table->string('reciprocal_id', 8);
            $table->decimal('runway_heading_deg', 5, 1);
            $table->unsignedSmallInteger('runway_length_m');
            $table->unsignedSmallInteger('runway_width_m')->default(45);
            $table->json('threshold_start_json');
            $table->json('threshold_end_json');
            $table->string('ils_category', 16)->default('CAT_I');
            $table->string('tower_freq', 16)->default('118.100');
            $table->string('approach_freq', 16)->default('119.700');
            $table->string('ground_freq', 16)->default('121.900');
            $table->boolean('is_etops_critical')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diversion_airports');
    }
};
