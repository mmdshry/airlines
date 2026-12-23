<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcRequest;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use App\Services\RunwayGeometryService;
use App\Services\SingleplayerMatchService;
use App\Services\TrajectoryBuilderService;
use App\Services\TrajectoryEvaluator;
use App\Services\WeatherAndWindService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

test('WeatherAndWindService generates deterministic METARs for 20 hubs and 77 diversion airports, Jetstream JFK<->LHR asymmetry, and wind-driven active runway', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $weather = app(WeatherAndWindService::class);
    $runways = app(RunwayGeometryService::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $jfk = Airport::where('iata_code', 'JFK')->firstOrFail();
    $lhr = Airport::where('iata_code', 'LHR')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست هواشناسی', MatchTypeEnum::PRIVATE, 4, 20);
    $lifecycle->joinMatch($match, $u1, $jfk->id);
    $lifecycle->joinMatch($match, $u2, $lhr->id);
    $match = $lifecycle->startMatch($match);

    $state = $weather->ensureAndTickWeather($match, 0.25);
    expect($state->hub_metars_json)->toHaveCount(20)
        ->and($state->diversion_metars_json)->toHaveCount(77);

    $ikaMetar = $weather->getHubMetar($match, 'IKA');
    expect($ikaMetar)->toHaveKeys(['wind_dir_deg', 'wind_kts', 'visibility_m', 'surface', 'qnh_hpa', 'active_runway_id', 'raw_metar'])
        ->and($ikaMetar['qnh_hpa'])->toBeGreaterThanOrEqual(960)->toBeLessThanOrEqual(1050);

    $kef = DiversionAirport::where('iata_code', 'KEF')->firstOrFail();
    $kefMetar = $weather->getDiversionMetar($match, $kef);
    expect($kefMetar['raw_metar'])->toContain('BIKF');

    // Jetstream west-to-east asymmetry: JFK -> LHR tailwind (+), LHR -> JFK headwind (-)
    $eastboundWind = $weather->routeWindComponentKts($match, (float) $jfk->latitude, (float) $jfk->longitude, (float) $lhr->latitude, (float) $lhr->longitude, 36000);
    $westboundWind = $weather->routeWindComponentKts($match, (float) $lhr->latitude, (float) $lhr->longitude, (float) $jfk->latitude, (float) $jfk->longitude, 36000);

    expect($eastboundWind)->toBeGreaterThan(20.0)
        ->and($westboundWind)->toBeLessThan(-20.0)
        ->and($eastboundWind + $westboundWind)->toEqualWithDelta(0.0, 2.5);

    // Tailwind yields faster flight & less fuel burn than headwind!
    $b787 = Airplane::where('slug', 'boeing-787-9')->firstOrFail();
    $distKm = $geo->distanceKm($jfk, $lhr);
    $durEast = $geo->estimateFlightDurationGameMinutes($distKm, (float) $b787->speed_kmh, $eastboundWind, $b787);
    $durWest = $geo->estimateFlightDurationGameMinutes($distKm, (float) $b787->speed_kmh, $westboundWind, $b787);
    $fuelEast = $geo->estimateFuelBurnKg($b787, $distKm, $eastboundWind);
    $fuelWest = $geo->estimateFuelBurnKg($b787, $distKm, $westboundWind);

    expect($durEast)->toBeLessThan($durWest)
        ->and($fuelEast)->toBeLessThan($fuelWest);

    // Wind-driven active runway selection flips cleanly between runway_id and reciprocal_id!
    $ikaSpec = $runways->forIata('IKA');
    $primaryHdg = (float) $ikaSpec['runways'][0]['heading_a'];
    $recipHdg = (float) $ikaSpec['runways'][0]['heading_b'];

    $selA = $runways->selectActiveRunway('IKA', ['wind_dir_deg' => $primaryHdg, 'wind_kts' => 18]);
    $selB = $runways->selectActiveRunway('IKA', ['wind_dir_deg' => $recipHdg, 'wind_kts' => 18]);
    expect($selA['runway_id'])->not->toBe($selB['runway_id'])
        ->and($selA['headwind_kts'])->toBeGreaterThan(10.0)
        ->and($selB['headwind_kts'])->toBeGreaterThan(10.0);
});

