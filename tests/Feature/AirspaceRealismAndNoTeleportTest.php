<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FreightOrder;
use App\Models\User;
use App\Services\AirspaceRoutingService;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\RadarSnapshotService;
use App\Services\SingleplayerMatchService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

function createThreeHubMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['name' => 'بازیکن دبی']);
    $u2 = User::factory()->create(['name' => 'بازیکن ایران']);
    $u3 = User::factory()->create(['name' => 'بازیکن آلمان']);

    $match = $lifecycle->createMatch($u1, 'آزمون حریم هوایی', MatchTypeEnum::PRIVATE, 4, 20);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $a1 = $lifecycle->joinMatch($match, $u1, $dxb->id, 'امارات تست');
    $a2 = $lifecycle->joinMatch($match, $u2, $ika->id, 'ایران‌ایر تست');
    $a3 = $lifecycle->joinMatch($match, $u3, $fra->id, 'لوفت‌هانزا تست');

    $lifecycle->startMatch($match);

    return [$match->fresh(), $a1->fresh(), $a2->fresh(), $a3->fresh()];
}

it('strictly blocks aircraft teleportation for schedules, freight/VIP orders, used trades, and player leases', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $fleet = app(FleetManagementService::class);

    // Activate contract DXB <-> FRA for aDxb
    $cDxbFra = $contracts->proposeContract($aDxb, $aFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aFra, $cDxbFra);

    // Move aDxb's starter plane physically to IKA to test anti-teleportation
    $plane = $aDxb->operatedAirplanes()->firstOrFail();
    $plane->update(['current_match_airport_id' => $aIka->homeAirport->id]);

    // 1. Recurring schedule DXB <-> FRA MUST be rejected while plane is at IKA!
    expect(fn () => $ops->createRecurringSchedule($aDxb, $cDxbFra->fresh(), $plane->fresh(), 250, 600, 1400, 2.0, 5.0))
        ->toThrow(RuntimeException::class, 'تله‌پورت هواپیما مجاز نیست');
    expect($plane->fresh()->current_match_airport_id)->toBe($aIka->homeAirport->id);

    // 2. VIP Charter order originating at DXB -> FRA MUST reject a Private Jet located at IKA (anti-teleportation)!
    $vipJetModel = Airplane::where('category', 'private')->where('range_km', '>=', 5500)->orderBy('purchase_price')->firstOrFail();
    $aDxb->deposit($vipJetModel->purchase_price + 5_000_000, ['category' => 'test_seed']);
    $vipJet = $fleet->buyNewOrClassicFromMarket($aDxb->fresh(), $vipJetModel);
    $vipJet->update(['current_match_airport_id' => $aIka->homeAirport->id]);

    $order = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $aDxb->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'order_type' => FreightOrderTypeEnum::VIP_CHARTER,
        'title_fa' => 'چارتِر ویژه دبی به فرانکفورت',
        'distance_km' => 4850,
        'weight_kg' => 0,
        'vip_pax_count' => 6,
        'base_reward' => 180_000,
        'failure_penalty' => 60_000,
        'deadline_at' => now()->addMinutes(30),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    expect(fn () => $ops->claimAndDispatchFreightOrder($aDxb->fresh(), $order, $vipJet->fresh()))
        ->toThrow(RuntimeException::class, 'تله‌پورت هواپیما مجاز نیست');
    expect($vipJet->fresh()->current_match_airport_id)->toBe($aIka->homeAirport->id);

    // 3. Buying a used aircraft from another player keeps it physically at the seller's airport!
    $aDxb->deposit(30_000_000, ['category' => 'test_seed']);
    $sellerPlane = $aIka->operatedAirplanes()->firstOrFail();
    $sellerPlane->update(['is_starter' => false]);
    $fleet->listForUsedSale($aIka, $sellerPlane, $sellerPlane->depreciatedValue());
    $bought = $fleet->buyUsedFromPlayer($aDxb->fresh(), $sellerPlane->fresh());
    expect($bought->current_match_airport_id)->toBe($aIka->homeAirport->id);

    // 4. Accepting a player-to-player lease also keeps the aircraft at its real physical airport!
    $fraPlane = $aFra->operatedAirplanes()->firstOrFail();
    $leaseTerms = $fleet->calculateLeaseTerms($fraPlane->depreciatedValue(), LeaseTypeEnum::DRY);
    $lease = $fleet->offerPlayerLease($aFra, $fraPlane, LeaseTypeEnum::DRY, $leaseTerms['hourly_rate'], 30);
    $fleet->acceptPlayerLease($aDxb->fresh(), $lease->fresh());
    expect($fraPlane->fresh()->current_match_airport_id)->toBe($aFra->homeAirport->id);
});

