<?php

use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\DemandAndCompetitionEngine;
use App\Services\FinanceLedgerService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\MatchLifecycleService;
use App\Services\RouteAnalyticsService;
use App\Services\TcasAndFuelSafetyService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

function createEconomicsMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['name' => 'اقتصاد ۱']);
    $u2 = User::factory()->create(['name' => 'اقتصاد ۲']);

    $match = $lifecycle->createMatch($u1, 'آزمون اقتصاد واقعی', MatchTypeEnum::PRIVATE, 4, 20);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id, 'پارس اکو');
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id, 'امارات اکو');
    $match = $lifecycle->startMatch($match);

    return [$match->fresh(), $a1->fresh(), $a2->fresh()];
}

test('audited aircraft catalog contains real-world models, specs, prices, and excludes fictional or military planes', function (): void {
    expect(Airplane::count())->toBe(136);
    expect(Airplane::where('slug', 'boeing-777-300er')->exists())->toBeTrue();
    expect(Airplane::where('slug', 'airbus-a350-800')->exists())->toBeFalse();
    expect(Airplane::where('slug', 'boeing-c-17')->exists())->toBeFalse();

    $concorde = Airplane::where('slug', 'concorde')->firstOrFail();
    expect($concorde->is_used_market_only)->toBeTrue()
        ->and((int) $concorde->range_km)->toBe(6230)
        ->and((int) $concorde->max_fuel_kg)->toBe(95680)
        ->and((int) $concorde->cruise_altitude_ft)->toBeGreaterThanOrEqual(55000);

    $c208 = Airplane::where('slug', 'cessna-208-caravan')->firstOrFail();
    $dc3 = Airplane::where('slug', 'douglas-dc-3')->firstOrFail();
    expect((int) $c208->cruise_altitude_ft)->toBeLessThanOrEqual(10000)
        ->and((int) $dc3->cruise_altitude_ft)->toBeLessThanOrEqual(10000);

    // Real-world Net Market USD prices
    expect((int) Airplane::where('slug', 'airbus-a320neo')->value('purchase_price'))->toBe(55_000_000)
        ->and((int) Airplane::where('slug', 'boeing-787-9')->value('purchase_price'))->toBe(145_000_000)
        ->and((int) Airplane::where('slug', 'boeing-777f')->value('purchase_price'))->toBe(175_000_000);

    // Starting cash & Singleplayer presets aligned with $30M..$150M real economy
    expect((int) config('game.starting_cash'))->toBe(50_000_000)
        ->and((int) config('game.singleplayer.presets.hardcore.starting_cash'))->toBe(30_000_000)
        ->and((int) config('game.singleplayer.presets.standard.starting_cash'))->toBe(55_000_000)
        ->and((int) config('game.singleplayer.presets.fast_tycoon.starting_cash'))->toBe(100_000_000)
        ->and((int) config('game.singleplayer.presets.aviation_giant.starting_cash'))->toBe(150_000_000);
});

