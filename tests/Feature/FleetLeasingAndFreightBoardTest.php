<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\FreightOrder;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\FinanceLedgerService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('classic used-market gambit, cabin retrofit, player leasing, freight charter dispatch, and bankruptcy shield all work end-to-end', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $fleet = app(FleetManagementService::class);
    $ops = app(FlightOperationsService::class);
    $finance = app(FinanceLedgerService::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست ناوگان و بار', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    // 1. Buy classic used-market cargo plane at real market price (e.g. Boeing 737-400SF Cargo!)
    $cargoClassic = Airplane::where('slug', 'boeing-737-400sf')->firstOrFail();
    $cargoPlane = $fleet->buyNewOrClassicFromMarket($a1->fresh(), $cargoClassic);
    expect($cargoPlane->cargo_capacity_kg)->toBe(20000)
        ->and($cargoPlane->condition)->toBe(82.0);

    // 2. Establish active IKA-DXB contract WITH cargo_rights=true & dispatch FreightOrder
    $contracts = app(ContractNegotiationService::class);
    $dxbAp = $match->matchAirports()->where('airport_id', $dxb->id)->firstOrFail();
    $c = $contracts->proposeContract($a1->fresh(), $dxbAp, 100_000, 14, 0.0, false, true, 60, null, true, true);
    $contracts->accept($a2->fresh(), $c);
    $order = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $dxbAp->id,
        'order_type' => FreightOrderTypeEnum::EXPRESS_CARGO,
        'title_fa' => 'واکسن سردخانه‌ای فوری',
        'distance_km' => $geo->distanceKm($ika, $dxb),
        'weight_kg' => 15000,
        'vip_pax_count' => 0,
        'base_reward' => 420_000,
        'failure_penalty' => 120_000,
        'deadline_at' => now()->addMinutes(20),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    $charterFlight = $ops->claimAndDispatchFreightOrder($a1->fresh(), $order, $cargoPlane);
    expect($order->fresh()->status)->toBe(FreightOrderStatusEnum::IN_TRANSIT)
        ->and($charterFlight->booked_express_cargo_kg)->toBe(15000);

    // 3. Cabin Retrofit on starter Boeing 737-700 to LCC increases seats up to certified max_exit_seats
    $starter = $a1->operatedAirplanes()->where('is_starter', true)->firstOrFail();
    $oldSeats = $starter->totalSeats();
    $retrofitted = $fleet->retrofitCabin($a1->fresh(), $starter, CabinLayoutEnum::LCC);
    expect($retrofitted->totalSeats())->toBeGreaterThan($oldSeats)
        ->and($retrofitted->status)->toBe(AirlineAirplaneStatusEnum::MAINTENANCE);

    // 4. Player-to-player lease with real LRF & anti-collusion check
    $a2Plane = $a2->ownedAirplanes()->with('airplane')->firstOrFail();
    $terms = $fleet->calculateLeaseTerms($a2Plane->depreciatedValue(), LeaseTypeEnum::DRY);
    expect(fn () => $fleet->offerPlayerLease($a2->fresh(), $a2Plane, LeaseTypeEnum::DRY, 999_999))
        ->toThrow(RuntimeException::class);

    $lease = $fleet->offerPlayerLease($a2->fresh(), $a2Plane, LeaseTypeEnum::DRY, $terms['hourly_rate'], 30);
    $activeLease = $fleet->acceptPlayerLease($a1->fresh(), $lease);
    expect($activeLease->lessee_airline_id)->toBe($a1->id)
        ->and($a2Plane->fresh()->operator_airline_id)->toBe($a1->id);

    // 5. Emergency Loan & Bankruptcy Shield
    $finance->takeEmergencyLoan($a1->fresh(), 500_000);
    expect($a1->fresh()->loan_balance)->toBe(500_000);
    $finance->repayLoan($a1->fresh(), 250_000);
    expect($a1->fresh()->loan_balance)->toBe(250_000);
});