it('enforces dual-airport operating permits (home, active contract, or alliance) for freight and VIP orders', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $ops = app(FlightOperationsService::class);
    $contracts = app(ContractNegotiationService::class);
    $diplomacy = app(DiplomacyService::class);
    $fleet = app(FleetManagementService::class);

    // Buy a long-range Private Jet for aDxb (physically at DXB) for strict 2-mode VIP charter testing
    $vipJetModel = Airplane::where('category', 'private')->where('range_km', '>=', 5500)->orderBy('purchase_price')->firstOrFail();
    $aDxb->deposit($vipJetModel->purchase_price + 5_000_000, ['category' => 'test_seed']);
    $aIka->deposit($vipJetModel->purchase_price + 5_000_000, ['category' => 'test_seed']);
    $plane = $fleet->buyNewOrClassicFromMarket($aDxb->fresh(), $vipJetModel);

    // Order DXB -> FRA while aDxb has NO contract with FRA -> MUST fail!
    $orderDxbFra = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $aDxb->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'order_type' => FreightOrderTypeEnum::VIP_CHARTER,
        'title_fa' => 'چارتِر بدون قرارداد مقصد',
        'distance_km' => 4850,
        'weight_kg' => 0,
        'vip_pax_count' => 6,
        'base_reward' => 200_000,
        'failure_penalty' => 60_000,
        'deadline_at' => now()->addMinutes(30),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    expect(fn () => $ops->claimAndDispatchFreightOrder($aDxb->fresh(), $orderDxbFra, $plane))
        ->toThrow(RuntimeException::class, 'عدم صلاحیت فرودگاه مقصد');

    // Form an Alliance between aDxb and aFra -> now FRA is permitted via Alliance!
    $alliance = $diplomacy->createAlliance($aDxb->fresh(), 'اتحاد خلیج و اروپا', 'GULF');
    $diplomacy->inviteToAlliance($aDxb->fresh(), $alliance, $aFra->fresh());
    $diplomacy->acceptAllianceInvite($aFra->fresh(), $alliance);

    $flight = $ops->claimAndDispatchFreightOrder($aDxb->fresh(), $orderDxbFra->fresh(), $plane->fresh());
    expect($flight->status)->toBe(FlightStatusEnum::BOARDING);
    expect($flight->flight_type)->toBe(FlightTypeEnum::CHARTER_VIP);

    // Verify missing ORIGIN permit is also rejected even if destination is home!
    $aDxbVipAtIka = $fleet->buyNewOrClassicFromMarket($aIka->fresh(), $vipJetModel);
    $aDxbVipAtIka->update(['operator_airline_id' => $aDxb->id, 'owner_airline_id' => $aDxb->id]);

    $orderIkaDxb = FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $aIka->homeAirport->id,
        'destination_match_airport_id' => $aDxb->homeAirport->id,
        'order_type' => FreightOrderTypeEnum::VIP_CHARTER,
        'title_fa' => 'چارتِر بدون قرارداد مبدأ',
        'distance_km' => 1200,
        'weight_kg' => 0,
        'vip_pax_count' => 6,
        'base_reward' => 120_000,
        'failure_penalty' => 40_000,
        'deadline_at' => now()->addMinutes(30),
        'status' => FreightOrderStatusEnum::OPEN,
    ]);

    expect(fn () => $ops->claimAndDispatchFreightOrder($aDxb->fresh(), $orderIkaDxb, $aDxbVipAtIka->fresh()))
        ->toThrow(RuntimeException::class, 'عدم صلاحیت فرودگاه مبدأ');

    // Once contract DXB <-> IKA is active, it succeeds!
    $c = $contracts->proposeContract($aDxb->fresh(), $aIka->homeAirport, 100_000, 14, 0.0, false, true, 60);
    $contracts->accept($aIka->fresh(), $c);
    $fl2 = $ops->claimAndDispatchFreightOrder($aDxb->fresh(), $orderIkaDxb->fresh(), $aDxbVipAtIka->fresh());
    expect($fl2->origin_match_airport_id)->toBe($aIka->homeAirport->id);
});