test('real LRF dry (0.85%/mo) and wet (1.35%/mo) leasing charges 2-month refundable deposit and bills Wet Lease lessor for crew and maintenance', function (): void {
    [$match, $a1, $a2] = createEconomicsMatch();
    $fleet = app(FleetManagementService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $finance = app(FinanceLedgerService::class);

    $assetValue = 55_000_000;
    $dryTerms = $fleet->calculateLeaseTerms($assetValue, LeaseTypeEnum::DRY);
    $wetTerms = $fleet->calculateLeaseTerms($assetValue, LeaseTypeEnum::WET);

    expect($dryTerms['lrf'])->toBe(0.0085)
        ->and($dryTerms['monthly_rate'])->toBe((int) round($assetValue * 0.0085))
        ->and($dryTerms['deposit_amount'])->toBe($dryTerms['monthly_rate'] * 2)
        ->and($dryTerms['hourly_rate'])->toBe((int) round($dryTerms['monthly_rate'] / 720));

    expect($wetTerms['lrf'])->toBe(0.0135)
        ->and($wetTerms['monthly_rate'])->toBe((int) round($assetValue * 0.0135))
        ->and($wetTerms['deposit_amount'])->toBe($wetTerms['monthly_rate'] * 2);

    // 1. Market Dry Lease: 2-month deposit charged up front, hourly billed, and FULL deposit refunded upon healthy lease end!
    $a320 = Airplane::where('slug', 'airbus-a320neo')->firstOrFail();
    $balBefore = $a1->fresh()->balanceInt;
    $dryLease = $fleet->leaseFromMarket($a1->fresh(), $a320, 30, null, LeaseTypeEnum::DRY);
    expect($a1->fresh()->balanceInt)->toBe($balBefore - $dryTerms['deposit_amount']);

    // Advance 2 game hours -> hourly rent billed
    $match->update(['game_clock_minutes' => $match->game_clock_minutes + 120]);
    $balBeforeBill = $a1->fresh()->balanceInt;
    $fleet->billHourlyLeasesAndFixedOpex($match->fresh());
    expect($a1->fresh()->balanceInt)->toBeLessThan($balBeforeBill);

    // Advance past lease end with healthy plane (>= 70% condition) -> market aircraft returned & full 2-month deposit refunded!
    $leasedPlaneId = $dryLease->airline_airplane_id;
    $match->update(['game_clock_minutes' => $dryLease->ends_at_game_min + 10]);
    $fleet->billHourlyLeasesAndFixedOpex($match->fresh());
    expect(AirlineAirplane::find($leasedPlaneId))->toBeNull();
    $refundTx = $a1->transactions()->get()->first(fn ($t) => ($t->meta['category'] ?? '') === 'lease_deposit_refund');
    expect($refundTx)->not->toBeNull()
        ->and((int) $refundTx->amount)->toBe($dryTerms['deposit_amount']);

    // 2. Player-to-Player WET Lease (A2 lessor -> A1 lessee): Lessor pays Crew, Maintenance Reserve, Insurance, AND Scheduled Maintenance!
    $a2Plane = $a2->ownedAirplanes()->with('airplane')->firstOrFail();
    $wetPlayerTerms = $fleet->calculateLeaseTerms($a2Plane->depreciatedValue(), LeaseTypeEnum::WET);
    $wetOffer = $fleet->offerPlayerLease($a2->fresh(), $a2Plane, LeaseTypeEnum::WET, $wetPlayerTerms['hourly_rate'], 30);
    $wetActive = $fleet->acceptPlayerLease($a1->fresh(), $wetOffer);
    $a2Plane->refresh();
    // Move wet-leased plane to A1's home hub for flight test
    $a2Plane->update(['current_match_airport_id' => $a1->homeAirport->id]);

    $c = $contracts->proposeContract($a1->fresh(), $a2->homeAirport, 100_000, 14, 0.0);
    $c = $contracts->accept($a2->fresh(), $c);

    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'route_contract_id' => $c->id,
        'airline_airplane_id' => $a2Plane->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'WET101',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1200,
        'duration_game_minutes' => 120,
        'booked_eco' => 90,
        'booked_biz' => 10,
        'booked_vip' => 2,
        'gross_revenue' => 45_000,
        'fuel_cost' => 3_500,
        'departed_at' => now()->subSeconds(120),
        'landed_at' => now()->subSeconds(2),
        'status' => FlightStatusEnum::FLYING,
    ]);

    // Check breakdown: lessee pays 0 for crew/maint/ins; lessor covers them!
    $breakdown = $finance->calculateFlightCostBreakdown($flight, $a2Plane->airplane, $a1->homeAirport, $a2->homeAirport, $c, 2.0, 1200.0, 3400, 1.0);
    expect($breakdown['is_wet_leased'])->toBeTrue()
        ->and($breakdown['lessor_airline_id'])->toBe($a2->id)
        ->and($breakdown['crew_cost'])->toBe(0)
        ->and($breakdown['maintenance_reserve_cost'])->toBe(0)
        ->and($breakdown['insurance_cost'])->toBe(0)
        ->and($breakdown['wet_lease_lessor_covered_cost'])->toBeGreaterThan(2000);

    // Process landing -> verify lessor's ledger was actually debited for wet-lease crew/maint/insurance!
    $lessorTxCountBefore = $a2->transactions()->count();
    $ops->processLandings($match);
    $settled = $flight->fresh();
    expect($settled->crew_cost)->toBe(0)
        ->and($settled->maintenance_reserve_cost)->toBe(0)
        ->and($settled->insurance_cost)->toBe(0);

    $lessorWetDebit = $a2->transactions()->where('type', 'withdraw')->get()
        ->first(fn ($t) => str_contains((string) ($t->meta['description_fa'] ?? ''), 'Wet Lease'));
    expect($lessorWetDebit)->not->toBeNull();

    // Wet Lease scheduled maintenance (Check A) ALSO bills lessor instead of lessee, and condition restores ONLY on completion!
    $a2Plane->refresh();
    $a2Plane->update(['condition' => 62.0]);
    $lesseeBalBeforeMaint = $a1->fresh()->balanceInt;
    $lessorBalBeforeMaint = $a2->fresh()->balanceInt;

    $maintPlane = $fleet->startMaintenance($a1->fresh(), $a2Plane, 'check_a');
    expect($a1->fresh()->balanceInt)->toBe($lesseeBalBeforeMaint) // Lessee pays $0!
        ->and($a2->fresh()->balanceInt)->toBeLessThan($lessorBalBeforeMaint) // Lessor pays!
        ->and((float) $maintPlane->condition)->toBe(62.0); // NOT restored on start!

    // Complete maintenance -> condition restores now!
    $maintPlane->update(['maintenance_ends_at' => now()->subSeconds(5)]);
    $fleet->processCompletedMaintenance($match);
    expect((float) $maintPlane->fresh()->condition)->toBeGreaterThan(90.0);
});

