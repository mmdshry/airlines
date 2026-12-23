<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AirplaneCategoryEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FreightOrder;
use App\Models\MatchEvent;
use App\Models\User;
use App\Services\AirportUpgradeService;
use App\Services\ContractNegotiationService;
use App\Services\DemandAndCompetitionEngine;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

function createTwoModeMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['name' => 'ایرلاین تست الف']);
    $u2 = User::factory()->create(['name' => 'ایرلاین تست ب']);

    $match = $lifecycle->createMatch($u1, 'آزمون جداسازی مطلق دو حالت', MatchTypeEnum::PRIVATE, 4, 20);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id, 'پارس ایر');
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id, 'گلف ایر');
    $match = $lifecycle->startMatch($match);

    return [$match->fresh(), $a1->fresh(), $a2->fresh()];
}

test('zero belly cargo exists across all non-cargo aircraft in catalog and effectiveCargoKg returns 0', function (): void {
    $nonCargo = Airplane::where('category', '!=', AirplaneCategoryEnum::CARGO->value)->get();
    expect($nonCargo->count())->toBeGreaterThan(100);

    foreach ($nonCargo as $plane) {
        expect((int) $plane->belly_cargo_kg)->toBe(0, "{$plane->slug} must have 0 belly_cargo_kg")
            ->and($plane->effectiveCargoKg())->toBe(0, "{$plane->slug} effectiveCargoKg() must be 0");
    }

    $cargoModels = Airplane::where('category', AirplaneCategoryEnum::CARGO->value)->get();
    expect($cargoModels->count())->toBeGreaterThan(5);
    foreach ($cargoModels as $cargoPlane) {
        expect((int) $cargoPlane->base_seats)->toBe(0, "{$cargoPlane->slug} cargo plane must have 0 seats")
            ->and($cargoPlane->effectiveCargoKg())->toBeGreaterThan(0);
    }
});

