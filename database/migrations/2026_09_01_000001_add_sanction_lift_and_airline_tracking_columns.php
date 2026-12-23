<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            $table->timestamp('lifted_at')->nullable()->after('ends_at');
            $table->unsignedBigInteger('lift_fee_paid')->default(0)->after('penalty_paid');
            $table->json('cost_breakdown')->nullable()->after('lift_fee_paid');
        });

        Schema::table('airlines', function (Blueprint $table) {
            $table->integer('elo_before')->nullable()->after('rank_cached');
            $table->integer('elo_after')->nullable()->after('elo_before');
            $table->integer('elo_delta')->nullable()->after('elo_after');
            $table->timestamp('last_chat_read_at')->nullable()->after('grace_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            $table->dropColumn(['lifted_at', 'lift_fee_paid', 'cost_breakdown']);
        });

        Schema::table('airlines', function (Blueprint $table) {
            $table->dropColumn(['elo_before', 'elo_after', 'elo_delta', 'last_chat_read_at']);
        });
    }
};