test('7.5% APR loan interest accrues proportionally and landing settlement has zero revenue share with full itemized fees', function (): void {
    [$match, $a1, $a2] = createEconomicsMatch();
    $finance = app(FinanceLedgerService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $fleet = app(FleetManagementService::class);

    // 1. 7.5% APR loan interest (monthly rate = 0.625% = 0.00625) accrues proportionally onto loan_balance!
    $loanPrincipal = 2_000_000;
    $finance->takeEmergencyLoan($a1->fresh(), $loanPrincipal);
    expect($a1->fresh()->loan_balance)->toBe($loanPrincipal);

    // Accrue 1 full game month (30 days = 43,200 game minutes)
    $finance->accrueLoanInterest($match, 43_200);
    $expectedMonthlyInterest = (int) round($loanPrincipal * 0.00625); // $12,500
    expect($a1->fresh()->loan_balance - $loanPrincipal)->toEqualWithDelta($expectedMonthlyInterest, 100);

    // 2. Landing settlement: ZERO revenue share + full itemized fees (MTOW, PSC, Nav, Catering, Gate, Crew, Maint, Insurance)
    $c = $contracts->proposeContract($a1->fresh(), $a2->homeAirport, 100_000, 14, 18.0, false, true, 60, null, true, true);
    $c = $contracts->accept($a2->fresh(), $c);
    expect((float) $c->revenue_share_pct)->toBe(0.0);

    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'route_contract_id' => $c->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'ECO202',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1200,
        'duration_game_minutes' => 115,
        'booked_eco' => 80,
        'booked_biz' => 14,
        'booked_vip' => 2,
        'gross_revenue' => 48_000,
        'fuel_cost' => 3_200,
        'departed_at' => now()->subSeconds(120),
        'landed_at' => now()->subSeconds(2),
        'status' => FlightStatusEnum::FLYING,
    ]);

    $ops->processLandings($match);
    $settled = $flight->fresh();

    expect($settled->status)->toBe(FlightStatusEnum::LANDED)
        ->and($settled->service_fee_cost)->toBe(0) // ZERO Revenue Share!
        ->and($settled->landing_fee_cost)->toBeGreaterThan(0)
        ->and($settled->pax_terminal_fee_cost)->toBeGreaterThan(0)
        ->and($settled->cargo_handling_fee_cost)->toBe(0)
        ->and($settled->overflight_nav_fee_cost)->toBeGreaterThan(0)
        ->and($settled->catering_handling_cost)->toBeGreaterThan(0)
        ->and($settled->gate_parking_fee_cost)->toBeGreaterThan(0)
        ->and($settled->crew_cost)->toBeGreaterThan(0)
        ->and($settled->maintenance_reserve_cost)->toBeGreaterThan(0)
        ->and($settled->insurance_cost)->toBeGreaterThan(0);

    // 3. Cargo flight landing pays cargo_handling_fee_cost > 0, pax_terminal_fee_cost === 0, catering === 0, and appears in RouteAnalytics cargo market share!
    $cargoPlane = $fleet->buyNewOrClassicFromMarket($a1->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());
    $cargoFl = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'route_contract_id' => $c->id,
        'airline_airplane_id' => $cargoPlane->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'CRG303',
        'flight_type' => FlightTypeEnum::SCHEDULED_CARGO,
        'flight_mode' => FlightModeEnum::CARGO,
        'distance_km' => 1200,
        'duration_game_minutes' => 115,
        'booked_general_cargo_kg' => 14_000,
        'booked_express_cargo_kg' => 4_000,
        'gross_revenue' => 28_000,
        'cargo_revenue' => 28_000,
        'fuel_cost' => 3_500,
        'departed_at' => now()->subSeconds(120),
        'landed_at' => now()->subSeconds(2),
        'status' => FlightStatusEnum::FLYING,
    ]);

    $ops->processLandings($match);
    $cargoSettled = $cargoFl->fresh();
    expect($cargoSettled->service_fee_cost)->toBe(0)
        ->and($cargoSettled->cargo_handling_fee_cost)->toBeGreaterThan(0)
        ->and($cargoSettled->pax_terminal_fee_cost)->toBe(0)
        ->and($cargoSettled->catering_handling_cost)->toBe(0);

    $analytics = app(RouteAnalyticsService::class)->buildAirlineAnalytics($match, $a1->fresh());
    expect($analytics['routes'][0]['cargo_market_share_pct'])->toBeGreaterThan(0.0);
});

