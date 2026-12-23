<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aircraft_leases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('lessor_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->foreignId('lessee_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->foreignId('airline_airplane_id')->constrained('airline_airplanes')->cascadeOnDelete();
            $table->string('lease_type', 16)->default('dry');
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->unsignedBigInteger('hourly_rate');
            $table->unsignedSmallInteger('duration_game_days')->default(30);
            $table->unsignedBigInteger('starts_at_game_min')->nullable();
            $table->unsignedBigInteger('ends_at_game_min')->nullable();
            $table->unsignedBigInteger('last_billed_game_min')->default(0);
            $table->string('status', 24)->default('pending')->index();
            $table->timestamps();

            $table->index(['game_match_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aircraft_leases');
    }
};
