<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notams', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('issuer_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('match_airport_id')->constrained('match_airports')->cascadeOnDelete();
            $table->string('notam_code', 32);
            $table->string('reason_code', 40);
            $table->string('reason_fa', 255);
            $table->string('notes', 300)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(15);
            $table->unsignedBigInteger('cost_paid')->default(0);
            $table->unsignedBigInteger('cancel_fee_paid')->default(0);
            $table->json('cost_breakdown')->nullable();
            $table->unsignedSmallInteger('affected_flights_count')->default(0);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('cooldown_ends_at');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['game_match_id', 'is_active', 'ends_at'], 'notams_match_active_idx');
            $table->index(['game_match_id', 'match_airport_id', 'is_active'], 'notams_airport_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notams');
    }
};
