<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('airline_airplanes', function (Blueprint $table): void {
            $table->string('flight_mode', 16)->default('passenger')->index()->after('cabin_layout');
            $table->string('service_tier', 16)->default('regular')->after('flight_mode');
            $table->unsignedInteger('total_flight_cycles')->default(0)->after('total_flight_hours');
            $table->decimal('fh_since_check_a', 8, 2)->default(0.00)->after('total_flight_cycles');
            $table->decimal('fh_since_check_c', 9, 2)->default(0.00)->after('fh_since_check_a');
            $table->timestamp('p2f_converted_at')->nullable()->after('maintenance_ends_at');
            $table->timestamp('p2f_completes_at')->nullable()->after('p2f_converted_at');
            $table->foreignId('current_diversion_airport_id')
                ->nullable()
                ->after('current_match_airport_id')
                ->constrained('diversion_airports')
                ->nullOnDelete();
        });

        Schema::table('flight_schedules', function (Blueprint $table): void {
            $table->string('flight_mode', 16)->default('passenger')->index()->after('airline_airplane_id');
            $table->string('service_tier', 16)->default('regular')->after('flight_mode');
        });

        Schema::table('freight_orders', function (Blueprint $table): void {
            $table->string('flight_mode', 16)->default('cargo')->index()->after('order_type');
            $table->string('service_tier', 16)->default('cargo')->after('flight_mode');
        });

        Schema::table('route_contracts', function (Blueprint $table): void {
            $table->boolean('passenger_rights')->default(true)->after('is_reciprocal');
            $table->boolean('cargo_rights')->default(false)->after('passenger_rights');
            $table->unsignedSmallInteger('allocated_slots')->default(2)->after('cargo_rights');
            $table->decimal('pax_fee_discount_pct', 5, 2)->default(0.00)->after('revenue_share_pct');
            $table->decimal('cargo_fee_discount_pct', 5, 2)->default(0.00)->after('pax_fee_discount_pct');
            $table->decimal('landing_fee_discount_pct', 5, 2)->default(0.00)->after('cargo_fee_discount_pct');
        });

        Schema::table('flights', function (Blueprint $table): void {
            $table->string('flight_mode', 16)->default('passenger')->index()->after('flight_type');
            $table->string('service_tier', 16)->default('regular')->after('flight_mode');
            $table->bigInteger('passenger_revenue')->default(0)->after('gross_revenue');
            $table->bigInteger('vip_revenue')->default(0)->after('passenger_revenue');
            $table->bigInteger('cargo_revenue')->default(0)->after('vip_revenue');
            $table->bigInteger('pax_terminal_fee_cost')->default(0)->after('landing_fee_cost');
            $table->bigInteger('cargo_handling_fee_cost')->default(0)->after('pax_terminal_fee_cost');
            $table->bigInteger('overflight_nav_fee_cost')->default(0)->after('cargo_handling_fee_cost');
            $table->bigInteger('catering_handling_cost')->default(0)->after('overflight_nav_fee_cost');
            $table->bigInteger('gate_parking_fee_cost')->default(0)->after('catering_handling_cost');
            $table->bigInteger('maintenance_reserve_cost')->default(0)->after('crew_cost');
            $table->bigInteger('insurance_cost')->default(0)->after('maintenance_reserve_cost');
            $table->bigInteger('emergency_diversion_cost')->default(0)->after('insurance_cost');
        });
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->dropColumn([
                'flight_mode',
                'service_tier',
                'passenger_revenue',
                'vip_revenue',
                'cargo_revenue',
                'pax_terminal_fee_cost',
                'cargo_handling_fee_cost',
                'overflight_nav_fee_cost',
                'catering_handling_cost',
                'gate_parking_fee_cost',
                'maintenance_reserve_cost',
                'insurance_cost',
                'emergency_diversion_cost',
            ]);
        });

        Schema::table('route_contracts', function (Blueprint $table): void {
            $table->dropColumn([
                'passenger_rights',
                'cargo_rights',
                'allocated_slots',
                'pax_fee_discount_pct',
                'cargo_fee_discount_pct',
                'landing_fee_discount_pct',
            ]);
        });

        Schema::table('freight_orders', function (Blueprint $table): void {
            $table->dropColumn(['flight_mode', 'service_tier']);
        });

        Schema::table('flight_schedules', function (Blueprint $table): void {
            $table->dropColumn(['flight_mode', 'service_tier']);
        });

        Schema::table('airline_airplanes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('current_diversion_airport_id');
            $table->dropColumn([
                'flight_mode',
                'service_tier',
                'total_flight_cycles',
                'fh_since_check_a',
                'fh_since_check_c',
                'p2f_converted_at',
                'p2f_completes_at',
            ]);
        });
    }
};
