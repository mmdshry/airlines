<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('airplanes', function (Blueprint $table): void {
            $table->decimal('oew_tons', 7, 2)->default(40.00)->after('mtow_tons');
            $table->decimal('mlw_tons', 7, 2)->default(60.00)->after('oew_tons');
            $table->unsignedInteger('max_payload_kg')->default(18000)->after('mlw_tons');
            $table->unsignedInteger('max_fuel_kg')->default(20000)->after('max_payload_kg');
            $table->unsignedSmallInteger('max_exit_seats')->default(0)->after('base_seats');
            $table->unsignedSmallInteger('takeoff_runway_m')->default(2000)->after('min_runway_level');
            $table->unsignedSmallInteger('landing_runway_m')->default(1500)->after('takeoff_runway_m');
            $table->unsignedSmallInteger('v_rotate_kts')->default(145)->after('landing_runway_m');
            $table->unsignedSmallInteger('v_ref_kts')->default(135)->after('v_rotate_kts');
            $table->unsignedSmallInteger('climb_fpm')->default(2200)->after('v_ref_kts');
            $table->unsignedSmallInteger('descent_fpm')->default(1800)->after('climb_fpm');
            $table->decimal('cruise_mach', 4, 3)->default(0.785)->after('descent_fpm');
            $table->unsignedTinyInteger('max_bank_deg')->default(25)->after('cruise_mach');
            $table->unsignedTinyInteger('crew_pilots')->default(2)->after('max_bank_deg');
            $table->unsignedTinyInteger('crew_cabin')->default(4)->after('crew_pilots');
            $table->unsignedInteger('crew_cost_per_hour')->default(1050)->after('crew_cabin');
            $table->unsignedSmallInteger('check_a_interval_fh')->default(500)->after('maintenance_cost_per_hour');
            $table->unsignedSmallInteger('check_c_interval_fh')->default(6000)->after('check_a_interval_fh');
            $table->boolean('is_p2f_convertible')->default(false)->after('is_used_market_only');
            $table->unsignedInteger('p2f_cargo_capacity_kg')->default(0)->after('is_p2f_convertible');
            $table->unsignedBigInteger('p2f_conversion_cost')->default(0)->after('p2f_cargo_capacity_kg');
            $table->unsignedSmallInteger('p2f_conversion_game_hours')->default(0)->after('p2f_conversion_cost');
        });

        Schema::table('airports', function (Blueprint $table): void {
            $table->smallInteger('elevation_ft')->default(0)->after('longitude');
            $table->unsignedSmallInteger('runway_length_m')->default(3800)->after('elevation_ft');
            $table->string('ils_category', 16)->default('CAT_II')->after('runway_length_m');
            $table->decimal('demand_weight', 4, 2)->default(1.00)->after('ils_category');
            $table->string('hemisphere', 8)->default('north')->after('demand_weight');
        });

        Schema::table('match_airports', function (Blueprint $table): void {
            $table->unsignedTinyInteger('ils_level')->default(1)->after('runway_level');
            $table->unsignedTinyInteger('mro_level')->default(1)->after('transit_hub_level');
            $table->unsignedSmallInteger('pax_terminal_fee')->default(28)->after('default_landing_fee_per_ton');
            $table->unsignedSmallInteger('cargo_handling_fee')->default(95)->after('pax_terminal_fee');
            $table->unsignedSmallInteger('pax_slots')->default(4)->after('max_slots');
            $table->unsignedSmallInteger('cargo_slots')->default(2)->after('pax_slots');
            $table->unsignedSmallInteger('used_pax_slots')->default(0)->after('used_slots');
            $table->unsignedSmallInteger('used_cargo_slots')->default(0)->after('used_pax_slots');
            $table->string('active_runway_id', 8)->nullable()->after('runway_level');
        });

        Schema::table('game_matches', function (Blueprint $table): void {
            $table->decimal('speed_multiplier', 8, 4)->default(1.0000)->change();
        });
    }

    public function down(): void
    {
        Schema::table('game_matches', function (Blueprint $table): void {
            $table->unsignedTinyInteger('speed_multiplier')->default(1)->change();
        });

        Schema::table('match_airports', function (Blueprint $table): void {
            $table->dropColumn([
                'ils_level',
                'mro_level',
                'pax_terminal_fee',
                'cargo_handling_fee',
                'pax_slots',
                'cargo_slots',
                'used_pax_slots',
                'used_cargo_slots',
                'active_runway_id',
            ]);
        });

        Schema::table('airports', function (Blueprint $table): void {
            $table->dropColumn([
                'elevation_ft',
                'runway_length_m',
                'ils_category',
                'demand_weight',
                'hemisphere',
            ]);
        });

        Schema::table('airplanes', function (Blueprint $table): void {
            $table->dropColumn([
                'oew_tons',
                'mlw_tons',
                'max_payload_kg',
                'max_fuel_kg',
                'max_exit_seats',
                'takeoff_runway_m',
                'landing_runway_m',
                'v_rotate_kts',
                'v_ref_kts',
                'climb_fpm',
                'descent_fpm',
                'cruise_mach',
                'max_bank_deg',
                'crew_pilots',
                'crew_cabin',
                'crew_cost_per_hour',
                'check_a_interval_fh',
                'check_c_interval_fh',
                'is_p2f_convertible',
                'p2f_cargo_capacity_kg',
                'p2f_conversion_cost',
                'p2f_conversion_game_hours',
            ]);
        });
    }
};