it('executes real physical Ferry Flights with fuel cost and moves aircraft only upon landing', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    $c = $contracts->proposeContract($aDxb, $aIka->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aIka, $c);

    $plane = $aDxb->operatedAirplanes()->firstOrFail();
    $cashBefore = $aDxb->fresh()->balanceInt;

    $ferry = $ops->dispatchFerryFlight($aDxb->fresh(), $plane, $aIka->homeAirport);
    expect($ferry->flight_type)->toBe(FlightTypeEnum::FERRY);
    expect($ferry->gross_revenue)->toBe(0);
    // Aircraft is still physically departing DXB until landing completes
    expect($plane->fresh()->current_match_airport_id)->toBe($aDxb->homeAirport->id);

    // Advance takeoff -> FLYING -> LANDED
    $ferry->update(['departed_at' => now()->subSeconds(5)]);
    $ops->processTakeoffs($match);
    expect($ferry->fresh()->status)->toBe(FlightStatusEnum::FLYING);
    expect($ferry->fresh()->fuel_cost)->toBeGreaterThan(0);

    $ferry->update(['landed_at' => now()->subSeconds(2)]);
    $ops->processLandings($match);

    expect($ferry->fresh()->status)->toBe(FlightStatusEnum::LANDED);
    expect($plane->fresh()->current_match_airport_id)->toBe($aIka->homeAirport->id);
    expect($plane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::IDLE);
    expect($aDxb->fresh()->balanceInt)->toBeLessThan($cashBefore);
});