test('payload-range curve clamps payload on heavy fuel loads and real meter-based runway validation enforces density altitude and wet surface', function (): void {
    [$match, $a1, $a2] = createEconomicsMatch();
    $ops = app(FlightOperationsService::class);
    $competition = app(DemandAndCompetitionEngine::class);

    // 1. Payload-Range physics check on Airplane model
    $b737 = Airplane::where('slug', 'boeing-737-700')->firstOrFail();
    $lightFuelPayload = $b737->maxPayloadAtFuelKg(4_000);
    $maxFuelPayload = $b737->maxPayloadAtFuelKg((int) $b737->max_fuel_kg);
    expect($maxFuelPayload)->toBeLessThan($lightFuelPayload)
        ->and($maxFuelPayload)->toBeLessThanOrEqual((int) round(((float) $b737->mtow_tons - (float) $b737->oew_tons) * 1000) - (int) $b737->max_fuel_kg + 1);

    // Test DemandAndCompetitionEngine actually clamps booked passengers on a heavily fueled flight!
    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $heavyFuelKg = (int) round((((float) $b737->mtow_tons - (float) $b737->oew_tons) * 1000) - (30 * 95)); // Leaves room for at most ~30 pax!
    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'PR404',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 5200,
        'duration_game_minutes' => 420,
        'fuel_loaded_kg' => $heavyFuelKg,
        'eco_price' => 300,
        'biz_price' => 700,
        'vip_price' => 1400,
        'departed_at' => now()->addSeconds(60),
        'landed_at' => now()->addSeconds(480),
        'status' => FlightStatusEnum::BOARDING,
    ]);

    $competition->allocateBoardingFlights($match);
    expect($flight->fresh()->totalPassengers())->toBeLessThanOrEqual(31)
        ->and($flight->fresh()->totalPassengers())->toBeGreaterThan(0);

    // 2. Real meter-based runway validation with Density Altitude + Wet / Contaminated surface factor
    $a380 = Airplane::where('slug', 'airbus-a380-800')->firstOrFail();
    $seaLevelDry = $a380->requiredTakeoffRunwayM(0, 1.0);
    $highAltDry = $a380->requiredTakeoffRunwayM(5000, 1.0);
    $highAltWet = $a380->requiredTakeoffRunwayM(5000, 1.15);
    expect($highAltDry)->toBeGreaterThan($seaLevelDry)
        ->and($highAltWet)->toBeGreaterThan($highAltDry);

    // Temporarily shorten a hub airport's runway_length_m to 2400m -> A380 (3000m) rejected, C208 (626m) accepted!
    $shortHub = $a2->homeAirport;
    $shortHub->airport->update(['runway_length_m' => 2400]);
    $shortHub->refresh();

    $a380Check = $ops->validateRunwayLengthForAirport($a380, $shortHub, true, ['surface' => 'WET', 'visibility_m' => 10000]);
    expect($a380Check['ok'])->toBeFalse()
        ->and($a380Check['required_m'])->toBeGreaterThan(2400);

    $c208 = Airplane::where('slug', 'cessna-208-caravan')->firstOrFail();
    $c208Check = $ops->validateRunwayLengthForAirport($c208, $shortHub, true, ['surface' => 'WET', 'visibility_m' => 10000]);
    expect($c208Check['ok'])->toBeTrue();
});

