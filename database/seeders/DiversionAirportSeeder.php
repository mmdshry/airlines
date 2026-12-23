<?php

namespace Database\Seeders;

use App\Models\DiversionAirport;
use Illuminate\Database\Seeder;

class DiversionAirportSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('data/diversion_airports.json');
        $items = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach ($items as $item) {
            DiversionAirport::updateOrCreate(
                ['iata_code' => $item['iata_code']],
                [
                    'icao_code' => $item['icao_code'],
                    'name' => $item['name'],
                    'name_fa' => $item['name_fa'],
                    'city_fa' => $item['city_fa'],
                    'country_fa' => $item['country_fa'],
                    'country_code' => $item['country_code'],
                    'region' => $item['region'] ?? 'global',
                    'latitude' => (float) $item['latitude'],
                    'longitude' => (float) $item['longitude'],
                    'elevation_ft' => (int) $item['elevation_ft'],
                    'runway_id' => $item['runway_id'],
                    'reciprocal_id' => $item['reciprocal_id'],
                    'runway_heading_deg' => (float) $item['runway_heading_deg'],
                    'runway_length_m' => (int) $item['runway_length_m'],
                    'runway_width_m' => (int) ($item['runway_width_m'] ?? 45),
                    'threshold_start_json' => $item['threshold_start'],
                    'threshold_end_json' => $item['threshold_end'],
                    'ils_category' => $item['ils_category'] ?? 'CAT_I',
                    'tower_freq' => $item['tower_freq'] ?? '118.100',
                    'approach_freq' => $item['approach_freq'] ?? '119.700',
                    'ground_freq' => $item['ground_freq'] ?? '121.900',
                    'is_etops_critical' => (bool) ($item['is_etops_critical'] ?? false),
                ]
            );
        }
    }
}
