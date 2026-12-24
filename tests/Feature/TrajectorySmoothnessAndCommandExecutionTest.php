<?php

use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcTransmission;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\AtcRequestService;
use App\Services\ContractNegotiationService;
use App\Services\EmergencyDiversionService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\RadarSnapshotService;
use App\Services\RunwayGeometryService;
use App\Services\TcasAndFuelSafetyService;
use App\Services\TrajectoryBuilderService;
use App\Services\TrajectoryEvaluator;
use App\Services\WeatherAndWindService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DiversionAirportSeeder;

function seedCatalogsForPhysicsTests(): void
{
    test()->seed(AirportSeeder::class);
    test()->seed(AirplaneSeeder::class);
    test()->seed(DiversionAirportSeeder::class);
}

/**
 * Measures heading continuity across all moving-to-moving segment boundaries,
 * ILS final alignment crab, airborne step smoothness, and zero duplicate-endpoint legs.
 *
 * @param  array<string, mixed>  $traj
 * @param  array<string, mixed>  $destRunway
 * @return array{max_boundary_snap: float, ils_crab: float, max_air_step: float, zero_len_legs: int}
 */
function measureTrajectorySmoothness(array $traj, array $destRunway): array
{
    $segments = $traj['segments'] ?? [];
    $maxBoundarySnap = 0.0;
    $maxAirStep = 0.0;
    $ilsCrab = 0.0;
    $zeroLenLegs = 0;

    $destHdg = (float) ($destRunway['heading_deg'] ?? 0.0);

    for ($i = 0; $i < count($segments); $i++) {
        $seg = $segments[$i];
        $pts = $seg['points'] ?? [];
        if (($seg['kind'] ?? '') !== 'stationary' && ($seg['kind'] ?? '') !== 'holding' && count($pts) >= 2) {
            for ($p = 0; $p < count($pts) - 1; $p++) {
                $dKm = TrajectoryEvaluator::haversineKm(
                    (float) $pts[$p][1],
                    (float) $pts[$p][0],
                    (float) $pts[$p + 1][1],
                    (float) $pts[$p + 1][0]
                );
                if ($dKm < 0.0005) {
                    $zeroLenLegs++;
                }
            }
        }

        // Measure moving-to-moving boundary snap (including PUSHBACK -> dwell -> TAXI_OUT continuity)
        if ($i + 1 < count($segments)) {
            $next = $segments[$i + 1];
            $sEnd = (int) ($seg['end_ms'] ?? 0);
            $nStart = (int) ($next['start_ms'] ?? 0);
            $sDur = max(1, $sEnd - (int) ($seg['start_ms'] ?? 0));
            $nDur = max(1, (int) ($next['end_ms'] ?? 0) - $nStart);

            $before = TrajectoryEvaluator::evaluateTrajectory($traj, $sEnd - min(5, max(1, (int) floor($sDur / 4))));
            $after = TrajectoryEvaluator::evaluateTrajectory($traj, $nStart + min(5, max(1, (int) floor($nDur / 4))));
            $snap = abs(TrajectoryEvaluator::shortestAngleDelta((float) $before['heading_deg'], (float) $after['heading_deg']));
            if ($snap > $maxBoundarySnap) {
                $maxBoundarySnap = $snap;
            }
        }

        // Measure 3-degree straight ILS final alignment crab (< 1.0 deg)
        if (! empty($seg['is_ils_final'])) {
            $sStart = (int) $seg['start_ms'];
            $sEnd = (int) $seg['end_ms'];
            for ($k = 1; $k <= 19; $k++) {
                $t = (int) round($sStart + (($sEnd - $sStart) * ($k / 20.0)));
                $st = TrajectoryEvaluator::evaluateTrajectory($traj, $t);
                $crab = abs(TrajectoryEvaluator::shortestAngleDelta((float) $st['heading_deg'], $destHdg));
                if ($crab > $ilsCrab) {
                    $ilsCrab = $crab;
                }
            }
        }

        // Sample airborne trajectory at fine steps to guarantee zero V-spike / instant reversal
        if (! TrajectoryEvaluator::isGroundPhase((string) ($seg['phase'] ?? '')) && ($seg['kind'] ?? '') !== 'holding') {
            $sStart = (int) $seg['start_ms'];
            $sEnd = (int) $seg['end_ms'];
            $steps = 40;
            $prevHdg = null;
            for ($k = 0; $k <= $steps; $k++) {
                $t = (int) round($sStart + (($sEnd - $sStart) * ($k / $steps)));
                $st = TrajectoryEvaluator::evaluateTrajectory($traj, $t);
                if ($prevHdg !== null) {
                    $stepDelta = abs(TrajectoryEvaluator::shortestAngleDelta($prevHdg, (float) $st['heading_deg']));
                    if ($stepDelta > $maxAirStep) {
                        $maxAirStep = $stepDelta;
                    }
                }
                $prevHdg = (float) $st['heading_deg'];
            }
        }
    }

    return [
        'max_boundary_snap' => round($maxBoundarySnap, 3),
        'ils_crab' => round($ilsCrab, 3),
        'max_air_step' => round($maxAirStep, 3),
        'zero_len_legs' => $zeroLenLegs,
    ];
}

