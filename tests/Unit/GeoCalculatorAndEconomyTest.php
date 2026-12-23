<?php

use App\Models\Airplane;
use App\Models\Airport;
use App\Services\GeoCalculator;
use Tests\TestCase;

uses(TestCase::class);

test('geo calculator computes accurate haversine distance, bearing, positive flight duration, and 5-segment reference prices', function () {
    $geo = new GeoCalculator;

    $ika = new Airport(['latitude' => 35.4161, 'longitude' => 51.1522]);
    $dxb = new Airport(['latitude' => 25.2532, 'longitude' => 55.3657]);

    $dist = $geo->distanceKm($ika, $dxb);
    expect($dist)->toBeGreaterThan(1150)->toBeLessThan(1260);

    $bearing = $geo->bearingDegrees($ika, $dxb);
    expect($bearing)->toBeGreaterThan(150)->toBeLessThan(175);

    // Null airplane & zero-speed safety (no division by zero!)
    $durNull = $geo->durationGameMinutes($dist, null);
    expect($durNull)->toBeGreaterThan(90);

    $zeroSpeed = new Airplane(['speed_kmh' => 0]);
    expect($geo->durationGameMinutes($dist, $zeroSpeed))->toBeGreaterThan(0);

    $ref = $geo->referencePrices($dist);
    expect($ref['economy'])->toBeGreaterThan(100)
        ->and($ref['business'])->toBeGreaterThan($ref['economy'] * 2)
        ->and($ref['vip'])->toBeGreaterThan($ref['business'] * 2)
        ->and($ref['express_cargo'])->toBeGreaterThan($ref['general_cargo'] * 2)
        // Real-world air cargo tariffs (~$0.55 + $0.00028/km general, ~$1.35 + $0.00062/km express)
        ->and($ref['general_cargo'])->toBeGreaterThan(0.7)->toBeLessThan(1.4)
        ->and($ref['express_cargo'])->toBeGreaterThan(1.8)->toBeLessThan(3.0);

    // Zero artificial 1.2 kg/km fuel burn floor: Cessna 208 (0.52 kg/km) over 500km burns ~260 kg!
    $c208 = new Airplane([
        'fuel_burn_kg_per_km' => 0.52,
        'speed_kmh' => 340,
        'cruise_altitude_ft' => 9500,
        'mtow_tons' => 4.0,
    ]);
    $burn500 = $geo->estimateFuelBurnKg($c208, 500.0);
    expect($burn500)->toBeGreaterThanOrEqual(240)->toBeLessThanOrEqual(300);

    // Real ICAO Annex 6 fuel requirement components
    $icao = $geo->estimateIcaoFuelRequirementKg($c208, 500.0);
    expect($icao)->toHaveKeys(['trip_kg', 'contingency_kg', 'alternate_kg', 'final_reserve_kg', 'taxi_kg', 'total_required_kg'])
        ->and($icao['total_required_kg'])->toBeGreaterThan($icao['trip_kg']);

    // Eurocontrol / ICAO overflight navigation fee: sqrt(MTOW / 50) * (d / 100) * unit_rate
    $navFee = $geo->calculateOverflightNavFee(70.1, 1200.0);
    expect($navFee)->toBeGreaterThan(800)->toBeLessThan(1200);
});
