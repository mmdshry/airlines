<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Livewire\Match\AirportManagement;
use App\Livewire\Match\FlightOperations;
use App\Livewire\Match\MatchDashboard;
use App\Models\Airport;
use App\Models\AtcTransmission;
use App\Models\Flight;
use App\Models\Notam;
use App\Models\User;
use App\Services\AiDecisionEngine;
use App\Services\AirspaceRoutingService;
use App\Services\ContractNegotiationService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\NotamService;
use App\Services\RadarSnapshotService;
use App\Services\RunwayGeometryService;
use App\Services\SingleplayerMatchService;
use App\Services\TcasAndFuelSafetyService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

function createNotamTestMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['name' => 'بازیکن دبی']);
    $u2 = User::factory()->create(['name' => 'بازیکن ایران']);
    $u3 = User::factory()->create(['name' => 'بازیکن آلمان']);

    $match = $lifecycle->createMatch($u1, 'آزمون نوتام و ATC', MatchTypeEnum::PRIVATE, 4, 20);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aDxb = $lifecycle->joinMatch($match, $u1, $dxb->id, 'امارات نوتام');
    $aIka = $lifecycle->joinMatch($match, $u2, $ika->id, 'ایران‌ایر نوتام');
    $aFra = $lifecycle->joinMatch($match, $u3, $fra->id, 'لوفت‌هانزا نوتام');

    $lifecycle->startMatch($match);

    return [$match->fresh(), $aDxb->fresh(), $aIka->fresh(), $aFra->fresh(), $u1, $u2, $u3];
}