function createCommandExecutionMatch(string $originIata = 'IKA', string $destIata = 'DXB', int $advanceGameMin = 35): array
{
    seedCatalogsForPhysicsTests();

    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    $u1 = User::factory()->create(['name' => 'فرمانده اول']);
    $u2 = User::factory()->create(['name' => 'فرمانده دوم']);
    $u3 = User::factory()->create(['name' => 'فرمانده سوم']);

    $match = $lifecycle->createMatch($u1, 'آزمون دستورات و فیزیک فاز ۲', MatchTypeEnum::PRIVATE, 4, 20);
    $orig = Airport::where('iata_code', $originIata)->firstOrFail();
    $dest = Airport::where('iata_code', $destIata)->firstOrFail();
    $thirdIata = $originIata !== 'FRA' && $destIata !== 'FRA' ? 'FRA' : 'LHR';
    $third = Airport::where('iata_code', $thirdIata)->firstOrFail();

    $a1 = $lifecycle->joinMatch($match, $u1, $orig->id, 'ایرلاین الف');
    $a2 = $lifecycle->joinMatch($match, $u2, $dest->id, 'ایرلاین ب');
    $a3 = $lifecycle->joinMatch($match, $u3, $third->id, 'ایرلاین ج');
    $match = $lifecycle->startMatch($match);

    $c = $contracts->proposeContract($a1->fresh(), $a2->homeAirport, 100_000, 14, 0.0);
    $c = $contracts->accept($a2->fresh(), $c);

    $plane = $a1->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($a1->fresh(), $c->fresh(), $plane, 220, 560, 1200, 0, 0, 15);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();
    if ($advanceGameMin > 0) {
        $tick->fastForwardMatch($match, $advanceGameMin);
        $flight->refresh();
    }

    return [$match->fresh(), $a1->fresh(), $a2->fresh(), $a3->fresh(), $u1, $u2, $u3, $flight];
}

