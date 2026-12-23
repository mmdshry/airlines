<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_matches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('invite_code', 12)->unique();
            $table->string('type', 24)->default('private')->index();
            $table->string('status', 24)->default('lobby')->index();
            $table->unsignedTinyInteger('duration_days')->default(4);
            $table->unsignedSmallInteger('time_scale')->default(60);
            $table->unsignedTinyInteger('max_players')->default(14);
            $table->unsignedBigInteger('starting_cash')->default(5000000);
            $table->timestamp('scheduled_start_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('game_clock_minutes')->default(0);
            $table->timestamp('last_tick_at')->nullable();
            $table->string('current_season', 16)->default('spring');
            $table->decimal('global_fuel_index', 5, 3)->default(1.000);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('winner_airline_id')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_matches');
    }
};