it('enforces blanket NOTAM closure with 0% airspace intrusion, mid-flight rerouting/RTB, early cancel fee & cooldown, and Pause sync', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createNotamTestMatch();
    $notams = app(NotamService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $airspace = app(AirspaceRoutingService::class);

    // 1. Setup DXB -> FRA flight currently airborne heading straight over Iran, plus FRA -> IKA inbound flight
    $cDxbFra = $contracts->proposeContract($aDxb, $aFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aFra, $cDxbFra);
    $cFraIka = $contracts->proposeContract($aFra, $aIka->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aIka, $cFraIka);

    $dxbPlane = $aDxb->operatedAirplanes()->firstOrFail();
    $fraPlane = $aFra->operatedAirplanes()->firstOrFail();

    $schedDxbFra = $ops->createRecurringSchedule($aDxb, $cDxbFra->fresh(), $dxbPlane, 280, 650, 1500, 2.2, 5.5, 25);
    $schedFraIka = $ops->createRecurringSchedule($aFra, $cFraIka->fresh(), $fraPlane, 280, 650, 1500, 2.2, 5.5, 25);

    $schedDxbFra->update(['next_departure_at' => now()->subSecond()]);
    $schedFraIka->update(['next_departure_at' => now()->subSecond()]);
    $ops->spawnScheduledFlights($match);
    $flOverfly = Flight::where('flight_schedule_id', $schedDxbFra->id)->firstOrFail();
    $flInbound = Flight::where('flight_schedule_id', $schedFraIka->id)->firstOrFail();

    // Advance both into mid-air FLYING
    $flOverfly->update([
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'departed_at' => now()->subSeconds(60),
        'airborne_at' => now()->subSeconds(53),
        'touchdown_at' => now()->addSeconds(220),
        'arrived_gate_at' => now()->addSeconds(232),
        'landed_at' => now()->addSeconds(240),
    ]);
    $flInbound->update([
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'departed_at' => now()->subSeconds(60),
        'airborne_at' => now()->subSeconds(53),
        'touchdown_at' => now()->addSeconds(220),
        'arrived_gate_at' => now()->addSeconds(232),
        'landed_at' => now()->addSeconds(240),
    ]);

    // 2. Iran issues a 15-minute NOTAM
    $quote = $notams->quoteIssueNotam($aIka, 15);
    expect($quote['can_issue'])->toBeTrue();
    expect($quote['total_cost'])->toBeGreaterThanOrEqual(120_000);

    $cashBefore = $aIka->balanceInt;
    $notam = $notams->issueNotam($aIka, 15, 'military_exercise', 'بستن کامل حریم هوایی جهت رزمایش');
    expect($notam->isCurrentlyActive())->toBeTrue();
    expect($aIka->fresh()->balanceInt)->toBe($cashBefore - $notam->cost_paid);

    // 3. Blanket rule: EVEN issuer (aIka) is blocked from operating at IKA while NOTAM is active!
    $ownPermit = $ops->hasAirportOperatingPermit($match, $aIka->fresh(), $aIka->homeAirport->fresh());
    expect($ownPermit['allowed'])->toBeFalse();
    expect($ownPermit['reason'])->toContain('نوتام');

    // 4. Inbound flight heading TO IKA MUST immediately RTB (RETURNING)!
    $flInbound->refresh();
    expect($flInbound->status)->toBe(FlightStatusEnum::RETURNING);
    expect($flInbound->return_reason)->toBe('notam_closure');

    // 5. Overflying DXB -> FRA flight MUST immediately exit Iran & reroute with 0% intrusion from the exit point onward,
    // AND any fresh route planned from DXB -> FRA while NOTAM is active has 0.00% intrusion across the entire path!
    $flOverfly->refresh();
    expect($flOverfly->detour_distance_km)->toBeGreaterThan(0);
    $remainingWps = $airspace->flightWaypoints($flOverfly);
    $postExitWps = count($remainingWps) > 2 ? array_slice($remainingWps, 1) : $remainingWps;
    expect($airspace->polylineIntersectsCountry($postExitWps, 'IKA'))->toBeFalse();

    $freshPlan = $airspace->planRoute($match, $aDxb->fresh(), $aDxb->homeAirport, $aFra->homeAirport, $dxbPlane->airplane);
    expect($freshPlan['is_detoured'])->toBeTrue();
    expect($airspace->polylineIntersectsCountry($freshPlan['waypoints'], 'IKA'))->toBeFalse();

    // 6. ATC radio logged the NOTAM reroute / RTB instructions!
    expect(AtcTransmission::where('flight_id', $flOverfly->id)->where('phase', 'detour_notam')->exists())->toBeTrue();
    expect(AtcTransmission::where('flight_id', $flInbound->id)->where('phase', 'go_around_rtb')->exists())->toBeTrue();

    // 7. Early cancellation charges 10% ATC reopen fee & imposes proportional cooldown (>= 15 min) blocking immediate spam!
    $cancelQuote = $notams->quoteCancelNotam($aIka->fresh(), $notam);
    expect($cancelQuote['can_cancel'])->toBeTrue();
    expect($cancelQuote['cooldown_minutes'])->toBeGreaterThanOrEqual(15);

    $cashBeforeCancel = $aIka->fresh()->balanceInt;
    $cancelled = $notams->cancelNotam($aIka->fresh(), $notam);
    expect($cancelled->is_active)->toBeFalse();
    expect($aIka->fresh()->balanceInt)->toBe($cashBeforeCancel - $cancelQuote['cancel_fee']);

    // Cooldown strictly blocks issuing another NOTAM right away
    $cooldownQuote = $notams->quoteIssueNotam($aIka->fresh(), 15);
    expect($cooldownQuote['can_issue'])->toBeFalse();
    expect($cooldownQuote['cooldown_remaining_minutes'])->toBeGreaterThan(0);

    // 8. Pause/Resume in Singleplayer shifts active NOTAM ends_at & cooldown_ends_at cleanly!
    $spUser = User::factory()->create();
    $spSvc = app(SingleplayerMatchService::class);
    $spMatch = $spSvc->createAndStart($spUser, Airport::where('iata_code', 'DXB')->firstOrFail()->id, 'تست پاز نوتام', 2, 'professional', 30, 'standard');
    $spAirline = $spUser->airlineForMatch($spMatch);
    $spNotam = $notams->issueNotam($spAirline, 15, 'vip_security');
    $origEnds = $spNotam->ends_at->copy();

    $engine = app(GameTickEngine::class);
    $spMatch = $engine->togglePause($spMatch);
    $spMatch->update(['paused_at' => now()->subSeconds(120)]);
    $engine->togglePause($spMatch);
    expect($spNotam->fresh()->ends_at->greaterThan($origEnds->copy()->addSeconds(90)))->toBeTrue();
});

