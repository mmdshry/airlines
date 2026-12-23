<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airlines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('iata_code', 4);
            $table->string('icao_code', 5);
            $table->string('callsign');
            $table->string('logo')->nullable();
            $table->unsignedBigInteger('alliance_id')->nullable()->index();
            $table->decimal('reputation', 5, 2)->default(75.00);
            $table->decimal('diplomatic_score', 5, 2)->default(80.00);
            $table->unsignedBigInteger('loan_balance')->default(0);
            $table->bigInteger('net_worth_cached')->default(0)->index();
            $table->unsignedSmallInteger('rank_cached')->default(1);
            $table->boolean('is_bankrupt_grace')->default(false);
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamps();

            $table->unique(['game_match_id', 'user_id']);
            $table->index(['game_match_id', 'net_worth_cached']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airlines');
    }
};
