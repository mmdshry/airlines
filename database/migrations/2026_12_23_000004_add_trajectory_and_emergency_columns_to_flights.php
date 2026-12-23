<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->json('trajectory_json')->nullable()->after('waypoints_json');
            $table->unsignedInteger('route_version')->default(1)->after('trajectory_json');
            $table->json('flown_history_json')->nullable()->after('route_version');
            $table->string('active_runway_dep', 8)->nullable()->after('gate_index');
            $table->string('active_runway_arr', 8)->nullable()->after('active_runway_dep');
            $table->string('assigned_gate_code', 12)->nullable()->after('active_runway_arr');
            $table->smallInteger('wind_component_kts')->default(0)->after('assigned_gate_code');
            $table->smallInteger('live_vs_fpm')->default(0)->after('wind_component_kts');
            $table->unsignedSmallInteger('live_gs_kts')->default(0)->after('live_vs_fpm');
            $table->unsignedSmallInteger('live_ias_kts')->default(0)->after('live_gs_kts');
            $table->decimal('live_mach', 4, 3)->default(0.000)->after('live_ias_kts');
            $table->string('emergency_type', 32)->nullable()->index()->after('flight_phase');
            $table->string('emergency_severity', 16)->nullable()->after('emergency_type');
            $table->timestamp('emergency_started_at')->nullable()->after('emergency_severity');
            $table->timestamp('emergency_deadline_at')->nullable()->after('emergency_started_at');
            $table->foreignId('diverted_from_match_airport_id')
                ->nullable()
                ->after('destination_match_airport_id')
                ->constrained('match_airports')
                ->nullOnDelete();
            $table->foreignId('diverted_to_match_airport_id')
                ->nullable()
                ->after('diverted_from_match_airport_id')
                ->constrained('match_airports')
                ->nullOnDelete();
            $table->foreignId('diverted_to_diversion_airport_id')
                ->nullable()
                ->after('diverted_to_match_airport_id')
                ->constrained('diversion_airports')
                ->nullOnDelete();
            $table->json('holding_fix_json')->nullable()->after('emergency_deadline_at');
            $table->timestamp('holding_until')->nullable()->after('holding_fix_json');
            $table->unsignedInteger('tcas_target_alt_ft')->nullable()->after('tcas_altitude_offset_ft');
            $table->unsignedInteger('cleared_cruise_alt_ft')->nullable()->after('assigned_cruise_alt_ft');
        });
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('diverted_to_diversion_airport_id');
            $table->dropConstrainedForeignId('diverted_to_match_airport_id');
            $table->dropConstrainedForeignId('diverted_from_match_airport_id');
            $table->dropColumn([
                'trajectory_json',
                'route_version',
                'flown_history_json',
                'active_runway_dep',
                'active_runway_arr',
                'assigned_gate_code',
                'wind_component_kts',
                'live_vs_fpm',
                'live_gs_kts',
                'live_ias_kts',
                'live_mach',
                'emergency_type',
                'emergency_severity',
                'emergency_started_at',
                'emergency_deadline_at',
                'holding_fix_json',
                'holding_until',
                'tcas_target_alt_ft',
                'cleared_cruise_alt_ft',
            ]);
        });
    }
};
