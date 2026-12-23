<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flight_schedules', function (Blueprint $table): void {
            $table->unsignedTinyInteger('fuel_reserve_pct')->default(25)->after('express_cargo_rate_per_kg');
        });

        Schema::table('flights', function (Blueprint $table): void {
            $table->string('flight_phase', 24)->default('onboarding')->after('status');
            $table->unsignedInteger('assigned_cruise_alt_ft')->nullable()->after('flight_phase');
            $table->smallInteger('tcas_altitude_offset_ft')->default(0)->after('assigned_cruise_alt_ft');
            $table->timestamp('tcas_alert_until')->nullable()->after('tcas_altitude_offset_ft');
            $table->unsignedBigInteger('tcas_conflict_flight_id')->nullable()->after('tcas_alert_until');

            $table->unsignedInteger('fuel_loaded_kg')->default(0)->after('fuel_cost');
            $table->unsignedTinyInteger('fuel_reserve_pct')->default(25)->after('fuel_loaded_kg');
            $table->decimal('fuel_burn_rate_kg_per_km', 6, 2)->default(0)->after('fuel_reserve_pct');
            $table->unsignedInteger('fuel_extra_burned_kg')->default(0)->after('fuel_burn_rate_kg_per_km');

            $table->string('squawk_code', 8)->nullable()->after('flight_number');
            $table->unsignedTinyInteger('gate_index')->default(0)->after('squawk_code');
            $table->string('last_fir_iata', 8)->nullable()->after('gate_index');

            $table->timestamp('taxi_out_at')->nullable()->after('departed_at');
            $table->timestamp('airborne_at')->nullable()->after('taxi_out_at');
            $table->timestamp('touchdown_at')->nullable()->after('landed_at');
            $table->timestamp('arrived_gate_at')->nullable()->after('touchdown_at');

            $table->string('crash_reason', 64)->nullable()->after('return_reason_fa');
            $table->string('crash_reason_fa', 255)->nullable()->after('crash_reason');
            $table->decimal('crash_lat', 9, 6)->nullable()->after('crash_reason_fa');
            $table->decimal('crash_lng', 9, 6)->nullable()->after('crash_lat');
            $table->timestamp('crashed_at')->nullable()->after('crash_lng');
        });
    }

    public function down(): void
    {
        Schema::table('flight_schedules', function (Blueprint $table): void {
            $table->dropColumn('fuel_reserve_pct');
        });

        Schema::table('flights', function (Blueprint $table): void {
            $table->dropColumn([
                'flight_phase',
                'assigned_cruise_alt_ft',
                'tcas_altitude_offset_ft',
                'tcas_alert_until',
                'tcas_conflict_flight_id',
                'fuel_loaded_kg',
                'fuel_reserve_pct',
                'fuel_burn_rate_kg_per_km',
                'fuel_extra_burned_kg',
                'squawk_code',
                'gate_index',
                'last_fir_iata',
                'taxi_out_at',
                'airborne_at',
                'touchdown_at',
                'arrived_gate_at',
                'crash_reason',
                'crash_reason_fa',
                'crash_lat',
                'crash_lng',
                'crashed_at',
            ]);
        });
    }
};
