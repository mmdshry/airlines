<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sanctions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('imposer_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('target_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('penalty_paid')->default(0);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['game_match_id', 'imposer_airline_id', 'target_airline_id', 'is_active'], 'sanc_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sanctions');
    }
};