test('passenger schedule strictly zeros cargo rates and allocates 0 cargo, while cargo schedule strictly zeros pax rates and allocates 0 pax', function (): void {
    [$match, $a1, $a2] = createTwoModeMatch();
    $contracts = app(ContractNegotiationService::class);
    $fleet = app(FleetManagementService::class);
    $ops = app(FlightOperationsService::class);
    $competition = app(DemandAndCompetitionEngine::class);
    $geo = app(GeoCalculator::class);

    $dxbAp = $a2->homeAirport;
    $ref = $geo->referencePrices($geo->distanceKm($a1->homeAirport->airport, $dxbAp->airport));

    // Contract with BOTH passenger and cargo rights
    $c = $contracts->proposeContract($a1, $dxbAp, 200_000, 14, 0.0, false, true, 60, null, true, true);
    $c = $contracts->accept($a2, $c);

    // 1. Passenger schedule passed non-zero cargo rates -> MUST zero cargo rates & allocate 0 cargo!
    $paxPlane = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $paxSchedule = $ops->createRecurringSchedule(
        $a1->fresh(),
        $c->fresh(),
        $paxPlane,
        $ref['economy'],
        $ref['business'],
        $ref['vip'],
        3.50, // must be zeroed!
        7.50, // must be zeroed!
    );

    expect($paxSchedule->flight_mode)->toBe(FlightModeEnum::PASSENGER)
        ->and((float) $paxSchedule->general_cargo_rate_per_kg)->toBe(0.0)
        ->and((float) $paxSchedule->express_cargo_rate_per_kg)->toBe(0.0);

    // updateSchedulePricing also enforces opposite-mode zeroing!
    $paxSchedule = $ops->updateSchedulePricing($a1->fresh(), $paxSchedule, $ref['economy'], $ref['business'], $ref['vip'], 5.0, 9.0);
    expect((float) $paxSchedule->general_cargo_rate_per_kg)->toBe(0.0)
        ->and((float) $paxSchedule->express_cargo_rate_per_kg)->toBe(0.0);

    // 2. Buy pure CARGO freighter (B737-400SF) and pass non-zero pax prices -> MUST zero pax prices & allocate 0 pax!
    $cargoModel = Airplane::where('slug', 'boeing-737-400sf')->firstOrFail();
    $cargoPlane = $fleet->buyNewOrClassicFromMarket($a1->fresh(), $cargoModel);
    expect($cargoPlane->flight_mode)->toBe(FlightModeEnum::CARGO)
        ->and($cargoPlane->totalSeats())->toBe(0)
        ->and($cargoPlane->effectiveCargoCapacityKg())->toBeGreaterThan(15_000);

    $cargoSchedule = $ops->createRecurringSchedule(
        $a1->fresh(),
        $c->fresh(),
        $cargoPlane,
        250.0, // must be zeroed!
        650.0, // must be zeroed!
        1400.0, // must be zeroed!
        $ref['general_cargo'],
        $ref['express_cargo'],
    );

    expect($cargoSchedule->flight_mode)->toBe(FlightModeEnum::CARGO)
        ->and((float) $cargoSchedule->eco_price)->toBe(0.0)
        ->and((float) $cargoSchedule->biz_price)->toBe(0.0)
        ->and((float) $cargoSchedule->vip_price)->toBe(0.0)
        ->and((float) $cargoSchedule->general_cargo_rate_per_kg)->toBeGreaterThan(0.0);

    // Spawn both flights & allocate boarding demand
    $paxSchedule->update(['next_departure_at' => now()->subSeconds(5)]);
    $cargoSchedule->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);
    $competition->allocateBoardingFlights($match);

    $paxFlight = Flight::where('flight_schedule_id', $paxSchedule->id)->firstOrFail();
    $cargoFlight = Flight::where('flight_schedule_id', $cargoSchedule->id)->firstOrFail();

    expect($paxFlight->flight_type)->toBe(FlightTypeEnum::SCHEDULED_PASSENGER)
        ->and($paxFlight->flight_mode)->toBe(FlightModeEnum::PASSENGER)
        ->and($paxFlight->totalPassengers())->toBeGreaterThan(20)
        ->and($paxFlight->totalCargoKg())->toBe(0)
        ->and($paxFlight->cargo_revenue)->toBe(0);

    expect($cargoFlight->flight_type)->toBe(FlightTypeEnum::SCHEDULED_CARGO)
        ->and($cargoFlight->flight_mode)->toBe(FlightModeEnum::CARGO)
        ->and($cargoFlight->totalPassengers())->toBe(0)
        ->and($cargoFlight->totalCargoKg())->toBeGreaterThan(1000)
        ->and($cargoFlight->passenger_revenue)->toBe(0)
        ->and($cargoFlight->vip_revenue)->toBe(0);
});