test('Montreal Convention crash liability is strictly cash-negative with zero insurance profit exploit on full, empty, or cargo aircraft', function (): void {
    [$match, $a1, $a2] = createEconomicsMatch();
    $safety = app(TcasAndFuelSafetyService::class);
    $fleet = app(FleetManagementService::class);

    // 1. Full Passenger Plane crash -> massive Montreal Convention pax liability ($220k/pax) + regulatory fine -> strictly cash-negative!
    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $balBeforePaxCrash = $a1->fresh()->balanceInt;

    $paxCrash = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'MC701',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1200,
        'duration_game_minutes' => 110,
        'booked_eco' => 100,
        'booked_biz' => 10,
        'booked_vip' => 2,
        'fuel_loaded_kg' => 5000,
        'departed_at' => now()->subSeconds(50),
        'landed_at' => now()->addSeconds(60),
        'status' => FlightStatusEnum::FLYING,
    ]);

    $safety->crashFlight($paxCrash, 'fuel_exhaustion', 'تست سقوط کنوانسیون مونترال');
    $balAfterPaxCrash = $a1->fresh()->balanceInt;
    expect($balAfterPaxCrash)->toBeLessThan($balBeforePaxCrash);
    // 112 pax * $220,000 = $24.64M liability alone -> net loss is multi-million!
    expect($balBeforePaxCrash - $balAfterPaxCrash)->toBeGreaterThan(5_000_000);

    // 2. Empty Ferry / Cargo Plane crash -> STILL strictly cash-negative (zero insurance profit exploit!)
    $a2->deposit(100_000_000, ['category' => 'test_seed']);
    $emptyCargo = $fleet->buyNewOrClassicFromMarket($a2->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());
    $balBeforeEmptyCrash = $a2->fresh()->balanceInt;

    $emptyFlight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a2->id,
        'airline_airplane_id' => $emptyCargo->id,
        'origin_match_airport_id' => $a2->homeAirport->id,
        'destination_match_airport_id' => $a1->homeAirport->id,
        'flight_number' => 'MC702',
        'flight_type' => FlightTypeEnum::FERRY,
        'flight_mode' => FlightModeEnum::CARGO,
        'distance_km' => 1200,
        'duration_game_minutes' => 110,
        'booked_eco' => 0,
        'booked_biz' => 0,
        'booked_vip' => 0,
        'booked_general_cargo_kg' => 0,
        'booked_express_cargo_kg' => 0,
        'fuel_loaded_kg' => 5000,
        'departed_at' => now()->subSeconds(50),
        'landed_at' => now()->addSeconds(60),
        'status' => FlightStatusEnum::FLYING,
    ]);

    $safety->crashFlight($emptyFlight, 'fuel_exhaustion', 'تست عدم سود بیمه‌ای سقوط خالی');
    $balAfterEmptyCrash = $a2->fresh()->balanceInt;
    // STRICT ANTI-EXPLOIT INVARIANT: crashing an empty plane must NEVER yield net cash gain!
    expect($balAfterEmptyCrash)->toBeLessThan($balBeforeEmptyCrash);
});