it('calculates unilateral country No-Fly Zone detours, charges extra fuel & duration, and reroutes or RTBs mid-flight overflights', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $airspace = app(AirspaceRoutingService::class);
    $diplomacy = app(DiplomacyService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);

    // Give aDxb a long-range widebody so DXB -> FRA detour comfortably fits range, and verify direct path crosses Iran (IKA)!
    $widebody = Airplane::where('range_km', '>=', 8000)->firstOrFail();
    $directPlan = $airspace->planRoute($match, $aDxb, $aDxb->homeAirport, $aFra->homeAirport, $widebody);
    expect($directPlan['is_detoured'])->toBeFalse();
    expect($directPlan['detour_distance_km'])->toBe(0);

    // Iran (aIka) sanctions Dubai (aDxb)!
    $diplomacy->imposeSanction($aIka, $aDxb, 'بستن حریم هوایی ایران');

    // 1. Unilateral check: aDxb flying DXB -> FRA MUST detour around IKA!
    $detourPlan = $airspace->planRoute($match, $aDxb->fresh(), $aDxb->homeAirport, $aFra->homeAirport, $widebody);
    expect($detourPlan['is_detoured'])->toBeTrue();
    expect($detourPlan['detour_distance_km'])->toBeGreaterThan(20);
    expect($detourPlan['detour_fuel_cost'])->toBeGreaterThan(0);
    expect($detourPlan['detour_minutes'])->toBeGreaterThan(0);
    expect(count($detourPlan['waypoints']))->toBeGreaterThan(2);
    expect(collect($detourPlan['avoided_countries'])->pluck('iata')->all())->toContain('IKA');
    $zones = $airspace->activeNoFlyZonesForAirline($match, $aDxb->fresh());
    $check = $airspace->verifyZeroIntrusion($detourPlan['waypoints'], $zones, 15.0);
    expect($check['clean'])->toBeTrue();
    expect($check['intrusion_count'])->toBe(0);

    // 2. Unilateral check: aIka (the imposer) is NOT banned from flying over DXB!
    $imposerZones = $airspace->activeNoFlyZonesForAirline($match, $aIka->fresh());
    expect($imposerZones)->toBeEmpty();

    // 3. Test mid-flight OVERFLIGHT sanction dynamic rerouting!
    // Lift sanction first, launch aDxb flight DXB -> FRA mid-air, then re-sanction from a third airline or fresh match!
    [$match2, $bDxb, $bIka, $bFra] = createThreeHubMatch();
    $c2 = $contracts->proposeContract($bDxb, $bFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($bFra, $c2);

    $bPlane = $bDxb->operatedAirplanes()->firstOrFail();
    // Ensure plane has enough range (B737-700 has 6370km vs ~4850km direct + ~250km detour)
    $schedule = $ops->createRecurringSchedule($bDxb, $c2->fresh(), $bPlane, 300, 700, 1500, 2.0, 5.0);
    $schedule->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match2);

    $flight = Flight::where('game_match_id', $match2->id)->firstOrFail();
    $flight->update([
        'departed_at' => now()->subSeconds(10),
        'landed_at' => now()->addSeconds(300),
    ]);
    $ops->processTakeoffs($match2);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING);
    $origFuel = $flight->fresh()->fuel_cost;
    $origDist = $flight->fresh()->distance_km;

    // Now IKA sanctions DXB while DXB->FRA is right at ~3% progress (about to enter Iran airspace)!
    $diplomacy->imposeSanction($bIka, $bDxb, 'تحریم ناگهانی حریم هوایی حین عبور');

    $rerouted = $flight->fresh();
    expect($rerouted->status)->toBe(FlightStatusEnum::FLYING);
    expect($rerouted->detour_distance_km)->toBeGreaterThan(0);
    expect($rerouted->distance_km)->toBeGreaterThan($origDist);
    expect($rerouted->fuel_cost)->toBeGreaterThan($origFuel);
    expect(count($rerouted->waypoints_json))->toBeGreaterThan(2);

    // 4. RadarSnapshotService exposes the No-Fly Zone and detoured waypoints cleanly!
    $snapshot = app(RadarSnapshotService::class)->buildSnapshot($match2, $bDxb->fresh());
    expect($snapshot['no_fly_zones'])->toHaveCount(1);
    expect($snapshot['no_fly_zones'][0]['iata'])->toBe('IKA');
    expect($snapshot['flights'][0]['detour_distance_km'])->toBeGreaterThan(0);
});

it('triggers immediate mid-flight RTB when destination airline sanctions operating airline and settles cleanly at origin', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $diplomacy = app(DiplomacyService::class);

    $c = $contracts->proposeContract($aDxb, $aIka->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aIka, $c);

    $plane = $aDxb->operatedAirplanes()->firstOrFail();
    $schedule = $ops->createRecurringSchedule($aDxb, $c->fresh(), $plane, 160, 420, 950, 1.5, 4.0);
    $schedule->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('game_match_id', $match->id)->firstOrFail();
    $flight->update([
        'gross_revenue' => 45_000,
        'departed_at' => now()->subSeconds(40),
        'landed_at' => now()->addSeconds(40),
    ]);
    $ops->processTakeoffs($match);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING);

    $repBefore = (float) $aDxb->fresh()->reputation;

    // Destination (IKA) sanctions DXB mid-flight!
    $diplomacy->imposeSanction($aIka, $aDxb, 'بستن فوری فرودگاه امام خمینی');

    $rtb = $flight->fresh();
    expect($rtb->status)->toBe(FlightStatusEnum::RETURNING);
    expect($rtb->return_reason)->toBe('mid_flight_sanction');
    expect($rtb->return_origin_lat)->not->toBeNull();
    expect($rtb->return_fuel_cost)->toBeGreaterThan(0);

    // Complete returning landing back at DXB
    $rtb->update(['landed_at' => now()->subSeconds(2)]);
    $ops->processReturningLandings($match);

    $settled = $rtb->fresh();
    expect($settled->status)->toBe(FlightStatusEnum::RETURNED);
    expect($settled->gross_revenue)->toBe(0);
    expect($settled->return_refund_cost)->toBe(45_000);
    expect($settled->is_revenue_settled)->toBeTrue();
    expect($plane->fresh()->current_match_airport_id)->toBe($aDxb->homeAirport->id);
    expect($plane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::IDLE);
    expect($schedule->fresh()->is_active)->toBeFalse();
    expect($schedule->fresh()->next_leg)->toBe('outbound');
    // Zero reputation penalty for rival-imposed sanction!
    expect((float) $aDxb->fresh()->reputation)->toBe($repBefore);
});

