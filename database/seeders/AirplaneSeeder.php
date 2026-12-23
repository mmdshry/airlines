<?php

namespace Database\Seeders;

use App\Models\Airplane;
use Illuminate\Database\Seeder;

class AirplaneSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('data/aircraft_specs.json');
        $specs = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $validSlugs = [];

        foreach ($specs as $item) {
            $validSlugs[] = $item['slug'];

            Airplane::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'manufacturer' => $item['manufacturer'],
                    'category' => $item['category'],
                    'era' => $item['era'],
                    'icon_class' => $item['icon_class'],
                    'range_km' => (int) $item['range_km'],
                    'speed_kmh' => (int) $item['speed_kmh'],
                    'cruise_altitude_ft' => (int) $item['cruise_altitude_ft'],
                    'base_seats' => (int) $item['base_seats'],
                    'max_exit_seats' => (int) ($item['max_exit_seats'] ?? $item['base_seats']),
                    'belly_cargo_kg' => 0, // Strict 2-mode separation
                    'cargo_capacity_kg' => (int) $item['cargo_capacity_kg'],
                    'oew_tons' => (float) ($item['oew_tons'] ?? 40.0),
                    'mtow_tons' => (int) $item['mtow_tons'],
                    'mlw_tons' => (float) ($item['mlw_tons'] ?? 60.0),
                    'max_payload_kg' => (int) ($item['max_payload_kg'] ?? 18000),
                    'max_fuel_kg' => (int) ($item['max_fuel_kg'] ?? 20000),
                    'fuel_burn_kg_per_km' => (float) $item['fuel_burn_kg_per_km'],
                    'min_runway_level' => (int) $item['min_runway_level'],
                    'takeoff_runway_m' => (int) ($item['takeoff_runway_m'] ?? 2000),
                    'landing_runway_m' => (int) ($item['landing_runway_m'] ?? 1500),
                    'v_rotate_kts' => (int) ($item['v_rotate_kts'] ?? 145),
                    'v_ref_kts' => (int) ($item['v_ref_kts'] ?? 135),
                    'climb_fpm' => (int) ($item['climb_fpm'] ?? 2200),
                    'descent_fpm' => (int) ($item['descent_fpm'] ?? 1800),
                    'cruise_mach' => (float) ($item['cruise_mach'] ?? 0.785),
                    'max_bank_deg' => (int) ($item['max_bank_deg'] ?? 25),
                    'crew_pilots' => (int) ($item['crew_pilots'] ?? 2),
                    'crew_cabin' => (int) ($item['crew_cabin'] ?? 4),
                    'crew_cost_per_hour' => (int) ($item['crew_cost_per_hour'] ?? 1050),
                    'comfort_rating' => (int) $item['comfort_rating'],
                    'purchase_price' => (int) $item['purchase_price'],
                    'maintenance_cost_per_hour' => (int) $item['maintenance_cost_per_hour'],
                    'check_a_interval_fh' => (int) ($item['check_a_interval_fh'] ?? 500),
                    'check_c_interval_fh' => (int) ($item['check_c_interval_fh'] ?? 6000),
                    'turnaround_minutes' => (int) $item['turnaround_minutes'],
                    'is_used_market_only' => (bool) $item['is_used_market_only'],
                    'is_p2f_convertible' => (bool) ($item['is_p2f_convertible'] ?? false),
                    'p2f_cargo_capacity_kg' => (int) ($item['p2f_cargo_capacity_kg'] ?? 0),
                    'p2f_conversion_cost' => (int) ($item['p2f_conversion_cost'] ?? 0),
                    'p2f_conversion_game_hours' => (int) ($item['p2f_conversion_game_hours'] ?? 0),
                    'image' => $item['image'],
                    'norebbo_image_url' => $item['norebbo_image_url'] ?? null,
                    'norebbo_source_url' => $item['norebbo_source_url'] ?? null,
                ]
            );
        }

        // Prune removed unrealistic/military slugs (e.g. airbus-a350-800, boeing-c-17) if re-seeding
        Airplane::whereNotIn('slug', $validSlugs)
            ->whereDoesntHave('airlineAirplanes')
            ->delete();
    }
}
