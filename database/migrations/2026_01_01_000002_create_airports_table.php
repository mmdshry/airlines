<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airports', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_fa');
            $table->string('country_fa');
            $table->string('city_fa');
            $table->string('country_code', 4);
            $table->string('iata_code', 4)->unique();
            $table->string('icao_code', 5)->unique();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('default_airline_name');
            $table->string('default_airline_iata', 4);
            $table->string('default_airline_icao', 5);
            $table->string('default_airline_callsign');
            $table->string('default_airline_logo')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airports');
    }
};