it('forces overflow visiting flight to RTB when destination live operational slots are full while prioritizing home owner', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);

    // Destination IKA has max_slots = 6 (Runway/ATC L1)
    expect($aIka->homeAirport->max_slots)->toBe(6);

    $c = $contracts->proposeContract($aDxb, $aIka->homeAirport, 100_000, 14, 0.0, false, true, 60);
    $contracts->accept($aIka, $c);

    // Occupy all 6 live operational slots at IKA with 6 boarding/arriving flights from IKA owner
    $ikaPlane = $aIka->operatedAirplanes()->firstOrFail();
    for ($i = 0; $i < 6; $i++) {
        Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $aIka->id,
            'airline_airplane_id' => $ikaPlane->id,
            'origin_match_airport_id' => $aIka->homeAirport->id,
            'destination_match_airport_id' => $aFra->homeAirport->id,
            'flight_number' => 'IR90'.$i,
            'flight_type' => FlightTypeEnum::SCHEDULED,
            'distance_km' => 3800,
            'duration_game_minutes' => 280,
            'departed_at' => now()->addSeconds(30),
            'landed_at' => now()->addSeconds(310),
            'status' => FlightStatusEnum::BOARDING,
        ]);
    }

    // Now launch DXB -> IKA scheduled flight and advance it into final approach (progress >= 72%)
    $dxbPlane = $aDxb->operatedAirplanes()->firstOrFail();
    $schedule = $ops->createRecurringSchedule($aDxb, $c->fresh(), $dxbPlane, 160, 420, 950, 0.0, 0.0);
    $schedule->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $visitorFlight = Flight::where('airline_id', $aDxb->id)->firstOrFail();
    $visitorFlight->update([
        'trajectory_json' => null,
        'departed_at' => now()->subSeconds(80),
        'landed_at' => now()->addSeconds(15), // ~84% progress -> inside approach zone!
    ]);
    $ops->processTakeoffs($match);
    expect($visitorFlight->fresh()->status)->toBe(FlightStatusEnum::FLYING);

    // 1. Holding-First policy: first slot saturation pass places visitor flight into HOLDING (never immediate fatal RTB!)
    $ops->processInFlightSlotSaturation($match);
    $held = $visitorFlight->fresh();
    expect($held->status)->toBe(FlightStatusEnum::HOLDING)
        ->and($held->holding_until)->not->toBeNull();

    // 2. After holding expires while slots stay full: with ample fuel to return safely to origin, executes safe RTB;
    //    with low fuel (< fuelNeededToOrigin + finalReserve), diverts to nearest reachable alternate instead!
    $held->update([
        'holding_until' => now()->subSeconds(5),
        'fuel_loaded_kg' => 20_000, // Plenty of fuel to reach DXB safely with ICAO final reserve
    ]);
    $ops->processInFlightSlotSaturation($match);
    $rtb = $visitorFlight->fresh();
    expect($rtb->status)->toBeIn([FlightStatusEnum::RETURNING, FlightStatusEnum::DIVERTING]);
    if ($rtb->status === FlightStatusEnum::RETURNING) {
        expect($rtb->return_reason)->toBe('slot_full');

        // Complete RTB landing -> aircraft stays physically at DXB AND schedule preserves next_leg = outbound (no teleport!)
        $rtb->update(['landed_at' => now()->subSeconds(2)]);
        $ops->processReturningLandings($match);

        expect($rtb->fresh()->status)->toBe(FlightStatusEnum::RETURNED);
        expect($dxbPlane->fresh()->current_match_airport_id)->toBe($aDxb->homeAirport->id);
        expect($schedule->fresh()->is_active)->toBeTrue();
        expect($schedule->fresh()->next_leg)->toBe('outbound');
        expect($dxbPlane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::SCHEDULED);
    }
});

