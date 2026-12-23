<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alliances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('leader_airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('tag', 8);
            $table->decimal('codeshare_discount_pct', 5, 2)->default(20.00);
            $table->timestamps();

            $table->unique(['game_match_id', 'tag']);
        });

        Schema::create('alliance_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alliance_id')->constrained('alliances')->cascadeOnDelete();
            $table->foreignId('airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->string('role', 16)->default('member');
            $table->string('status', 16)->default('invited');
            $table->timestamps();

            $table->unique(['alliance_id', 'airline_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alliance_members');
        Schema::dropIfExists('alliances');
    }
};
