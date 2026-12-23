<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freight_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('origin_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('destination_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->string('order_type', 24);
            $table->string('title_fa');
            $table->unsignedInteger('distance_km');
            $table->unsignedInteger('weight_kg')->default(0);
            $table->unsignedSmallInteger('vip_pax_count')->default(0);
            $table->unsignedBigInteger('base_reward');
            $table->unsignedBigInteger('failure_penalty')->default(0);
            $table->timestamp('deadline_at')->index();
            $table->foreignId('claimed_by_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->unsignedBigInteger('assigned_flight_id')->nullable();
            $table->string('status', 24)->default('open')->index();
            $table->timestamps();

            $table->index(['game_match_id', 'status', 'deadline_at'], 'fo_match_status_deadline_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freight_orders');
    }
};