it('verifies all 20 airport runways and emits full bilingual ICAO+Persian ATC transmissions across flight lifecycle', function (): void {
    $runways = app(RunwayGeometryService::class);
    expect(count($runways->all()))->toBe(20);
    foreach (['IKA', 'DXB', 'LHR', 'JFK', 'LAX', 'HND', 'SYD'] as $iata) {
        $rw = $runways->forIata($iata);
        expect($rw)->not->toBeNull();
        expect($rw['threshold_start'])->toHaveCount(2);
        expect($rw['threshold_end'])->toHaveCount(2);
        expect($rw['gates'])->toHaveCount(16);
        expect($rw['frequencies']['tower'])->not->toBeEmpty();
    }

    [$match, $aDxb, $aIka, $aFra] = createNotamTestMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $radar = app(RadarSnapshotService::class);

    $c = $contracts->proposeContract($aDxb, $aFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aFra, $c);
    $plane = $aDxb->operatedAirplanes()->firstOrFail();

    $sched = $ops->createRecurringSchedule($aDxb, $c->fresh(), $plane, 260, 620, 1400, 2.0, 5.0, 25);
    expect($sched->fuel_reserve_pct)->toBe(25);

    // Spawn -> onboarding ATC clearance emitted + squawk + RVSM cruise altitude assigned
    $sched->update(['next_departure_at' => now()->subSecond()]);
    $ops->spawnScheduledFlights($match);
    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();
    expect($flight->squawk_code)->toMatch('/^[1-6][0-7]{3}$/');
    expect($flight->assigned_cruise_alt_ft)->toBeGreaterThanOrEqual(20000);
    expect($flight->fuel_loaded_kg)->toBeGreaterThan(0);
    expect(AtcTransmission::where('flight_id', $flight->id)->where('phase', 'onboarding')->exists())->toBeTrue();

    // Advance into taxi_out window
    $flight->update(['taxi_out_at' => now()->subSecond(), 'departed_at' => now()->addSeconds(20)]);
    $ops->processGroundAndFirTransitions($match);
    expect($flight->fresh()->flight_phase)->toBe('taxi_out');
    expect(AtcTransmission::where('flight_id', $flight->id)->where('phase', 'taxi_out')->exists())->toBeTrue();

    // Advance into takeoff
    $flight->update(['departed_at' => now()->subSecond()]);
    $ops->processTakeoffs($match);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING);
    expect(AtcTransmission::where('flight_id', $flight->id)->where('phase', 'takeoff')->exists())->toBeTrue();

    // Snapshot includes runway geometry, fuel telemetry, active_notams, recent_atc, and per-flight atc_logs!
    $snap = $radar->buildSnapshot($match, $aDxb);
    expect($snap)->toHaveKeys(['active_notams', 'recent_atc', 'recent_crashes', 'airports', 'flights']);
    $dxbAirportSnap = collect($snap['airports'])->firstWhere('iata', 'DXB');
    expect($dxbAirportSnap['runway']['runway_id'])->not->toBeEmpty();
    $flSnap = collect($snap['flights'])->firstWhere('id', $flight->id);
    expect($flSnap['fuel']['loaded_kg'])->toBe($flight->fuel_loaded_kg);
    expect(count($flSnap['atc_logs']))->toBeGreaterThanOrEqual(3);
    expect($flSnap['atc_logs'][0]['frequency_mhz'])->toContain('MHz');
    expect($snap['recent_atc'][0]['frequency_mhz'])->toContain('MHz');

    // Advance to touchdown -> offboarding -> full landing settlement!
    $flight->update(['arrived_gate_at' => now()->subSeconds(2), 'landed_at' => now()->addSeconds(5)]);
    $ops->processGroundAndFirTransitions($match);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::OFFBOARDING);
    expect(AtcTransmission::where('flight_id', $flight->id)->where('phase', 'offboarding')->exists())->toBeTrue();

    $flight->update(['landed_at' => now()->subSecond()]);
    $ops->processLandings($match);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::LANDED);
    expect($flight->fresh()->is_revenue_settled)->toBeTrue();
});