test('TrajectoryBuilderService and TrajectoryEvaluator execute full 4D segment progression, arc-length speed consistency, 250kt below 10k ft, holding racetrack, and FL450/FL600 ceilings', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $builder = app(TrajectoryBuilderService::class);
    $runways = app(RunwayGeometryService::class);
    $weather = app(WeatherAndWindService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست فیزیک مسیر', MatchTypeEnum::PRIVATE, 4, 20);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $weather->ensureAndTickWeather($match);
    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();

    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a1->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $a1->homeAirport->id,
        'destination_match_airport_id' => $a2->homeAirport->id,
        'flight_number' => 'TRJ101',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1210,
        'duration_game_minutes' => 115,
        'departed_at' => now()->addSeconds(20),
        'landed_at' => now()->addSeconds(150),
        'status' => FlightStatusEnum::BOARDING,
    ]);

    $origMetar = $weather->getHubMetar($match, 'IKA');
    $destMetar = $weather->getHubMetar($match, 'DXB');
    $origRwy = $runways->selectActiveRunway('IKA', $origMetar);
    $destRwy = $runways->selectActiveRunway('DXB', $destMetar);
    $wps = [
        [(float) $ika->longitude, (float) $ika->latitude],
        [(float) $dxb->longitude, (float) $dxb->latitude],
    ];

    $traj = $builder->buildFullTrajectory($flight, $origRwy, $destRwy, $wps, $origMetar, $destMetar, 15.0, 60.0);
    $flight->update(['trajectory_json' => $traj]);

    // 1. Verify full chronological segment progression
    $phases = array_values(array_unique(array_column($traj['segments'], 'phase')));
    expect($phases)->toContain('GATE_BOARDING')
        ->toContain('PUSHBACK')
        ->toContain('TAXI_OUT')
        ->toContain('LINEUP_WAIT')
        ->toContain('TAKEOFF_ROLL')
        ->toContain('SID_CLIMB')
        ->toContain('ENROUTE_CRUISE')
        ->toContain('STAR_APPROACH')
        ->toContain('FLARE_ROLLOUT')
        ->toContain('TAXI_IN')
        ->toContain('OFFBOARDING');

    // 2. Check 250 kt restriction below 10,000 ft on low SID_CLIMB segment
    $lowClimb = collect($traj['segments'])->first(fn ($s) => $s['phase'] === 'SID_CLIMB' && (int) $s['end_alt_ft'] <= 10000);
    expect($lowClimb)->not->toBeNull();
    $midLowMs = (int) round(($lowClimb['start_ms'] + $lowClimb['end_ms']) / 2);
    $evalLow = TrajectoryEvaluator::evaluateTrajectory($traj, $midLowMs);
    expect($evalLow['alt_ft'])->toBeLessThanOrEqual(10000)
        ->and($evalLow['ias_kts'])->toBeLessThanOrEqual(255)
        ->and($evalLow['vs_fpm'])->toBeGreaterThan(300);

    // 3. Arc-length speed consistency inside ENROUTE_CRUISE: physical distance moved / game time === gs_kts!
    $cruise = collect($traj['segments'])->firstWhere('phase', 'ENROUTE_CRUISE');
    expect($cruise)->not->toBeNull();
    $tA = (int) round($cruise['start_ms'] + (($cruise['end_ms'] - $cruise['start_ms']) * 0.25));
    $tB = (int) round($cruise['start_ms'] + (($cruise['end_ms'] - $cruise['start_ms']) * 0.75));
    $sA = TrajectoryEvaluator::evaluateTrajectory($traj, $tA);
    $sB = TrajectoryEvaluator::evaluateTrajectory($traj, $tB);

    $movedKm = $sB['flown_km'] - $sA['flown_km'];
    $deltaGameHours = ((($tB - $tA) / 1000.0) * 60.0) / 3600.0;
    $impliedGsKts = ($movedKm / $deltaGameHours) / 1.852;
    expect($impliedGsKts)->toEqualWithDelta((float) $sA['gs_kts'], 20.0)
        ->and($sA['ias_kts'])->toBeLessThan($sA['tas_kts'])
        ->and($sA['mach'])->toBeGreaterThan(0.55)
        ->and(abs($sA['vs_fpm']))->toBeLessThan(200);

    // 4. STAR_APPROACH descends smoothly (negative vs_fpm)
    $star = collect($traj['segments'])->firstWhere('phase', 'STAR_APPROACH');
    $evalStar = TrajectoryEvaluator::evaluateTrajectory($traj, (int) round(($star['start_ms'] + $star['end_ms']) / 2));
    expect($evalStar['vs_fpm'])->toBeLessThan(-200);

    // 5. Holding Racetrack pattern evaluation loops smoothly with bank angle!
    $liveMid = array_merge($sA, ['at_ms' => $tA]);
    $holdTraj = $builder->insertHoldingPattern($flight, $liveMid, ['lng' => $sA['lng'], 'lat' => $sA['lat']], 20, 60.0);
    $holdSeg = collect($holdTraj['segments'])->firstWhere('phase', 'HOLDING');
    expect($holdSeg)->not->toBeNull()
        ->and($holdSeg['kind'])->toBe('holding');
    $h1 = TrajectoryEvaluator::evaluateTrajectory($holdTraj, (int) $holdSeg['start_ms'] + 1000);
    $h2 = TrajectoryEvaluator::evaluateTrajectory($holdTraj, (int) $holdSeg['start_ms'] + 6000);
    expect($h1['phase'])->toBe('HOLDING')
        ->and($h2['phase'])->toBe('HOLDING')
        ->and(TrajectoryEvaluator::haversineKm($h1['lat'], $h1['lng'], $h2['lat'], $h2['lng']))->toBeGreaterThan(0.5);

    // 6. Cruise altitude ceilings: C208 <= 10k ft, G650ER supports FL450, Concorde supports FL600 (NO FL410 cap!)
    $c208 = Airplane::where('slug', 'cessna-208-caravan')->firstOrFail();
    $g650 = Airplane::where('slug', 'gulfstream-g650er')->firstOrFail();
    $concorde = Airplane::where('slug', 'concorde')->firstOrFail();

    expect($runways->assignCruiseAltitude($c208, 90.0, 500.0))->toBeLessThanOrEqual(10000)
        ->and($runways->assignCruiseAltitude($g650, 90.0, 6000.0))->toBeGreaterThanOrEqual(43000)
        ->and($runways->assignCruiseAltitude($concorde, 90.0, 5500.0))->toBeGreaterThanOrEqual(55000);
});

