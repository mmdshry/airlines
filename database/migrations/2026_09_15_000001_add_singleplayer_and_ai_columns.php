<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_bot')->default(false)->index()->after('is_admin');
            $table->unsignedInteger('sp_matches_played')->default(0)->after('matches_won');
            $table->unsignedInteger('sp_matches_won')->default(0)->after('sp_matches_played');
            $table->json('sp_wins_by_difficulty')->nullable()->after('sp_matches_won');
        });

        Schema::table('game_matches', function (Blueprint $table) {
            $table->unsignedInteger('duration_minutes')->nullable()->after('duration_days');
            $table->boolean('is_paused')->default(false)->after('status');
            $table->timestamp('paused_at')->nullable()->after('is_paused');
            $table->unsignedTinyInteger('speed_multiplier')->default(1)->after('time_scale');
            $table->json('ai_config')->nullable()->after('global_fuel_index');
        });

        Schema::table('airlines', function (Blueprint $table) {
            $table->boolean('is_ai')->default(false)->index()->after('user_id');
            $table->string('ai_difficulty', 20)->nullable()->after('is_ai');
            $table->string('ai_persona', 24)->nullable()->after('ai_difficulty');
            $table->json('ai_memory')->nullable()->after('ai_persona');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_bot', 'sp_matches_played', 'sp_matches_won', 'sp_wins_by_difficulty']);
        });

        Schema::table('game_matches', function (Blueprint $table) {
            $table->dropColumn(['duration_minutes', 'is_paused', 'paused_at', 'speed_multiplier', 'ai_config']);
        });

        Schema::table('airlines', function (Blueprint $table) {
            $table->dropColumn(['is_ai', 'ai_difficulty', 'ai_persona', 'ai_memory']);
        });
    }
};