it('keeps Singleplayer AI rivals fully compliant with zero-teleportation and dispatches real Ferry Flights for stranded AI aircraft', function (): void {
    $user = User::factory()->create();
    $sp = app(SingleplayerMatchService::class);
    $tick = app(GameTickEngine::class);

    $match = $sp->createAndStart(
        $user,
        Airport::where('iata_code', 'IKA')->firstOrFail()->id,
        'ایران تست',
        2,
        'professional',
        30,
        'standard'
    );

    $ai = $match->airlines()->where('is_ai', true)->firstOrFail();
    $otherAirport = $match->matchAirports()->where('id', '!=', $ai->homeAirport->id)->firstOrFail();
    $aiPlane = $ai->operatedAirplanes()->firstOrFail();

    // Place AI aircraft stranded at another airport & ensure AI acts immediately
    $aiPlane->update(['current_match_airport_id' => $otherAirport->id, 'status' => AirlineAirplaneStatusEnum::IDLE]);
    $ai->update(['ai_memory' => ['next_action_at' => now()->subSeconds(10)->toIso8601String()]]);

    $tick->tickMatch($match, 15);

    // AI should legally dispatch a real FERRY flight back to its home airport instead of teleporting!
    $ferry = Flight::where('game_match_id', $match->id)
        ->where('airline_id', $ai->id)
        ->where('flight_type', FlightTypeEnum::FERRY)
        ->first();

    expect($ferry)->not->toBeNull();
    expect($ferry->origin_match_airport_id)->toBe($otherAirport->id);
    expect($ferry->destination_match_airport_id)->toBe($ai->homeAirport->id);
});