test('mid-flight RTB preserves flown_history_json, setSpeedMultiplier rescales across 0.0167..4.0 with zero jump, and togglePause shifts all timers cleanly', function (): void {
    $sp = app(SingleplayerMatchService::class);
    $tick = app(GameTickEngine::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $weather = app(WeatherAndWindService::class);

    $user = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $sp->createAndStart($user, $ika->id, 'تست زمان و فیزیک', 2, 'professional', 60, 'standard');
    $player = $user->airlineForMatch($match);
    $ai = $match->airlines()->where('is_ai', true)->firstOrFail();

    // Create flight with full trajectory
    $neutralDxb = $match->matchAirports()->where('airport_id', Airport::where('iata_code', 'DXB')->value('id'))->firstOrFail();
    $c = $contracts->proposeContract($player, $neutralDxb, 100_000, 14, 0.0);
    if ($c->status->value === 'pending' && $neutralDxb->ownerAirline) {
        $c = $contracts->accept($neutralDxb->ownerAirline, $c);
    }

    $plane = $player->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($player->fresh(), $c->fresh(), $plane, 180, 480, 1100, 0, 0);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);
    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();

    // Advance flight into cruise via fastForwardMatch(40 game mins)
    $tick->fastForwardMatch($match, 40);
    $flight->refresh();
    expect($flight->status)->toBe(FlightStatusEnum::FLYING);

    // 1. setSpeedMultiplier across ALL allowed speeds (0.0167 -> 0.5 -> 2.0 -> 4.0 -> 1.0) with ZERO position jump!
    foreach ([0.0167, 0.1667, 0.5, 2.0, 4.0, 1.0] as $speed) {
        $nowSnap = now();
        $beforePos = TrajectoryEvaluator::evaluate($flight->fresh(), $nowSnap);
        $match = $tick->setSpeedMultiplier($match, $speed);
        $afterPos = TrajectoryEvaluator::evaluate($flight->fresh(), $nowSnap);

        $jumpKm = TrajectoryEvaluator::haversineKm($beforePos['lat'], $beforePos['lng'], $afterPos['lat'], $afterPos['lng']);
        expect($match->speed_multiplier)->toEqualWithDelta($speed, 0.0005)
            ->and($jumpKm)->toBeLessThan(1.0, "Position jumped {$jumpKm} km on speed switch to {$speed}");
    }

    // 2. Mid-flight RTB preserves flown_history_json (ZERO trail wipe!) & increments route_version
    $origVersion = (int) $flight->fresh()->route_version;
    $rtb = $ops->initiateReturnToOrigin($flight->fresh(), 'slot_full', 'تست حفظ مسیر طی‌شده');
    expect($rtb->status)->toBe(FlightStatusEnum::RETURNING)
        ->and((int) $rtb->route_version)->toBeGreaterThan($origVersion)
        ->and($rtb->flown_history_json)->not->toBeEmpty();

    // 3. togglePause cleanly shifts flight trajectory, en-route storm cell, pending AtcRequest, P2F timer, AND ai_memory timers!
    $wxState = $weather->ensureAndTickWeather($match);
    $stormExp = now()->addMinutes(20);
    $wxState->update([
        'enroute_storms_json' => [[
            'id' => 'storm_pause_test',
            'name_fa' => 'سلول طوفان تست',
            'lat' => 30.0,
            'lng' => 52.0,
            'radius_km' => 140,
            'severity' => 'severe',
            'expires_at' => $stormExp->toIso8601String(),
            'ends_at' => $stormExp->toIso8601String(),
        ]],
    ]);

    $atcExpiry = now()->addSeconds(25);
    $pendingAtc = AtcRequest::create([
        'game_match_id' => $match->id,
        'flight_id' => $rtb->id,
        'airline_id' => $player->id,
        'target_match_airport_id' => $player->homeAirport->id,
        'request_type' => AtcRequestTypeEnum::PRIORITY_APPROACH,
        'priority' => 2,
        'status' => AtcRequestStatusEnum::PENDING,
        'initiator' => 'player_command',
        'responder_type' => 'player_tower',
        'payload_json' => [],
        'requested_at' => now(),
        'expires_at' => $atcExpiry,
    ]);

    $p2fPlane = $ai->operatedAirplanes()->firstOrFail();
    $p2fEnd = now()->addMinutes(30);
    $p2fPlane->update([
        'status' => AirlineAirplaneStatusEnum::P2F_CONVERTING,
        'p2f_completes_at' => $p2fEnd,
    ]);

    $aiNextAt = now()->addSeconds(90);
    $ai->update(['ai_memory' => ['next_action_at' => $aiNextAt->toIso8601String()]]);

    $origFlightEndMs = (int) $rtb->fresh()->trajectory_json['end_ms'];
    $origLandedAt = $rtb->fresh()->landed_at->copy();

    // Pause, simulate 120 seconds paused, then Resume!
    $match = $tick->togglePause($match);
    $match->update(['paused_at' => now()->subSeconds(120)]);
    $match = $tick->togglePause($match);

    expect($match->is_paused)->toBeFalse()
        ->and($rtb->fresh()->landed_at->greaterThan($origLandedAt->copy()->addSeconds(100)))->toBeTrue()
        ->and((int) $rtb->fresh()->trajectory_json['end_ms'])->toBeGreaterThanOrEqual($origFlightEndMs + 100_000)
        ->and($pendingAtc->fresh()->expires_at->greaterThan($atcExpiry->copy()->addSeconds(100)))->toBeTrue()
        ->and($p2fPlane->fresh()->p2f_completes_at->greaterThan($p2fEnd->copy()->addSeconds(100)))->toBeTrue()
        ->and(Carbon::parse($wxState->fresh()->enroute_storms_json[0]['expires_at'])->greaterThan($stormExp->copy()->addSeconds(100)))->toBeTrue()
        ->and(Carbon::parse($ai->fresh()->ai_memory['next_action_at'])->greaterThan($aiNextAt->copy()->addSeconds(100)))->toBeTrue();
});