test('strict charter separation blocks widebody pax from cargo charters, blocks regular airliners from VIP charters, and restricts each to pure mode aircraft', function (): void {
    [$match, $a1, $a2] = createTwoModeMatch();
    $contracts = app(ContractNegotiationService::class);
    $fleet = app(FleetManagementService::class);
    $ops = app(FlightOperationsService::class);

    $dxbAp = $a2->homeAirport;
    $a1->deposit(700_000_000, ['category' => 'test_seed']);

    // Contract with BOTH passenger and cargo rights
    $c = $contracts->proposeContract($a1->fresh(), $dxbAp, 100_000, 14, 0.0, false, true, 60, null, true, true);
    $contracts->accept($a2->fresh(), $c);

    // Acquire test aircraft across all classes
    $regularAirliner = $a1->operatedAirplanes()->firstOrFail(); // B737-700 BALANCED
    $a380 = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'airbus-a380-800')->firstOrFail(), CabinLayoutEnum::BALANCED);
    $b777 = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'boeing-777-300er')->firstOrFail(), CabinLayoutEnum::LUXURY);
    $allVip = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'airbus-a320neo')->firstOrFail(), CabinLayoutEnum::ALL_VIP);
    $privateJet = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'gulfstream-g650er')->firstOrFail());
    $cargoJet = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'boeing-777f')->firstOrFail());

    $cargoOrder = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'order_type' => FreightOrderTypeEnum::EXPRESS_CARGO,
        'flight_mode' => FlightModeEnum::CARGO,
        'service_tier' => FlightSubModeEnum::CARGO,
        'title_fa' => 'محموله صنعتی فوری',
        'distance_km' => 1200,
        'weight_kg' => 25000,
        'vip_pax_count' => 0,
        'base_reward' => 450_000,
        'failure_penalty' => 100_000,
        'deadline_at' => now()->addHours(2),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    $vipOrder = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'order_type' => FreightOrderTypeEnum::VIP_CHARTER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'service_tier' => FlightSubModeEnum::VIP,
        'title_fa' => 'پرواز اختصاصی هیئت دیپلماتیک',
        'distance_km' => 1200,
        'weight_kg' => 0,
        'vip_pax_count' => 8,
        'base_reward' => 380_000,
        'failure_penalty' => 90_000,
        'deadline_at' => now()->addHours(2),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    // Widebody pax aircraft (A380, B777-300ER) & Private Jet CANNOT claim cargo charter!
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $cargoOrder, $a380))
        ->toThrow(RuntimeException::class);
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $cargoOrder, $b777))
        ->toThrow(RuntimeException::class);
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $cargoOrder, $privateJet))
        ->toThrow(RuntimeException::class);

    // Regular commercial airliner (B737-700, A380, B777 LUXURY) & Cargo freighter CANNOT claim VIP charter!
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $vipOrder, $regularAirliner))
        ->toThrow(RuntimeException::class);
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $vipOrder, $b777))
        ->toThrow(RuntimeException::class);
    expect(fn () => $ops->claimAndDispatchFreightOrder($a1->fresh(), $vipOrder, $cargoJet))
        ->toThrow(RuntimeException::class);

    // Eligibility checker reflects exact strict separation
    $idleAll = $a1->operatedAirplanes()->where('status', AirlineAirplaneStatusEnum::IDLE)->with('airplane')->get();
    $cargoElig = $ops->evaluateFreightOrderEligibility($match, $a1->fresh(), $cargoOrder, $idleAll);
    expect($cargoElig['ready_aircraft_ids'])->toBe([$cargoJet->id]);

    $vipElig = $ops->evaluateFreightOrderEligibility($match, $a1->fresh(), $vipOrder, $idleAll);
    expect($vipElig['ready_aircraft_ids'])->toContain($privateJet->id)
        ->toContain($allVip->id)
        ->not->toContain($regularAirliner->id)
        ->not->toContain($a380->id)
        ->not->toContain($b777->id)
        ->not->toContain($cargoJet->id);

    // Pure Cargo freighter succeeds on Cargo Charter!
    $cargoFlight = $ops->claimAndDispatchFreightOrder($a1->fresh(), $cargoOrder->fresh(), $cargoJet);
    expect($cargoFlight->flight_type)->toBe(FlightTypeEnum::CHARTER_CARGO)
        ->and($cargoFlight->flight_mode)->toBe(FlightModeEnum::CARGO)
        ->and($cargoFlight->booked_express_cargo_kg)->toBe(25000);

    // Private Jet succeeds on VIP Charter!
    $vipFlight = $ops->claimAndDispatchFreightOrder($a1->fresh(), $vipOrder->fresh(), $privateJet);
    expect($vipFlight->flight_type)->toBe(FlightTypeEnum::CHARTER_VIP)
        ->and($vipFlight->flight_mode)->toBe(FlightModeEnum::PASSENGER)
        ->and($vipFlight->service_tier)->toBe(FlightSubModeEnum::VIP)
        ->and($vipFlight->booked_vip)->toBe(8);

    // ALL_VIP commercial jet ALSO succeeds on a second VIP Charter!
    $vipOrder2 = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'order_type' => FreightOrderTypeEnum::VIP_CHARTER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'service_tier' => FlightSubModeEnum::VIP,
        'title_fa' => 'چارتِر VIP تجاری',
        'distance_km' => 1200,
        'weight_kg' => 0,
        'vip_pax_count' => 12,
        'base_reward' => 420_000,
        'failure_penalty' => 90_000,
        'deadline_at' => now()->addHours(2),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);
    $vipFlight2 = $ops->claimAndDispatchFreightOrder($a1->fresh(), $vipOrder2, $allVip);
    expect($vipFlight2->flight_type)->toBe(FlightTypeEnum::CHARTER_VIP)
        ->and($vipFlight2->booked_vip)->toBe(12);
});