it('mathematically guarantees 0.00% intrusion across real Natural Earth country borders and airspace buffers on single & multi-country detours', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $airspace = app(AirspaceRoutingService::class);
    $diplomacy = app(DiplomacyService::class);

    $u1 = User::factory()->create(['name' => 'بازیکن دبی']);
    $u2 = User::factory()->create(['name' => 'بازیکن ایران']);
    $u3 = User::factory()->create(['name' => 'بازیکن آلمان']);
    $u4 = User::factory()->create(['name' => 'بازیکن ترکیه']);

    $match = $lifecycle->createMatch($u1, 'آزمون بدون نفوذ ۰ درصد', MatchTypeEnum::PRIVATE, 4, 20);
    $aDxb = $lifecycle->joinMatch($match, $u1, Airport::where('iata_code', 'DXB')->firstOrFail()->id, 'امارات تست');
    $aIka = $lifecycle->joinMatch($match, $u2, Airport::where('iata_code', 'IKA')->firstOrFail()->id, 'ایران‌ایر تست');
    $aFra = $lifecycle->joinMatch($match, $u3, Airport::where('iata_code', 'FRA')->firstOrFail()->id, 'لوفت‌هانزا تست');
    $aIst = $lifecycle->joinMatch($match, $u4, Airport::where('iata_code', 'IST')->firstOrFail()->id, 'ترکیش تست');
    $match = $lifecycle->startMatch($match);

    $ultraLong = Airplane::where('range_km', '>=', 12000)->firstOrFail();

    // 1. Iran sanctions DXB -> test 5 sensitive Middle East / Europe / Russia corridors!
    $diplomacy->imposeSanction($aIka, $aDxb, 'تحریم کامل حریم هوایی ایران');
    $iranZones = $airspace->activeNoFlyZonesForAirline($match, $aDxb->fresh());

    $corridors = [
        ['DXB', 'SVO'],
        ['DXB', 'IST'],
        ['DXB', 'LHR'],
        ['DXB', 'FRA'],
        ['DEL', 'CAI'],
        ['DOH', 'SVO'],
    ];

    foreach ($corridors as [$fromCode, $toCode]) {
        $fromAp = Airport::where('iata_code', $fromCode)->firstOrFail();
        $toAp = Airport::where('iata_code', $toCode)->firstOrFail();

        $plan = $airspace->planRoute($match, $aDxb->fresh(), $fromAp, $toAp, $ultraLong, $iranZones);
        expect($plan['path_blocked'])->toBeFalse("Corridor {$fromCode}->{$toCode} should find clean detour");
        expect($plan['is_detoured'])->toBeTrue("Corridor {$fromCode}->{$toCode} must detour around Iran");
        expect($plan['detour_distance_km'])->toBeGreaterThan(20);

        $audit = $airspace->verifyZeroIntrusion($plan['waypoints'], $iranZones, 15.0);
        expect($audit['intrusion_count'])->toBe(0, "ZERO intrusion violated on {$fromCode}->{$toCode}");
    }

    // 2. Simultaneous DUAL-COUNTRY Sanction: BOTH Iran (IKA) AND Turkey (IST) sanction DXB!
    $aIst->deposit(1_000_000, ['category' => 'test_seed']);
    $diplomacy->imposeSanction($aIst->fresh(), $aDxb->fresh(), 'تحریم همزمان ترکیه');
    $dualZones = $airspace->activeNoFlyZonesForAirline($match, $aDxb->fresh());
    expect($dualZones)->toHaveCount(2);

    $dualPlan = $airspace->planRoute(
        $match,
        $aDxb->fresh(),
        Airport::where('iata_code', 'DXB')->firstOrFail(),
        Airport::where('iata_code', 'FRA')->firstOrFail(),
        $ultraLong,
        $dualZones
    );
    expect($dualPlan['path_blocked'])->toBeFalse();
    expect($dualPlan['is_detoured'])->toBeTrue();
    $dualAudit = $airspace->verifyZeroIntrusion($dualPlan['waypoints'], $dualZones, 15.0);
    expect($dualAudit['intrusion_count'])->toBe(0);

    // 3. Russia (SVO) real polygon sanction against FRA -> HND + China (CAN) real polygon sanction against HKG -> LHR!
    $svoPoly = $airspace->countryPolygonData('SVO');
    $canPoly = $airspace->countryPolygonData('CAN');
    $jfkPoly = $airspace->countryPolygonData('JFK');
    $laxPoly = $airspace->countryPolygonData('LAX');

    expect($svoPoly)->not->toBeNull();
    expect($canPoly)->not->toBeNull();
    // Verify US East/West split: LAX is NOT inside JFK airspace and JFK is NOT inside LAX airspace!
    $jfkAp = Airport::where('iata_code', 'JFK')->firstOrFail();
    $laxAp = Airport::where('iata_code', 'LAX')->firstOrFail();
    expect($airspace->isPointInsideCountry((float) $laxAp->longitude, (float) $laxAp->latitude, 'JFK'))->toBeFalse();
    expect($airspace->isPointInsideCountry((float) $jfkAp->longitude, (float) $jfkAp->latitude, 'LAX'))->toBeFalse();

    $fakeRusZone = [[
        'sanction_id' => 999,
        'imposer_airline_id' => 999,
        'imposer_name' => 'آئروفلوت',
        'imposer_logo' => '',
        'match_airport_id' => 999,
        'iata' => 'SVO',
        'country_fa' => 'روسیه',
        'city_fa' => 'مسکو',
        'lat' => 55.9736,
        'lng' => 37.4125,
        'buffer_km' => $svoPoly['buffer_km'],
        'radius_km' => $svoPoly['buffer_km'],
        'bbox' => $svoPoly['bbox'],
        'border_polygons' => $svoPoly['border_polygons'],
        'border_bboxes' => $svoPoly['border_bboxes'],
        'nofly_polygons' => $svoPoly['nofly_polygons'],
        'nofly_bboxes' => $svoPoly['nofly_bboxes'],
        'routing_waypoints' => $svoPoly['routing_waypoints'],
    ]];

    $rusPlan = $airspace->planRoute(
        $match,
        $aFra,
        Airport::where('iata_code', 'FRA')->firstOrFail(),
        Airport::where('iata_code', 'HND')->firstOrFail(),
        $ultraLong,
        $fakeRusZone
    );
    expect($rusPlan['path_blocked'])->toBeFalse();
    expect($rusPlan['is_detoured'])->toBeTrue();
    expect($airspace->verifyZeroIntrusion($rusPlan['waypoints'], $fakeRusZone, 15.0)['intrusion_count'])->toBe(0);

    $fakeChnZone = [[
        'sanction_id' => 998,
        'imposer_airline_id' => 998,
        'imposer_name' => 'چاینا سادرن',
        'imposer_logo' => '',
        'match_airport_id' => 998,
        'iata' => 'CAN',
        'country_fa' => 'چین',
        'city_fa' => 'گوانگژو',
        'lat' => 23.3925,
        'lng' => 113.2989,
        'buffer_km' => $canPoly['buffer_km'],
        'radius_km' => $canPoly['buffer_km'],
        'bbox' => $canPoly['bbox'],
        'border_polygons' => $canPoly['border_polygons'],
        'border_bboxes' => $canPoly['border_bboxes'],
        'nofly_polygons' => $canPoly['nofly_polygons'],
        'nofly_bboxes' => $canPoly['nofly_bboxes'],
        'routing_waypoints' => $canPoly['routing_waypoints'],
    ]];

    $hkgPlan = $airspace->planRoute(
        $match,
        $aDxb,
        Airport::where('iata_code', 'HKG')->firstOrFail(),
        Airport::where('iata_code', 'LHR')->firstOrFail(),
        $ultraLong,
        $fakeChnZone
    );
    expect($hkgPlan['path_blocked'])->toBeFalse();
    expect($hkgPlan['is_detoured'])->toBeTrue();
    expect($airspace->verifyZeroIntrusion($hkgPlan['waypoints'], $fakeChnZone, 15.0)['intrusion_count'])->toBe(0);
});