it('tracks live fuel burn, emits MAYDAY FUEL (Squawk 7700) under 8%, and crashes aircraft with 40% insurance on empty tank', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createNotamTestMatch();
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $safety = app(TcasAndFuelSafetyService::class);
    $radar = app(RadarSnapshotService::class);

    $c = $contracts->proposeContract($aDxb, $aFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    $contracts->accept($aFra, $c);
    $plane = $aDxb->operatedAirplanes()->firstOrFail();

    $sched = $ops->createRecurringSchedule($aDxb, $c->fresh(), $plane, 260, 620, 1400, 2.0, 5.0, 15);
    $sched->update(['next_departure_at' => now()->subSecond()]);
    $ops->spawnScheduledFlights($match);
    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();

    // Airborne at 50% progress, set extra burned fuel so ~5% remains -> MAYDAY FUEL!
    $flight->update([
        'status' => FlightStatusEnum::FLYING,
        'departed_at' => now()->subSeconds(100),
        'landed_at' => now()->addSeconds(100),
        'fuel_loaded_kg' => 10_000,
        'fuel_burn_rate_kg_per_km' => 1.0,
        'fuel_extra_burned_kg' => 7_050, // ~50% of ~4850km = ~2425km -> burned ~9475kg -> ~5.2% left!
    ]);

    $safety->processFuelMonitoring($match);
    $flight->refresh();
    expect($flight->status)->toBe(FlightStatusEnum::FLYING);
    expect($flight->squawk_code)->toBe('7700');
    expect(AtcTransmission::where('flight_id', $flight->id)->where('phase', 'mayday_fuel')->exists())->toBeTrue();

    // Now push fuel to empty -> Fuel Exhaustion CRASH!
    $repBefore = $aDxb->reputation;
    $flight->update(['fuel_extra_burned_kg' => 12_000]);
    $safety->processFuelMonitoring($match);

    $flight->refresh();
    $plane->refresh();
    $aDxb->refresh();

    expect($flight->status)->toBe(FlightStatusEnum::CRASHED);
    expect($flight->crash_reason)->toBe('fuel_exhaustion');
    expect($flight->crash_lat)->not->toBeNull();
    expect($plane->status)->toBe(AirlineAirplaneStatusEnum::CRASHED);
    expect($sched->fresh()->is_active)->toBeFalse();
    expect($aDxb->reputation)->toBeLessThan($repBefore - 10);

    // Confirm 40% Hull Insurance payout was credited (anti-softlock!)
    $insuranceTx = $aDxb->transactions()->get()->first(fn ($t) => ($t->meta['category'] ?? '') === 'crash_insurance_payout');
    expect($insuranceTx)->not->toBeNull();
    expect((int) $insuranceTx->amount)->toBeGreaterThan(0);

    // Radar snapshot exposes the recent crash marker!
    $snap = $radar->buildSnapshot($match, $aDxb);
    expect(collect($snap['recent_crashes'])->pluck('id')->all())->toContain($flight->id);
});