test('IKA->DXB, LHR->DXB, JFK->DXB and all 20 hubs satisfy <15deg boundary snap, <1deg ILS crab, zero V-spike, and zero rapid-exit direction leak', function (): void {
    seedCatalogsForPhysicsTests();

    $lifecycle = app(MatchLifecycleService::class);
    $builder = app(TrajectoryBuilderService::class);
    $runways = app(RunwayGeometryService::class);
    $weather = app(WeatherAndWindService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'آزمون نرمی ۲۰ هاب', MatchTypeEnum::PRIVATE, 4, 20);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);
    $weather->ensureAndTickWeather($match);

    $b777 = Airplane::where('slug', 'boeing-777-300er')->firstOrFail();
    $operated = $a1->operatedAirplanes()->firstOrFail();
    $operated->update(['airplane_id' => $b777->id]);
    $operated->load('airplane');

    $allAirports = Airport::all()->keyBy('iata_code');

    // 1. Key DXB RWY 30R approaches (exact geometry where the old Community 721 165.5° V-spike happened!)
    $dxb30RMetar = ['wind_dir_deg' => 300, 'wind_kts' => 14, 'visibility_m' => 10000, 'surface' => 'DRY', 'qnh_hpa' => 1013];
    $dxb30R = $runways->selectActiveRunway('DXB', $dxb30RMetar);
    expect($dxb30R['runway_id'])->toBe('30R');

    foreach (['IKA', 'LHR', 'JFK'] as $origIata) {
        $origAp = $allAirports->get($origIata);
        expect($origAp)->not->toBeNull();

        $origMetar = $weather->getHubMetar($match, $origIata);
        $origRwy = $runways->selectActiveRunway($origIata, $origMetar);

        $flight = Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $a1->id,
            'airline_airplane_id' => $operated->id,
            'origin_match_airport_id' => $a1->homeAirport->id,
            'destination_match_airport_id' => $a2->homeAirport->id,
            'flight_number' => 'SM'.$origIata,
            'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
            'flight_mode' => FlightModeEnum::PASSENGER,
            'distance_km' => (int) round(TrajectoryEvaluator::haversineKm((float) $origAp->latitude, (float) $origAp->longitude, (float) $dxb->latitude, (float) $dxb->longitude)),
            'duration_game_minutes' => 180,
            'departed_at' => now()->addSeconds(20),
            'landed_at' => now()->addSeconds(240),
            'status' => FlightStatusEnum::BOARDING,
        ]);

        $wps = [
            [(float) $origAp->longitude, (float) $origAp->latitude],
            [(float) $dxb->longitude, (float) $dxb->latitude],
        ];
        $traj = $builder->buildFullTrajectory($flight, $origRwy, $dxb30R, $wps, $origMetar, $dxb30RMetar, 12.0, 60.0);
        $metrics = measureTrajectorySmoothness($traj, $dxb30R);

        expect($metrics['max_boundary_snap'])->toBeLessThan(15.0, "{$origIata}->DXB boundary snap {$metrics['max_boundary_snap']}°")
            ->and($metrics['ils_crab'])->toBeLessThan(1.0, "{$origIata}->DXB ILS crab {$metrics['ils_crab']}°")
            ->and($metrics['max_air_step'])->toBeLessThan(18.0, "{$origIata}->DXB airborne step {$metrics['max_air_step']}° (V-spike check)")
            ->and($metrics['zero_len_legs'])->toBe(0, "{$origIata}->DXB duplicate consecutive points");
    }

    // 2. All 20 hubs: zero rapid-exit direction leaks on BOTH ends A and B + full dep/arr trajectory < 15° snap!
    $allHubSpecs = $runways->all();
    expect($allHubSpecs)->toHaveCount(20);

    $iatas = array_keys($allHubSpecs);
    foreach ($iatas as $idx => $iata) {
        $spec = $allHubSpecs[$iata];
        $primary = $spec['runways'][0];
        $hdgA = (float) $primary['heading_a'];
        $hdgB = (float) $primary['heading_b'];

        foreach ([['end' => 'a', 'wind' => $hdgA], ['end' => 'b', 'wind' => $hdgB]] as $dirCase) {
            $metar = ['wind_dir_deg' => $dirCase['wind'], 'wind_kts' => 18, 'visibility_m' => 10000, 'surface' => 'DRY', 'qnh_hpa' => 1013];
            $activeRwy = $runways->selectActiveRunway($iata, $metar);

            // Rapid exit direction leak check: EVERY returned exit MUST match the active end ('a' or 'b')!
            $expectedEnd = $activeRwy['is_reversed'] ? 'b' : 'a';
            foreach ($activeRwy['rapid_exits'] as $re) {
                expect($re['for_end'])->toBe($expectedEnd, "Rapid exit leak at {$iata} end {$expectedEnd}");
            }

            // Pair with another hub far enough away to exercise full dep + arr trajectories on BOTH ends of every hub
            $partnerIata = $iatas[($idx + 5) % count($iatas)];
            $origAp = $allAirports->get($partnerIata);
            $destAp = $allAirports->get($iata);
            $origMetar = $weather->getHubMetar($match, $partnerIata);
            $origRwy = $runways->selectActiveRunway($partnerIata, $origMetar);

            $hubFlight = new Flight([
                'game_match_id' => $match->id,
                'airline_id' => $a1->id,
                'airline_airplane_id' => $operated->id,
                'origin_match_airport_id' => $a1->homeAirport->id,
                'destination_match_airport_id' => $a2->homeAirport->id,
                'flight_number' => 'H20'.$idx,
                'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
                'flight_mode' => FlightModeEnum::PASSENGER,
                'distance_km' => max(300, (int) round(TrajectoryEvaluator::haversineKm((float) $origAp->latitude, (float) $origAp->longitude, (float) $destAp->latitude, (float) $destAp->longitude))),
                'duration_game_minutes' => 150,
            ]);
            $hubFlight->setRelation('airlineAirplane', $operated);

            $traj = $builder->buildFullTrajectory(
                $hubFlight,
                $origRwy,
                $activeRwy,
                [[(float) $origAp->longitude, (float) $origAp->latitude], [(float) $destAp->longitude, (float) $destAp->latitude]],
                $origMetar,
                $metar,
                8.0,
                60.0
            );
            $metrics = measureTrajectorySmoothness($traj, $activeRwy);

            expect($metrics['max_boundary_snap'])->toBeLessThan(15.0, "Hub {$iata} ({$expectedEnd}) boundary snap {$metrics['max_boundary_snap']}°")
                ->and($metrics['ils_crab'])->toBeLessThan(1.0, "Hub {$iata} ({$expectedEnd}) ILS crab {$metrics['ils_crab']}°")
                ->and($metrics['zero_len_legs'])->toBe(0, "Hub {$iata} ({$expectedEnd}) zero-len legs");
        }
    }
});