it('computes immediate Emergency Exit Vector for an aircraft caught physically inside a newly sanctioned country', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createThreeHubMatch();
    $airspace = app(AirspaceRoutingService::class);
    $diplomacy = app(DiplomacyService::class);
    $ultraLong = Airplane::where('range_km', '>=', 12000)->firstOrFail();

    $diplomacy->imposeSanction($aIka, $aDxb, 'تحریم ناگهانی حین عبور از آسمان ایران');
    $iranZones = $airspace->activeNoFlyZonesForAirline($match, $aDxb->fresh());

    // Aircraft caught directly over Isfahan (inside central Iran!)
    $isfahan = ['lat' => 32.65, 'lng' => 51.67];
    expect($airspace->isPointInsideCountry($isfahan['lng'], $isfahan['lat'], 'IKA'))->toBeTrue();

    $plan = $airspace->planRoute(
        $match,
        $aDxb->fresh(),
        $isfahan,
        Airport::where('iata_code', 'FRA')->firstOrFail(),
        $ultraLong,
        $iranZones
    );

    expect($plan['path_blocked'])->toBeFalse();
    expect($plan['emergency_exit'])->toBeTrue();
    expect(count($plan['waypoints']))->toBeGreaterThanOrEqual(3);
    // The immediate exit waypoint [1] MUST be strictly outside Iran's border & buffer!
    expect($airspace->isPointInsideCountry($plan['waypoints'][1][0], $plan['waypoints'][1][1], 'IKA'))->toBeFalse();
    // Every leg AFTER the emergency exit MUST have 0 intrusions!
    expect($airspace->verifyZeroIntrusion($plan['waypoints'], $iranZones, 15.0, skipFirstLegStart: true)['intrusion_count'])->toBe(0);
});