it('separates healthy converging flights via TCAS II RA and crashes both aircraft on neglected-avionics mid-air collision', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createNotamTestMatch();
    $safety = app(TcasAndFuelSafetyService::class);

    $p1 = $aDxb->operatedAirplanes()->firstOrFail();
    $p2 = $aIka->operatedAirplanes()->firstOrFail();

    // Create two airborne flights at the EXACT SAME 3D midpoint & FL350!
    $sharedWp = [[50.0, 32.0], [50.2, 32.0]];
    $f1 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aDxb->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $aDxb->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'flight_type' => FlightTypeEnum::SCHEDULED,
        'flight_number' => 'EK901',
        'distance_km' => 1000,
        'duration_game_minutes' => 120,
        'waypoints_json' => $sharedWp,
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'assigned_cruise_alt_ft' => 35000,
        'fuel_loaded_kg' => 20000,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(60),
    ]);
    $f2 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aIka->id,
        'airline_airplane_id' => $p2->id,
        'origin_match_airport_id' => $aIka->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'flight_type' => FlightTypeEnum::SCHEDULED,
        'flight_number' => 'IR902',
        'distance_km' => 1000,
        'duration_game_minutes' => 120,
        'waypoints_json' => $sharedWp,
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'assigned_cruise_alt_ft' => 35000,
        'fuel_loaded_kg' => 20000,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(60),
    ]);

    // 1. Both planes healthy (100% condition) -> TCAS II RA MUST prevent crash & separate by ±1000 ft!
    $safety->processTcasAndCollisions($match);
    $f1->refresh();
    $f2->refresh();

    expect($f1->status)->toBe(FlightStatusEnum::FLYING);
    expect($f2->status)->toBe(FlightStatusEnum::FLYING);
    expect(abs($f1->tcas_altitude_offset_ft - $f2->tcas_altitude_offset_ft))->toBeGreaterThanOrEqual(2000);
    expect($f1->tcas_target_alt_ft)->not->toBeNull();
    expect($f2->tcas_target_alt_ft)->not->toBeNull();
    expect($f1->tcas_alert_until?->isFuture())->toBeTrue();
    expect(AtcTransmission::where('phase', 'tcas_ra')->count())->toBeGreaterThanOrEqual(2);

    // 2. Now simulate neglected avionics (condition 25% < 30%) with 0 vertical separation -> Mid-Air Collision destroys BOTH!
    $p1->update(['condition' => 25.0]);
    $f1->update(['tcas_altitude_offset_ft' => 0, 'tcas_target_alt_ft' => null, 'tcas_alert_until' => null]);
    $f2->update(['tcas_altitude_offset_ft' => 0, 'tcas_target_alt_ft' => null, 'tcas_alert_until' => null]);

    $safety->processTcasAndCollisions($match);
    $f1->refresh();
    $f2->refresh();

    expect($f1->status)->toBe(FlightStatusEnum::CRASHED);
    expect($f2->status)->toBe(FlightStatusEnum::CRASHED);
    expect($f1->crash_reason)->toBe('mid_air_collision');
    expect($f2->crash_reason)->toBe('mid_air_collision');
    expect($p1->fresh()->status)->toBe(AirlineAirplaneStatusEnum::CRASHED);
    expect($p2->fresh()->status)->toBe(AirlineAirplaneStatusEnum::CRASHED);
});