test('STEP_CLIMB_FL mutates trajectory_json, updates live TrajectoryEvaluator alt_ft, logs accurate target_fl (NOT FL370), rejects ceiling/unchanged, and enforces 15s cooldown', function (): void {
    [$match, $a1, $a2, $a3, $u1, $u2, $u3, $flight] = createCommandExecutionMatch('DXB', 'FRA', 45);
    $atc = app(AtcRequestService::class);

    // B737-700 ceiling is 37,000 ft: start at FL310 so stepping +4000ft targets FL350 (explicitly NOT FL370!)
    $flight->update([
        'assigned_cruise_alt_ft' => 31000,
        'cleared_cruise_alt_ft' => 31000,
    ]);
    $traj = $flight->trajectory_json;
    foreach ($traj['segments'] as &$seg) {
        if (($seg['phase'] ?? '') === 'ENROUTE_CRUISE') {
            $seg['start_alt_ft'] = 31000;
            $seg['end_alt_ft'] = 31000;
        }
    }
    unset($seg);
    $traj['cruise_alt_ft'] = 31000;
    $flight->update(['trajectory_json' => $traj]);

    $verBefore = (int) $flight->fresh()->route_version;

    // 1. Send target_alt_ft = 35000 WITHOUT explicit target_fl -> must normalize FL350, mutate trajectory_json, and log FL350 (NOT FL370!)
    $req = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 35000]);
    expect($req->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    expect((int) $flight->cleared_cruise_alt_ft)->toBe(35000)
        ->and((int) $flight->route_version)->toBeGreaterThan($verBefore)
        ->and((int) ($flight->trajectory_json['cruise_alt_ft'] ?? 0))->toBe(35000);

    // Verify TrajectoryEvaluator reflects the new 35,000 ft altitude in subsequent cruise segment!
    $cruiseSegs = collect($flight->trajectory_json['segments'])
        ->filter(fn ($s) => ($s['phase'] ?? '') === 'ENROUTE_CRUISE' && (int) ($s['end_alt_ft'] ?? 0) === 35000)
        ->values();
    expect($cruiseSegs->isNotEmpty())->toBeTrue();
    $newCruise = $cruiseSegs->last();
    $midNewCruiseMs = (int) round(($newCruise['start_ms'] + $newCruise['end_ms']) / 2);
    $evalAtNewCruise = TrajectoryEvaluator::evaluateTrajectory($flight->trajectory_json, $midNewCruiseMs);
    expect($evalAtNewCruise['alt_ft'])->toBe(35000);

    // Verify radio log accurately cites FL350 and NEVER falsely logs hardcoded FL370!
    $pilotTx = AtcTransmission::where('atc_request_id', $req->id)->where('speaker', 'pilot')->firstOrFail();
    expect($pilotTx->message_en)->toContain('FL350')
        ->and($pilotTx->message_fa)->toContain('FL350')
        ->and($pilotTx->message_en)->not->toContain('FL370');

    // 2. Immediate second STEP_CLIMB_FL must be rejected by 15-second cooldown!
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 37000]))
        ->toThrow(RuntimeException::class, 'کول‌داون');

    // 3. Clear cooldown -> climb to aircraft ceiling (37000 ft) succeeds; requesting above/at ceiling again is rejected!
    $flight->update(['atc_cooldowns_json' => null]);
    $ceilReq = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 37000]);
    expect($ceilReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and((int) $flight->fresh()->cleared_cruise_alt_ft)->toBe(37000);

    $flight->fresh()->update(['atc_cooldowns_json' => null]);
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 39000]))
        ->toThrow(RuntimeException::class, 'سقف مجاز');

    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 37000]))
        ->toThrow(RuntimeException::class, 'سقف مجاز');

    // 4. Reject unchanged floor as well (descend to min 9000 ft, then requesting 7000 / 9000 is rejected!)
    $flight->fresh()->update(['assigned_cruise_alt_ft' => 9000, 'cleared_cruise_alt_ft' => 9000, 'atc_cooldowns_json' => null]);
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => 7000]))
        ->toThrow(RuntimeException::class, 'حداقل ارتفاع');
});