test('passenger terminal boosts ONLY passenger utility and cargo terminal boosts ONLY cargo utility with zero cross-contamination', function (): void {
    [$match, $a1, $a2] = createTwoModeMatch();
    $upgrades = app(AirportUpgradeService::class);
    $fleet = app(FleetManagementService::class);
    $competition = app(DemandAndCompetitionEngine::class);
    $geo = app(GeoCalculator::class);

    $a1->deposit(200_000_000, ['category' => 'test_seed']);
    $a2->deposit(200_000_000, ['category' => 'test_seed']);

    // A1 upgrades ONLY passenger_terminal to L4 (cargo_terminal stays L1)
    for ($i = 0; $i < 3; $i++) {
        $upgrades->upgradeModule($a1->fresh(), $a1->homeAirport->fresh(), 'passenger_terminal');
    }
    // A2 upgrades ONLY cargo_terminal to L4 (passenger_terminal stays L1)
    for ($i = 0; $i < 3; $i++) {
        $upgrades->upgradeModule($a2->fresh(), $a2->homeAirport->fresh(), 'cargo_terminal');
    }

    expect($a1->homeAirport->fresh()->passenger_terminal_level)->toBe(4)
        ->and($a1->homeAirport->fresh()->cargo_terminal_level)->toBe(1)
        ->and($a2->homeAirport->fresh()->passenger_terminal_level)->toBe(1)
        ->and($a2->homeAirport->fresh()->cargo_terminal_level)->toBe(4);

    // Ensure identical reputation & aircraft for head-to-head comparison on IKA -> DXB (using same corridor)
    $a1->update(['reputation' => 80.0]);
    $a2->update(['reputation' => 80.0]);
    $ikaAp = $a1->homeAirport->fresh();
    $dxbAp = $a2->homeAirport->fresh();
    $distKm = $geo->distanceKm($ikaAp->airport, $dxbAp->airport);
    $ref = $geo->referencePrices($distKm);

    $fraAp = $match->matchAirports()->where('airport_id', Airport::where('iata_code', 'FRA')->value('id'))->firstOrFail();

    $a1Pax = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'airbus-a320neo')->firstOrFail(), CabinLayoutEnum::BALANCED);
    $a2Pax = $fleet->buyNewOrClassicFromMarket($a2->fresh(), Airplane::where('slug', 'airbus-a320neo')->firstOrFail(), CabinLayoutEnum::BALANCED);
    $a1Cargo = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());
    $a2Cargo = $fleet->buyNewOrClassicFromMarket($a2->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());

    // Build equivalent flights departing from IKA (pax_terminal=4, cargo_terminal=1), DXB (pax_terminal=1, cargo_terminal=4), and FRA (neutral L1/L1)
    $makeFlight = function ($airline, $plane, $orig, $dest, $mode) use ($match, $distKm): Flight {
        $fl = Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $airline->id,
            'airline_airplane_id' => $plane->id,
            'origin_match_airport_id' => $orig->id,
            'destination_match_airport_id' => $dest->id,
            'flight_number' => 'UT'.random_int(100, 999),
            'flight_type' => $mode === FlightModeEnum::CARGO ? FlightTypeEnum::SCHEDULED_CARGO : FlightTypeEnum::SCHEDULED_PASSENGER,
            'flight_mode' => $mode,
            'distance_km' => $distKm,
            'duration_game_minutes' => 110,
            'departed_at' => now()->addSeconds(60),
            'landed_at' => now()->addSeconds(170),
            'status' => FlightStatusEnum::BOARDING,
        ]);

        return $fl->load(['airline', 'airlineAirplane.airplane', 'originAirport', 'destinationAirport']);
    };

    // Origin varies (IKA pax L4 vs DXB cargo L4 vs FRA neutral L1); destination fixed at FRA (neutral L1/L1)
    $paxFromPaxL4 = $makeFlight($a1, $a1Pax, $ikaAp, $fraAp, FlightModeEnum::PASSENGER);
    $paxFromCargoL4 = $makeFlight($a2, $a2Pax, $dxbAp, $fraAp, FlightModeEnum::PASSENGER);
    $paxFromNeutralL1 = $makeFlight($a2, $a2Pax, $fraAp, $fraAp, FlightModeEnum::PASSENGER);

    $cargoFromPaxL4 = $makeFlight($a1, $a1Cargo, $ikaAp, $fraAp, FlightModeEnum::CARGO);
    $cargoFromCargoL4 = $makeFlight($a2, $a2Cargo, $dxbAp, $fraAp, FlightModeEnum::CARGO);
    $cargoFromNeutralL1 = $makeFlight($a1, $a1Cargo, $fraAp, $fraAp, FlightModeEnum::CARGO);

    $freqMap = collect([$a1->id => 1, $a2->id => 1]);
    $method = new ReflectionMethod(DemandAndCompetitionEngine::class, 'computeUtility');
    $method->setAccessible(true);

    // 1. Passenger utility: passenger_terminal L4 beats cargo_terminal L4, while cargo_terminal L4 gives ZERO pax boost (= neutral L1)!
    $paxUtilAtPaxL4 = $method->invoke($competition, $paxFromPaxL4, 'economy', $ref['economy'], $ref['economy'], $freqMap);
    $paxUtilAtCargoL4 = $method->invoke($competition, $paxFromCargoL4, 'economy', $ref['economy'], $ref['economy'], $freqMap);
    $paxUtilAtNeutralL1 = $method->invoke($competition, $paxFromNeutralL1, 'economy', $ref['economy'], $ref['economy'], $freqMap);
    expect($paxUtilAtPaxL4)->toBeGreaterThan($paxUtilAtCargoL4)
        ->and($paxUtilAtCargoL4)->toBe($paxUtilAtNeutralL1);

    $vipUtilAtPaxL4 = $method->invoke($competition, $paxFromPaxL4, 'vip', $ref['vip'], $ref['vip'], $freqMap);
    $vipUtilAtCargoL4 = $method->invoke($competition, $paxFromCargoL4, 'vip', $ref['vip'], $ref['vip'], $freqMap);
    expect($vipUtilAtPaxL4)->toBeGreaterThan($vipUtilAtCargoL4);

    // 2. Cargo utility: cargo_terminal L4 beats passenger_terminal L4, while passenger_terminal L4 gives ZERO cargo boost (= neutral L1)!
    $cargoUtilAtCargoL4 = $method->invoke($competition, $cargoFromCargoL4, 'general_cargo', $ref['general_cargo'], $ref['general_cargo'], $freqMap);
    $cargoUtilAtPaxL4 = $method->invoke($competition, $cargoFromPaxL4, 'general_cargo', $ref['general_cargo'], $ref['general_cargo'], $freqMap);
    $cargoUtilAtNeutralL1 = $method->invoke($competition, $cargoFromNeutralL1, 'general_cargo', $ref['general_cargo'], $ref['general_cargo'], $freqMap);
    expect($cargoUtilAtCargoL4)->toBeGreaterThan($cargoUtilAtPaxL4)
        ->and($cargoUtilAtPaxL4)->toBe($cargoUtilAtNeutralL1);

    $expUtilAtCargoL4 = $method->invoke($competition, $cargoFromCargoL4, 'express_cargo', $ref['express_cargo'], $ref['express_cargo'], $freqMap);
    $expUtilAtPaxL4 = $method->invoke($competition, $cargoFromPaxL4, 'express_cargo', $ref['express_cargo'], $ref['express_cargo'], $freqMap);
    expect($expUtilAtCargoL4)->toBeGreaterThan($expUtilAtPaxL4);
});

