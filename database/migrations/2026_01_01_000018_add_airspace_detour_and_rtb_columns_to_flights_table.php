<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->unsignedInteger('direct_distance_km')->nullable()->after('distance_km');
            $table->unsignedInteger('detour_distance_km')->default(0)->after('direct_distance_km');
            $table->unsignedBigInteger('detour_fuel_cost')->default(0)->after('fuel_cost');
            $table->unsignedInteger('detour_minutes')->default(0)->after('duration_game_minutes');
            $table->json('waypoints_json')->nullable()->after('detour_distance_km');
            $table->json('avoided_countries_json')->nullable()->after('waypoints_json');
            $table->string('return_reason', 64)->nullable()->after('cancel_reason');
            $table->string('return_reason_fa', 255)->nullable()->after('return_reason');
            $table->timestamp('return_started_at')->nullable()->after('return_reason_fa');
            $table->decimal('return_origin_lat', 9, 6)->nullable()->after('return_started_at');
            $table->decimal('return_origin_lng', 9, 6)->nullable()->after('return_origin_lat');
            $table->unsignedBigInteger('return_fuel_cost')->default(0)->after('detour_fuel_cost');
            $table->unsignedBigInteger('return_refund_cost')->default(0)->after('return_fuel_cost');
        });
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->dropColumn([
                'direct_distance_km',
                'detour_distance_km',
                'detour_fuel_cost',
                'detour_minutes',
                'waypoints_json',
                'avoided_countries_json',
                'return_reason',
                'return_reason_fa',
                'return_started_at',
                'return_origin_lat',
                'return_origin_lng',
                'return_fuel_cost',
                'return_refund_cost',
            ]);
        });
    }
};
