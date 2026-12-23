<?php

namespace App\Console\Commands;

use App\Models\Airplane;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SyncNorebboAirplanesCommand extends Command
{
    protected $signature = 'airplanes:sync-norebbo {--download-missing : Download any missing white side-view images from Norebbo}';

    protected $description = 'Sync all ~137 curated Norebbo (pages 1-12) aircraft specs and local side-view images into the airplanes catalog.';

    public function handle(): int
    {
        $specsPath = database_path('data/aircraft_specs.json');
        if (! file_exists($specsPath)) {
            $this->error("Specs catalog not found at {$specsPath}");

            return self::FAILURE;
        }

        $specs = json_decode((string) file_get_contents($specsPath), true, 512, JSON_THROW_ON_ERROR);
        $downloadMissing = (bool) $this->option('download-missing');

        $synced = 0;
        $downloaded = 0;

        foreach ($specs as $item) {
            if ($downloadMissing && ! empty($item['norebbo_image_url'])) {
                $localPath = public_path($item['image']);
                if (! file_exists($localPath) || filesize($localPath) < 1000) {
                    @mkdir(dirname($localPath), 0777, true);
                    $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0'])
                        ->timeout(20)
                        ->get($item['norebbo_image_url']);
                    if ($response->successful() && strlen($response->body()) > 1000) {
                        file_put_contents($localPath, $response->body());
                        $downloaded++;
                    }
                }
            }

            Airplane::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'manufacturer' => $item['manufacturer'],
                    'category' => $item['category'],
                    'era' => $item['era'],
                    'icon_class' => $item['icon_class'],
                    'range_km' => $item['range_km'],
                    'speed_kmh' => $item['speed_kmh'],
                    'cruise_altitude_ft' => $item['cruise_altitude_ft'],
                    'base_seats' => $item['base_seats'],
                    'belly_cargo_kg' => $item['belly_cargo_kg'],
                    'cargo_capacity_kg' => $item['cargo_capacity_kg'],
                    'mtow_tons' => $item['mtow_tons'],
                    'fuel_burn_kg_per_km' => $item['fuel_burn_kg_per_km'],
                    'min_runway_level' => $item['min_runway_level'],
                    'comfort_rating' => $item['comfort_rating'],
                    'purchase_price' => $item['purchase_price'],
                    'maintenance_cost_per_hour' => $item['maintenance_cost_per_hour'],
                    'turnaround_minutes' => $item['turnaround_minutes'],
                    'is_used_market_only' => $item['is_used_market_only'],
                    'image' => $item['image'],
                    'norebbo_image_url' => $item['norebbo_image_url'] ?? null,
                    'norebbo_source_url' => $item['norebbo_source_url'] ?? null,
                ]
            );
            $synced++;
        }

        $this->info("Synced {$synced} Norebbo aircraft models (downloaded {$downloaded} missing images).");

        return self::SUCCESS;
    }
}
