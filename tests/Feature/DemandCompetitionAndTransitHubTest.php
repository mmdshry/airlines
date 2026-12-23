<?php

use App\Enums\FlightStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\User;
use App\Services\AirportUpgradeService;
use App\Services\ContractNegotiationService;
use App\Services\DemandAndCompetitionEngine;
use App\Services\FlightOperationsService;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('multi-segment passenger competition allocates eco/biz/vip with zero belly cargo and synthesizes 1-stop hub transit with transit fee paid to hub owner', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $competition = app(DemandAndCompetitionEngine::class);
    $airportSvc = app(AirportUpgradeService::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'رقابت و هاب', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $dxbAp = $match->matchAirports()->where('airport_id', $dxb->id)->firstOrFail();
    $fraAp = $match->matchAirports()->where('airport_id', $fra->id)->firstOrFail();

    // Upgrade DXB passenger terminal & mro_hangar (legacy transit_hub alias -> mro_hangar)
    $airportSvc->upgradeModule($a2->fresh(), $dxbAp, 'passenger_terminal');
    $airportSvc->upgradeModule($a2->fresh(), $dxbAp, 'transit_hub');
    expect($dxbAp->fresh()->passenger_terminal_level)->toBe(2)
        ->and($dxbAp->fresh()->mro_level)->toBe(2)
        ->and($dxbAp->fresh()->transit_hub_level)->toBe(2);

    // Contract IKA -> DXB (owned by A2) and DXB -> FRA (neutral)
    $c1 = $contracts->proposeContract($a1->fresh(), $dxbAp, 100_000, 14, 0.0);
    $c1 = $contracts->accept($a2->fresh(), $c1);

    // Form alliance so A1 (IKA->DXB) and A2 (DXB->FRA) codeshare 1-stop IKA->DXB->FRA!
    $a1->update(['alliance_id' => 99]);
    $a2->update(['alliance_id' => 99]);

    $c2 = $contracts->proposeContract($a2->fresh(), $fraAp, 100_000, 14, 0.0);

    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $p2 = $a2->operatedAirplanes()->with('airplane')->firstOrFail();

    $ref1 = $geo->referencePrices($geo->distanceKm($ika, $dxb));
    $ref2 = $geo->referencePrices($geo->distanceKm($dxb, $fra));

    // Create two boarding PASSENGER flights: IKA -> DXB and DXB -> FRA
    $leg1 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'route_contract_id' => $c1->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'flight_number' => 'IR101',
        'distance_km' => $geo->distanceKm($ika, $dxb),
        'duration_game_minutes' => 110,
        'eco_price' => $ref1['economy'],
        'biz_price' => $ref1['business'],
        'vip_price' => $ref1['vip'],
        'general_cargo_rate' => 0.0,
        'express_cargo_rate' => 0.0,
        'departed_at' => now()->addSeconds(30),
        'landed_at' => now()->addSeconds(140),
        'status' => FlightStatusEnum::BOARDING,
    ]);

    $leg2 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a2->id,
        'route_contract_id' => $c2->id,
        'airline_airplane_id' => $p2->id,
        'origin_match_airport_id' => $dxbAp->id,
        'destination_match_airport_id' => $fraAp->id,
        'flight_number' => 'EK202',
        'distance_km' => $geo->distanceKm($dxb, $fra),
        'duration_game_minutes' => 360,
        'eco_price' => $ref2['economy'],
        'biz_price' => $ref2['business'],
        'vip_price' => $ref2['vip'],
        'general_cargo_rate' => 0.0,
        'express_cargo_rate' => 0.0,
        'departed_at' => now()->addSeconds(90),
        'landed_at' => now()->addSeconds(450),
        'status' => FlightStatusEnum::BOARDING,
    ]);

    $hubBalanceBefore = $a2->fresh()->balanceInt;
    $competition->allocateBoardingFlights($match);

    $leg1->refresh();
    $leg2->refresh();

    // Strict 2-mode separation: passenger aircraft carries passengers + 1-stop transit pax, and ZERO belly cargo!
    expect($leg1->totalPassengers())->toBeGreaterThan(20)
        ->and($leg1->totalCargoKg())->toBe(0)
        ->and($leg1->gross_revenue)->toBeGreaterThan(0)
        ->and($leg1->transit_pax)->toBeGreaterThan(0)
        ->and($leg1->transit_cargo_kg)->toBe(0)
        ->and($a2->fresh()->balanceInt)->toBeGreaterThan($hubBalanceBefore);
});

test('absurd monopoly prices trigger walk-away leaving zero bookings', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $competition = app(DemandAndCompetitionEngine::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست انحصار', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $fraAp = $match->matchAirports()->where('airport_id', $fra->id)->firstOrFail();
    $c = $contracts->proposeContract($a1, $fraAp, 0, 12, 12.0);
    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();

    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'route_contract_id' => $c->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $fraAp->id,
        'flight_number' => 'IR999',
        'distance_km' => $geo->distanceKm($ika, $fra),
        'duration_game_minutes' => 280,
        'eco_price' => 99999,
        'biz_price' => 99999,
        'vip_price' => 99999,
        'general_cargo_rate' => 999,
        'express_cargo_rate' => 999,
        'departed_at' => now()->addSeconds(30),
        'landed_at' => now()->addSeconds(310),
        'status' => FlightStatusEnum::BOARDING,
    ]);

    $competition->allocateBoardingFlights($match);
    expect($flight->fresh()->totalPassengers())->toBe(0)
        ->and($flight->fresh()->totalCargoKg())->toBe(0);
});