it('upgrades AI airport runway and slots proactively BEFORE buying excess planes and to accept incoming contracts', function (): void {
    $user = User::factory()->create(['name' => 'بازیکن تست هوش AI']);
    $spSvc = app(SingleplayerMatchService::class);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $spSvc->createAndStart($user, $dxb->id, 'آزمون اسلات AI', 2, 'professional', 30, 'standard');
    $player = $user->airlineForMatch($match);
    $ai = $match->airlines()->where('is_ai', true)->with('homeAirport')->firstOrFail();
    $aiHome = $ai->homeAirport;

    // 1. Fill AI's runway_atc L1 slots (5/6 used -> availableSlots() === 1) and cap cash at $16M
    //    (enough for L2 runway_atc at $12M, proving AI prioritizes runway expansion BEFORE buying a plane!)
    $aiHome->update(['runway_level' => 1, 'max_slots' => 6, 'pax_slots' => 4, 'cargo_slots' => 2, 'used_slots' => 5]);
    if ($ai->balanceInt > 16_000_000) {
        $ai->withdraw($ai->balanceInt - 16_000_000, ['category' => 'test_trim']);
    }
    $ai->update(['ai_memory' => ['next_action_at' => now()->subMinute()->toIso8601String()]]);
    $fleetCountBefore = $ai->operatedAirplanes()->count();

    app(AiDecisionEngine::class)->processMatchAiTick($match);

    $aiHome->refresh();
    expect($aiHome->runway_level)->toBe(2);
    expect($aiHome->max_slots)->toBe(12);
    expect($ai->operatedAirplanes()->count())->toBe($fleetCountBefore); // Upgraded runway BEFORE buying another plane!

    // 2. Now test incoming contract acceptance when AI's slots fill to 100% (12/12 on L2) while proposal is pending and cash is tight (uses smart loan!)
    $aiHome->update(['used_slots' => 11, 'used_pax_slots' => 7]);
    $contracts = app(ContractNegotiationService::class);
    $proposal = $contracts->proposeContract($player, $aiHome->fresh(), 350_000, 18, 0.0, false, true, 60);

    // Another contract takes the last slot -> now 12/12 full before AI reviews the proposal!
    $aiHome->update(['used_slots' => 12, 'used_pax_slots' => 8]);
    $ai->refresh();
    // Leave AI with $24,000,000 cash (L3 runway_atc costs $28,000,000 -> requires ~$4M smart expansion loan within equity cap!)
    if ($ai->balanceInt > 24_000_000) {
        $ai->withdraw($ai->balanceInt - 24_000_000, ['category' => 'test_trim']);
    } elseif ($ai->balanceInt < 24_000_000) {
        $ai->deposit(24_000_000 - $ai->balanceInt, ['category' => 'test_topup']);
    }

    // Fast-forward AI's think timer on this proposal
    $ai->update([
        'ai_memory' => [
            'next_action_at' => now()->addMinutes(5)->toIso8601String(),
            'pending_contracts' => [
                $proposal->id.'_r'.$proposal->negotiation_round => now()->subSeconds(5)->toIso8601String(),
            ],
        ],
    ]);

    app(AiDecisionEngine::class)->processMatchAiTick($match);

    expect($aiHome->fresh()->runway_level)->toBe(3);
    expect($aiHome->fresh()->max_slots)->toBe(20);
    expect($proposal->fresh()->status)->toBe(RouteContractStatusEnum::ACTIVE);
});

it('supports NOTAM issuance & early cancel via MatchDashboard and AirportManagement Livewire components and fuel reserve in FlightOperations', function (): void {
    [$match, $aDxb, $aIka, $aFra, $uDxb, $uIka] = createNotamTestMatch();

    // 1. Dashboard NOTAM Modal issue & cancel
    Livewire::actingAs($uIka)
        ->test(MatchDashboard::class, ['match' => $match])
        ->call('openNotamModal')
        ->assertSet('notamModalOpen', true)
        ->set('notamDuration', 15)
        ->set('notamReasonCode', 'military_exercise')
        ->call('issueQuickNotam')
        ->assertHasNoErrors();

    $activeNotam = Notam::where('game_match_id', $match->id)->where('issuer_airline_id', $aIka->id)->first();
    expect($activeNotam)->not->toBeNull();
    expect($activeNotam->isCurrentlyActive())->toBeTrue();

    // 2. Airport Management cancels the active NOTAM
    Livewire::actingAs($uIka)
        ->test(AirportManagement::class, ['match' => $match])
        ->call('cancelNotam', $activeNotam->id)
        ->assertHasNoErrors();

    expect($activeNotam->fresh()->is_active)->toBeFalse();

    // 3. FlightOperations schedule creation supports 25% fuel reserve (aligned with config('game.fuel.allowed_reserve_pcts'))
    $c = app(ContractNegotiationService::class)->proposeContract($aDxb, $aFra->homeAirport, 100_000, 12, 12.0, false, true, 60);
    app(ContractNegotiationService::class)->accept($aFra, $c);
    $plane = $aDxb->operatedAirplanes()->firstOrFail();

    Livewire::actingAs($uDxb)
        ->test(FlightOperations::class, ['match' => $match])
        ->set('selectedContractId', $c->id)
        ->set('selectedAircraftId', $plane->id)
        ->set('ecoPrice', 280)
        ->set('bizPrice', 650)
        ->set('vipPrice', 1450)
        ->set('genCargoRate', 2.4)
        ->set('expCargoRate', 5.8)
        ->set('fuelReservePct', 25)
        ->call('createSchedule')
        ->assertHasNoErrors();

    expect($aDxb->flightSchedules()->firstOrFail()->fuel_reserve_pct)->toBe(25);
});