test('full Hangar P2F conversion workflow transforms eligible passenger jet into pure CARGO freighter', function (): void {
    [$match, $a1, $a2] = createTwoModeMatch();
    $fleet = app(FleetManagementService::class);
    $upgrades = app(AirportUpgradeService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);

    $a1->deposit(150_000_000, ['category' => 'test_seed']);

    // Buy a P2F-convertible passenger jet (e.g. A320neo or B737-800)
    $p2fModel = Airplane::where('is_p2f_convertible', true)->orderBy('purchase_price')->firstOrFail();
    $nonP2fModel = Airplane::where('is_p2f_convertible', false)->where('category', '!=', 'cargo')->orderBy('purchase_price')->firstOrFail();

    $candidate = $fleet->buyNewOrClassicFromMarket($a1->fresh(), $p2fModel, CabinLayoutEnum::BALANCED);
    $ineligible = $fleet->buyNewOrClassicFromMarket($a1->fresh(), $nonP2fModel);

    expect($candidate->flight_mode)->toBe(FlightModeEnum::PASSENGER)
        ->and($candidate->totalSeats())->toBeGreaterThan(0)
        ->and($candidate->effectiveCargoCapacityKg())->toBe(0);

    // 1. Fails at Home MRO Hangar L1 (requires L2+)
    expect(fn () => $fleet->convertPassengerToFreighter($a1->fresh(), $candidate))
        ->toThrow(RuntimeException::class, 'MRO');

    // 2. Upgrade Home MRO Hangar to L2 -> unlocks P2F!
    $upgrades->upgradeModule($a1->fresh(), $a1->homeAirport->fresh(), 'mro_hangar');
    expect($a1->homeAirport->fresh()->supportsP2fConversion())->toBeTrue();

    // 3. Ineligible model is rejected
    expect(fn () => $fleet->convertPassengerToFreighter($a1->fresh(), $ineligible))
        ->toThrow(RuntimeException::class, 'P2F');

    // 4. Start P2F conversion -> transitions to P2F_CONVERTING with completion timer & charges cost
    $cashBefore = $a1->fresh()->balanceInt;
    $converting = $fleet->convertPassengerToFreighter($a1->fresh(), $candidate->fresh());
    expect($converting->status)->toBe(AirlineAirplaneStatusEnum::P2F_CONVERTING)
        ->and($converting->p2f_completes_at)->not->toBeNull()
        ->and($converting->p2f_completes_at->isFuture())->toBeTrue()
        ->and($a1->fresh()->balanceInt)->toBeLessThan($cashBefore);

    // 5. Complete conversion once p2f_completes_at arrives!
    $converting->update(['p2f_completes_at' => now()->subSeconds(5)]);
    $completedCount = $fleet->processP2fCompletions($match);
    expect($completedCount)->toBe(1);

    $converted = $converting->fresh();
    expect($converted->status)->toBe(AirlineAirplaneStatusEnum::IDLE)
        ->and($converted->isP2fConverted())->toBeTrue()
        ->and($converted->flight_mode)->toBe(FlightModeEnum::CARGO)
        ->and($converted->service_tier)->toBe(FlightSubModeEnum::CARGO)
        ->and($converted->cabin_layout)->toBe(CabinLayoutEnum::CARGO_ONLY)
        ->and($converted->eco_seats)->toBe(0)
        ->and($converted->biz_seats)->toBe(0)
        ->and($converted->vip_seats)->toBe(0)
        ->and($converted->effectiveTotalSeats())->toBe(0)
        ->and($converted->cargo_capacity_kg)->toBe((int) $p2fModel->p2f_cargo_capacity_kg)
        ->and($converted->effectiveCargoCapacityKg())->toBe((int) $p2fModel->p2f_cargo_capacity_kg)
        ->and($converted->canCarryCargo())->toBeTrue()
        ->and($converted->canCarryPassengers())->toBeFalse();

    expect(MatchEvent::where('game_match_id', $match->id)->where('type', MatchEventTypeEnum::P2F_CONVERSION)->exists())->toBeTrue();

    // 6. Converted P2F airframe can now claim a CARGO charter order!
    $dxbAp = $a2->homeAirport;
    $c = $contracts->proposeContract($a1->fresh(), $dxbAp, 100_000, 14, 0.0, false, true, 60, null, false, true);
    $contracts->accept($a2->fresh(), $c);

    $cargoOrder = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'order_type' => FreightOrderTypeEnum::BULK_CARGO,
        'flight_mode' => FlightModeEnum::CARGO,
        'service_tier' => FlightSubModeEnum::CARGO,
        'title_fa' => 'محموله تجاری P2F',
        'distance_km' => 1200,
        'weight_kg' => min(15_000, $converted->effectiveCargoCapacityKg()),
        'vip_pax_count' => 0,
        'base_reward' => 260_000,
        'failure_penalty' => 60_000,
        'deadline_at' => now()->addHours(2),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    $flight = $ops->claimAndDispatchFreightOrder($a1->fresh(), $cargoOrder, $converted);
    expect($flight->flight_type)->toBe(FlightTypeEnum::CHARTER_CARGO)
        ->and($flight->booked_general_cargo_kg)->toBe($cargoOrder->weight_kg);
});