test('SPEED_CHANGE 3-mode (econ/normal/high_speed) mutates real v_start_kts/v_end_kts without changing time_scale, rejects active mode, and never compounds', function (): void {
    [$match, $a1, $a2, $a3, $u1, $u2, $u3, $flight] = createCommandExecutionMatch('DXB', 'FRA', 45);
    $atc = app(AtcRequestService::class);

    $origTimeScale = (float) ($flight->trajectory_json['time_scale'] ?? 60.0);
    $origNormalGs = (int) ($flight->trajectory_json['cruise_gs_kts'] ?? 0);
    expect($flight->activeSpeedMode())->toBe('normal');

    // 1. Reject selecting already-active mode ('normal')
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'normal']))
        ->toThrow(RuntimeException::class, 'عادی');

    // 2. Switch normal -> high_speed
    $ver1 = (int) $flight->fresh()->route_version;
    $fastReq = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'high_speed']);
    expect($fastReq->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $fastGs1 = (int) ($flight->trajectory_json['cruise_gs_kts'] ?? 0);
    $fastCruiseSeg = collect($flight->trajectory_json['segments'])
        ->last(fn ($s) => ($s['phase'] ?? '') === 'ENROUTE_CRUISE');
    expect($flight->speed_mode)->toBe('high_speed')
        ->and((int) $flight->route_version)->toBeGreaterThan($ver1)
        ->and((float) $flight->trajectory_json['time_scale'])->toEqualWithDelta($origTimeScale, 0.0005)
        ->and($fastGs1)->toBeGreaterThan($origNormalGs)
        ->and((float) $fastCruiseSeg['v_start_kts'])->toBeGreaterThan((float) $origNormalGs)
        ->and((float) $fastCruiseSeg['v_end_kts'])->toBeGreaterThan((float) $origNormalGs);

    // Reject duplicate high_speed when already active (even after cooldown clears!)
    $flight->update(['atc_cooldowns_json' => null]);
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'high_speed']))
        ->toThrow(RuntimeException::class, 'سرعت بالا');

    // 3. Switch high_speed -> econ
    $econReq = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'econ']);
    expect($econReq->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $econGs = (int) ($flight->trajectory_json['cruise_gs_kts'] ?? 0);
    $econCruiseSeg = collect($flight->trajectory_json['segments'])
        ->last(fn ($s) => ($s['phase'] ?? '') === 'ENROUTE_CRUISE');
    expect($flight->speed_mode)->toBe('econ')
        ->and((float) $flight->trajectory_json['time_scale'])->toEqualWithDelta($origTimeScale, 0.0005)
        ->and($econGs)->toBeLessThan($origNormalGs)
        ->and((float) $econCruiseSeg['v_end_kts'])->toBeLessThan((float) $origNormalGs);

    // 4. Switch econ -> high_speed again -> MUST match first high_speed GS identically (ZERO compounding!)
    $flight->update(['atc_cooldowns_json' => null]);
    $fastReq2 = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'high_speed']);
    expect($fastReq2->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $fastGs2 = (int) ($flight->trajectory_json['cruise_gs_kts'] ?? 0);
    expect($fastGs2)->toBe($fastGs1)
        ->and((float) $flight->trajectory_json['time_scale'])->toEqualWithDelta($origTimeScale, 0.0005);
});

