<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->string('code', 24);
            $table->foreignId('proposer_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('target_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->foreignId('origin_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('destination_match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->foreignId('last_actor_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->unsignedTinyInteger('negotiation_round')->default(1);
            $table->unsignedBigInteger('contract_price')->default(0);
            $table->unsignedSmallInteger('landing_fee_per_ton')->default(12);
            $table->decimal('revenue_share_pct', 5, 2)->default(12.00);
            $table->boolean('is_exclusive')->default(false);
            $table->boolean('is_reciprocal')->default(true);
            $table->unsignedSmallInteger('duration_game_days')->default(60);
            $table->string('status', 24)->default('pending')->index();
            $table->text('notes')->nullable();
            $table->timestamp('offer_expires_at')->nullable();
            $table->unsignedBigInteger('starts_at_game_min')->nullable();
            $table->unsignedBigInteger('ends_at_game_min')->nullable();
            $table->timestamps();

            $table->index(['game_match_id', 'status']);
            $table->index(['game_match_id', 'origin_match_airport_id', 'destination_match_airport_id'], 'rc_match_orig_dest_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_contracts');
    }
};