test('PRIORITY_APPROACH rejects early flight (<45%), mutates trajectory without mid-air teleport, rejects duplicates, and bypasses slot-full RTB', function (): void {
    [$match, $a1, $a2, $a3, $u1, $u2, $u3, $flight] = createCommandExecutionMatch('DXB', 'FRA', 40);
    $atc = app(AtcRequestService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    // 1. Early flight (DXB->FRA at 40 game min is ~11% progress < 45%) MUST be rejected!
    $earlyEval = TrajectoryEvaluator::evaluate($flight->fresh());
    expect($earlyEval['progress'])->toBeLessThan(0.45);
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::PRIORITY_APPROACH))
        ->toThrow(RuntimeException::class, '۴۵٪');

    // 2. Advance cleanly into second half (~75% progress, still airborne)
    $tick->fastForwardMatch($match, 210);
    $flight->refresh();
    expect($flight->status)->toBe(FlightStatusEnum::FLYING);
    $preEval = TrajectoryEvaluator::evaluate($flight);
    expect($preEval['progress'])->toBeGreaterThanOrEqual(0.45);

    $verBefore = (int) $flight->route_version;

    // Submit & approve PRIORITY_APPROACH by FRA Tower owner (a2)
    $prioReq = $atc->createRequest($flight, AtcRequestTypeEnum::PRIORITY_APPROACH);
    expect($prioReq->status)->toBe(AtcRequestStatusEnum::PENDING);

    $resolved = $atc->respondToRequest($prioReq, 'approve', [], $a2->fresh(), 'player_tower');
    expect($resolved->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $postEval = TrajectoryEvaluator::evaluate($flight);
    $jumpKm = TrajectoryEvaluator::haversineKm($preEval['lat'], $preEval['lng'], $postEval['lat'], $postEval['lng']);

    expect($flight->has_priority_approach)->toBeTrue()
        ->and((int) $flight->route_version)->toBeGreaterThan($verBefore)
        ->and($flight->landed_at->isFuture())->toBeTrue()
        ->and((int) $flight->landed_at->getTimestampMs())->toEqualWithDelta((int) $flight->trajectory_json['end_ms'], 1000)
        ->and($jumpKm)->toBeLessThan(5.0, "PRIORITY_APPROACH teleported {$jumpKm} km!");

    // 3. Duplicate PRIORITY_APPROACH is strictly rejected
    expect(fn () => $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::PRIORITY_APPROACH))
        ->toThrow(RuntimeException::class, 'قبلاً');

    // 4. Slot-full RTB bypass verification:
    // Fill FRA destination slots to 100% (max_slots = 1, 1 OFFBOARDING flight already occupying slot),
    // add a second rival approaching flight WITHOUT priority, and verify priority flight stays FLYING while rival is RTB'd!
    $fraHub = $a2->homeAirport;
    $fraHub->update(['max_slots' => 1]);

    $blockerPlane = $a3->operatedAirplanes()->firstOrFail();
    Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a3->id,
        'airline_airplane_id' => $blockerPlane->id,
        'origin_match_airport_id' => $a3->homeAirport->id,
        'destination_match_airport_id' => $fraHub->id,
        'flight_number' => 'OCC101',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 650,
        'duration_game_minutes' => 80,
        'status' => FlightStatusEnum::OFFBOARDING,
        'departed_at' => now()->subMinutes(5),
        'landed_at' => now()->addSeconds(15),
    ]);

    $normalInbound = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $a3->id,
        'airline_airplane_id' => $blockerPlane->id,
        'origin_match_airport_id' => $a3->homeAirport->id,
        'destination_match_airport_id' => $fraHub->id,
        'flight_number' => 'NORM99',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 650,
        'duration_game_minutes' => 80,
        'waypoints_json' => [[(float) $a3->homeAirport->airport->longitude, (float) $a3->homeAirport->airport->latitude], [(float) $fraHub->airport->longitude, (float) $fraHub->airport->latitude]],
        'status' => FlightStatusEnum::FLYING,
        'has_priority_approach' => false,
        'departed_at' => now()->subSeconds(90),
        'landed_at' => now()->addSeconds(15), // progress ~85% >= 72%
    ]);

    // Ensure prioritized flight is also inside approach check window (> 72%):
    // Priority flight stays FLYING; non-priority overflow enters HOLDING first (holding-first safety policy)!
    $ops->processInFlightSlotSaturation($match);

    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING)
        ->and($normalInbound->fresh()->status)->toBe(FlightStatusEnum::HOLDING);

    // After holding expires while still saturated -> non-priority overflow diverts or safely RTBs while priority flight stays FLYING!
    $normalInbound->fresh()->update(['holding_until' => now()->subSeconds(5)]);
    $ops->processInFlightSlotSaturation($match);

    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING)
        ->and($normalInbound->fresh()->status)->toBeIn([FlightStatusEnum::RETURNING, FlightStatusEnum::DIVERTING]);
});

test('MAYDAY FUEL diversion at ~88% fuel burned and DIRECT_TO do NOT double-count fuel (zero instant fuel crash)', function (): void {
    [$match, $a1, $a2, $a3, $u1, $u2, $u3, $flight] = createCommandExecutionMatch('DXB', 'FRA', 150);
    $safety = app(TcasAndFuelSafetyService::class);
    $emergencies = app(EmergencyDiversionService::class);
    $atc = app(AtcRequestService::class);

    expect($flight->status)->toBe(FlightStatusEnum::FLYING);

    // 1. Test DIRECT_TO on a 3-waypoint detoured flight: zero fuel double-counting!
    $liveBeforeDct = TrajectoryEvaluator::evaluate($flight);
    $doglegLng = (($liveBeforeDct['lng'] + (float) $a2->homeAirport->airport->longitude) / 2) + 2.0;
    $doglegLat = (($liveBeforeDct['lat'] + (float) $a2->homeAirport->airport->latitude) / 2) + 1.5;
    $flight->update([
        'waypoints_json' => [
            [(float) $a1->homeAirport->airport->longitude, (float) $a1->homeAirport->airport->latitude],
            [round($doglegLng, 4), round($doglegLat, 4)],
            [(float) $a2->homeAirport->airport->longitude, (float) $a2->homeAirport->airport->latitude],
        ],
        'detour_distance_km' => 120,
    ]);

    $extraBeforeDct = (int) $flight->fuel_extra_burned_kg;
    $fuelBeforeDct = $safety->computeLiveFuelState($flight->fresh());
    $dctReq = $atc->createRequest($flight->fresh(), AtcRequestTypeEnum::DIRECT_TO);
    expect($dctReq->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $fuelAfterDct = $safety->computeLiveFuelState($flight);
    expect((int) $flight->fuel_extra_burned_kg)->toBe($extraBeforeDct)
        ->and(abs($fuelAfterDct['remaining_kg'] - $fuelBeforeDct['remaining_kg']))->toBeLessThan(500);

    // 2. Calibrate fuel so ~88% is burned (~12% remaining > 0 kg), then declare MAYDAY FUEL diversion!
    $loadedKg = max(10_000, (int) $flight->fuel_loaded_kg);
    $liveFuel = $safety->computeLiveFuelState($flight);
    $targetBurnedKg = (int) round($loadedKg * 0.88);
    $neededExtraKg = max(0, $targetBurnedKg - ($liveFuel['burned_kg'] - (int) $flight->fuel_extra_burned_kg));
    $flight->update(['fuel_extra_burned_kg' => $neededExtraKg]);

    $fuelPreMayday = $safety->computeLiveFuelState($flight->fresh());
    expect($fuelPreMayday['remaining_pct'])->toBeGreaterThanOrEqual(8.0)
        ->and($fuelPreMayday['remaining_pct'])->toBeLessThanOrEqual(16.0);

    // Pick nearest DiversionAirport (neutral auto-approve!) so executeApprovedDiversion runs immediately
    $ranked = $emergencies->findRankedAlternateAirports($flight->fresh(), null, EmergencyTypeEnum::MAYDAY_FUEL, [], 15);
    $divOpt = collect($ranked)->firstWhere('type', 'diversion');
    expect($divOpt)->not->toBeNull();

    $divReq = $emergencies->initiateEmergencyDiversion(
        $flight->fresh(),
        'diversion',
        (int) $divOpt['id'],
        EmergencyTypeEnum::MAYDAY_FUEL,
        'player_command'
    );
    expect($divReq->status)->toBe(AtcRequestStatusEnum::APPROVED);

    $flight->refresh();
    $fuelPostMayday = $safety->computeLiveFuelState($flight);

    // CRITICAL: fuel_extra_burned_kg must NOT double-count flown_km, remaining fuel must NOT crash (minor wind-bearing delta only)!
    expect($flight->status)->toBe(FlightStatusEnum::DIVERTING)
        ->and((int) $flight->fuel_extra_burned_kg)->toBe($neededExtraKg)
        ->and($fuelPostMayday['remaining_kg'])->toBeGreaterThan(0)
        ->and($fuelPostMayday['remaining_kg'])->toBeGreaterThanOrEqual($fuelPreMayday['remaining_kg'] - 600)
        ->and(abs($fuelPostMayday['remaining_kg'] - $fuelPreMayday['remaining_kg']))->toBeLessThan((int) round($loadedKg * 0.12));

    $safety->processFuelMonitoring($match);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::DIVERTING);
});

test('ground/offboarding flights and paused matches reject airborne ATC commands with HTTP 422', function (): void {
    [$match, $a1, $a2, $a3, $u1, $u2, $u3, $groundFlight] = createCommandExecutionMatch('IKA', 'DXB', 0);

    // 1. Ground BOARDING flight rejects airborne commands with 422
    expect($groundFlight->status)->toBe(FlightStatusEnum::BOARDING);
    foreach ([
        ['request_type' => AtcRequestTypeEnum::STEP_CLIMB_FL->value, 'payload' => ['target_alt_ft' => 39000]],
        ['request_type' => AtcRequestTypeEnum::SPEED_CHANGE->value, 'payload' => ['speed_mode' => 'econ']],
        ['request_type' => AtcRequestTypeEnum::DIRECT_TO->value, 'payload' => []],
        ['request_type' => AtcRequestTypeEnum::PRIORITY_APPROACH->value, 'payload' => []],
    ] as $cmd) {
        $this->actingAs($u1)
            ->postJson(route('match.radar.atc-request', [$match, $groundFlight]), $cmd)
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    // 2. Advance flight to OFFBOARDING at gate -> rejects airborne commands with 422!
    $offSeg = collect($groundFlight->trajectory_json['segments'])->last(fn ($s) => ($s['phase'] ?? '') === 'OFFBOARDING');
    expect($offSeg)->not->toBeNull();
    $shiftSec = max(1, (int) ceil(((int) $offSeg['start_ms'] - (int) now()->getTimestampMs()) / 1000.0) + 1);
    $shiftedTraj = app(TrajectoryBuilderService::class)->shiftTrajectoryForPause($groundFlight, -$shiftSec);
    $groundFlight->update([
        'status' => FlightStatusEnum::OFFBOARDING,
        'flight_phase' => 'offboarding',
        'trajectory_json' => $shiftedTraj,
    ]);

    $this->actingAs($u1)
        ->postJson(route('match.radar.atc-request', [$match, $groundFlight->fresh()]), [
            'request_type' => AtcRequestTypeEnum::STEP_CLIMB_FL->value,
            'payload' => ['target_alt_ft' => 39000],
        ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false);

    // 3. Paused match rejects airborne ATC commands & emergency diversion with HTTP 422!
    [$match2, $b1, $b2, $b3, $bu1, $bu2, $bu3, $airFlight] = createCommandExecutionMatch('IKA', 'DXB', 35);
    expect($airFlight->status)->toBe(FlightStatusEnum::FLYING);
    $match2->update(['is_paused' => true, 'paused_at' => now()]);

    $this->actingAs($bu1)
        ->postJson(route('match.radar.atc-request', [$match2, $airFlight]), [
            'request_type' => AtcRequestTypeEnum::SPEED_CHANGE->value,
            'payload' => ['speed_mode' => 'econ'],
        ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false);

    $syz = DiversionAirport::where('iata_code', 'SYZ')->firstOrFail();
    $this->actingAs($bu1)
        ->postJson(route('match.radar.emergency-divert', [$match2, $airFlight]), [
            'target_type' => 'diversion',
            'target_id' => $syz->id,
            'emergency_type' => EmergencyTypeEnum::ENGINE_FAILURE->value,
        ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false);
});

test('DatabaseSeeder demo flights spawn cleanly airborne in ENROUTE_CRUISE and RadarSnapshotService returns the LATEST 30 ATC messages', function (): void {
    $this->seed(DatabaseSeeder::class);

    $demoMatch = GameMatch::where('name', 'لیگ بین‌المللی هوانوردی — فصل ۱')->firstOrFail();
    $liveFlights = $demoMatch->flights()->where('status', FlightStatusEnum::FLYING)->get();

    expect($liveFlights->count())->toBeGreaterThanOrEqual(2);

    foreach ($liveFlights as $fl) {
        $eval = TrajectoryEvaluator::evaluate($fl);
        expect($eval['phase'])->toBe('ENROUTE_CRUISE')
            ->and($eval['on_ground'])->toBeFalse()
            ->and($eval['is_airborne'])->toBeTrue()
            ->and($eval['progress'])->toBeGreaterThan(0.05)
            ->and($eval['progress'])->toBeLessThan(0.92);
    }

    // Seed 45 chronological ATC transmissions on a live demo flight -> snapshot MUST return the LATEST 30 (MSG_16..MSG_45)!
    $targetFlight = $liveFlights->first();
    AtcTransmission::where('flight_id', $targetFlight->id)->delete();

    for ($i = 1; $i <= 45; $i++) {
        $label = sprintf('MSG_%02d', $i);
        AtcTransmission::create([
            'game_match_id' => $demoMatch->id,
            'flight_id' => $targetFlight->id,
            'airline_id' => $targetFlight->airline_id,
            'phase' => 'enroute',
            'station_name' => 'Tehran Control',
            'frequency' => '132.450',
            'speaker' => 'center',
            'message_en' => "{$label} EN",
            'message_fa' => "{$label} FA",
            'severity' => 'info',
        ]);
    }

    $viewerAirline = $targetFlight->airline;
    $snap = app(RadarSnapshotService::class)->buildSnapshot($demoMatch, $viewerAirline);
    $flSnap = collect($snap['flights'])->firstWhere('id', $targetFlight->id);

    expect($flSnap)->not->toBeNull()
        ->and($flSnap['atc_logs'])->toHaveCount(30)
        ->and($flSnap['atc_logs'][0]['message_en'])->toBe('MSG_16 EN')
        ->and($flSnap['atc_logs'][29]['message_en'])->toBe('MSG_45 EN')
        ->and($flSnap)->toHaveKeys([
            'speed_mode', 'has_priority_approach', 'max_cruise_alt_ft', 'min_cruise_alt_ft',
            'is_storm_ahead', 'is_direct_already', 'command_cooldowns', 'pending_request_types',
            'origin_metar', 'dest_metar', 'on_ground', 'is_airborne',
        ]);
});
