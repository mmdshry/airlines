<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Models\Flight;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class TrajectoryBuilderService
{
    private const EARTH_RADIUS_KM = 6371.0;

    private const KTS_TO_KMH = 1.852;

    private const KTS_TO_MS = 0.5144444;

    private const GRAVITY_MS2 = 9.80665;

    public function __construct(
        private readonly RunwayGeometryService $runways,
        private readonly GeoCalculator $geo,
    ) {}

    /**
     * Builds the Single-Source-of-Truth deterministic segmented 4D flight trajectory:
     * GATE_BOARDING -> PUSHBACK (2-stage J-curve + 1s dwell) -> TAXI_OUT (filleted) -> LINEUP_WAIT (alignment arc)
     * -> TAKEOFF_ROLL (level until rotation) -> SID_CLIMB -> ENROUTE_CRUISE -> Dubins STAR_APPROACH (11km straight 3° ILS)
     * -> FLARE_ROLLOUT -> TAXI_IN (30° rapid exit + filleted) -> OFFBOARDING.
     *
     * Every moving segment duration satisfies Δt = L / v_avg so map speed === displayed GS identically.
     *
     * @param  array<string, mixed>  $originRunway
     * @param  array<string, mixed>  $destRunway
     * @param  array<int, array{0: float, 1: float}>  $enrouteWaypoints
     * @param  array<string, mixed>  $originMetar
     * @param  array<string, mixed>  $destMetar
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function buildFullTrajectory(
        Flight $flight,
        array $originRunway,
        array $destRunway,
        array $enrouteWaypoints,
        array $originMetar,
        array $destMetar,
        float $windComponentKts,
        float $effectiveTimeScale,
        array $options = [],
    ): array {
        $flight->loadMissing(['airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport']);
        $plane = $flight->airlineAirplane?->airplane;
        $mode = $flight->flight_mode ?? ($flight->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER);

        $timeScale = max(0.0167, $effectiveTimeScale);
        $origIata = strtoupper((string) ($originRunway['iata'] ?? ($flight->originAirport?->airport?->iata_code ?? 'IKA')));
        $destIata = strtoupper((string) ($destRunway['iata'] ?? ($flight->destinationAirport?->airport?->iata_code ?? 'DXB')));

        $origElevFt = (int) ($originRunway['elevation_ft'] ?? ($flight->originAirport?->airport?->elevation_ft ?? 0));
        $destElevFt = (int) ($destRunway['elevation_ft'] ?? ($flight->destinationAirport?->airport?->elevation_ft ?? 0));

        // Surface wind along origin runway (negative = headwind, positive = tailwind)
        $origHeadwind = (float) ($originRunway['headwind_kts'] ?? ($originMetar['headwind_kts'] ?? 0.0));
        $origGroundWindKts = round(-$origHeadwind, 1);

        // Aircraft aerodynamic performance specs
        $speedMode = $flight->activeSpeedMode();
        $modeSpeedFactor = $this->speedModeFactor($speedMode);
        $speedFactor = max(0.65, min(1.15, (float) ($options['speed_factor'] ?? $modeSpeedFactor)));
        $baseCruiseTasKts = max(120.0, ((float) ($plane?->speed_kmh ?? 820)) / self::KTS_TO_KMH);
        $cruiseTasKts = max(120.0, $baseCruiseTasKts * $speedFactor);
        $cruiseGsKts = max(100.0, $cruiseTasKts + $windComponentKts);
        $vRotateKts = max(75.0, (float) ($plane?->v_rotate_kts ?? 142));
        $vRefKts = max(70.0, (float) ($plane?->v_ref_kts ?? 134));
        $climbFpm = max(500.0, (float) ($plane?->climb_fpm ?? 2200));
        $descentFpm = max(500.0, (float) ($plane?->descent_fpm ?? 1800));
        $maxBankDeg = max(15.0, min(30.0, (float) ($plane?->max_bank_deg ?? 25)));
        $cruiseMach = (float) ($plane?->cruise_mach ?? 0.785);

        $rawWaypoints = count($enrouteWaypoints) >= 2
            ? $enrouteWaypoints
            : [$originRunway['threshold_end'], $destRunway['threshold_start']];

        $routeDistKm = max(20.0, $this->polylineDistanceKm($rawWaypoints));
        $routeBearing = TrajectoryEvaluator::bearing(
            (float) $rawWaypoints[0][1],
            (float) $rawWaypoints[0][0],
            (float) $rawWaypoints[count($rawWaypoints) - 1][1],
            (float) $rawWaypoints[count($rawWaypoints) - 1][0]
        );

        $cruiseAltFt = (int) ($options['cruise_alt_ft']
            ?? $flight->cleared_cruise_alt_ft
            ?? $flight->assigned_cruise_alt_ft
            ?? ($plane ? $this->runways->assignCruiseAltitude($plane, $routeBearing, $routeDistKm, (int) $flight->id) : 35000));
        $cruiseAltFt = max($origElevFt + 2500, $destElevFt + 2500, $cruiseAltFt);

        // Gates (strict pax/cargo typed, non-stacking)
        $origGate = is_array($options['origin_gate'] ?? null)
            ? $options['origin_gate']
            : $this->resolveGateSpec($origIata, $mode, $originRunway, $options['occupied_origin_gates'] ?? []);
        $destGate = is_array($options['dest_gate'] ?? null)
            ? $options['dest_gate']
            : $this->resolveGateSpec($destIata, $mode, $destRunway, $options['occupied_dest_gates'] ?? []);

        $startAt = ($options['start_at'] ?? null) instanceof CarbonInterface
            ? $options['start_at']
            : now();
        $cursorMs = (int) $startAt->getTimestampMs();
        $cumDistKm = 0.0;
        $segments = [];

        $groundCfg = config('game.atc_ground_phases', []);
        $taxiSpeedKts = max(10.0, (float) ($groundCfg['taxi_speed_kts'] ?? 18));
        $origRwyHdg = (float) ($originRunway['heading_deg'] ?? 270.0);
        $origRwyLenM = max(1000.0, (float) ($originRunway['length_m'] ?? 3600));

        // 1. GATE_BOARDING
        $boardingGameSec = isset($options['boarding_game_sec'])
            ? max(0.0, (float) $options['boarding_game_sec'])
            : $this->estimateBoardingGameSec($flight, $plane);

        if ($boardingGameSec > 0.0) {
            $durMs = $this->gameSecToRealMs($boardingGameSec, $timeScale, 1500);
            $segments[] = $this->makeStationarySegment(
                phase: 'GATE_BOARDING',
                point: $origGate['coords'],
                headingStart: (float) $origGate['heading_deg'],
                headingEnd: (float) $origGate['heading_deg'],
                altFt: $origElevFt,
                startMs: $cursorMs,
                durMs: $durMs,
                cumDistKm: $cumDistKm,
                windKts: $origGroundWindKts,
            );
            $cursorMs += $durMs;
        }

        $taxiOutAtMs = $cursorMs;

        // Precompute filleted TAXI_OUT path so pushback tail-swing aligns 0.0° with first taxiway segment!
        $taxiOutPath = ! empty($originRunway['is_diversion'])
            ? ['coords' => [$origGate['pushback_coords'], $originRunway['threshold_start']], 'total_m' => 300.0, 'avg_speed_kts' => $taxiSpeedKts]
            : $this->runways->findTaxiPath($origIata, (string) $origGate['pushback_node'], (string) $originRunway['hold_short_node']);

        $taxiOutRaw = $taxiOutPath['coords'] ?? [];
        if (count($taxiOutRaw) < 2) {
            $taxiOutRaw = [$origGate['pushback_coords'], $originRunway['threshold_start']];
        }
        $taxiOutCoords = $this->filletGroundTaxiCorners($taxiOutRaw, 30.0);
        if (count($taxiOutCoords) < 2) {
            $taxiOutCoords = [$origGate['pushback_coords'], $originRunway['threshold_start']];
        }

        $firstTaxiHdg = TrajectoryEvaluator::bearing(
            (float) $taxiOutCoords[0][1],
            (float) $taxiOutCoords[0][0],
            (float) $taxiOutCoords[1][1],
            (float) $taxiOutCoords[1][0]
        );
        $toCount = count($taxiOutCoords);
        $taxiOutEndHdg = TrajectoryEvaluator::finalBearing(
            (float) $taxiOutCoords[$toCount - 2][1],
            (float) $taxiOutCoords[$toCount - 2][0],
            (float) $taxiOutCoords[$toCount - 1][1],
            (float) $taxiOutCoords[$toCount - 1][0]
        );

        // 2a. PUSHBACK: 2-stage J-curve (55% straight back holding gate.heading, 45% smooth curved tail swing to firstTaxiHdg)
        $pbPoints = $this->buildPushbackJCurve(
            $origGate['coords'],
            $taxiOutCoords[0],
            (float) $origGate['heading_deg'],
            $firstTaxiHdg
        );
        $pbLenKm = max(0.05, $this->polylineDistanceKm($pbPoints));
        $pushbackGameSec = max(45.0, (float) ($groundCfg['pushback_game_sec'] ?? 180));
        $pbDurMs = $this->gameSecToRealMs($pushbackGameSec, $timeScale, 1500);

        $segments[] = $this->makeMovingSegment(
            phase: 'PUSHBACK',
            kind: 'polyline',
            points: $pbPoints,
            vStartKts: 1.0,
            vEndKts: 4.5,
            accelProfile: 'scurve',
            altStartFt: $origElevFt,
            altEndFt: $origElevFt,
            altProfile: 'linear',
            startMs: $cursorMs,
            durMs: $pbDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $origGroundWindKts,
            extra: [
                'reverse_heading' => true,
                'pushback_straight_frac' => 0.55,
                'heading_start' => round(TrajectoryEvaluator::wrapDeg((float) $origGate['heading_deg']), 2),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg($firstTaxiHdg), 2),
            ]
        );
        $cursorMs += $pbDurMs;
        $cumDistKm += $pbLenKm;

        // 2b. PUSHBACK 1s tug-disconnect dwell (holding firstTaxiHdg cleanly before rolling onto taxiway)
        $dwellDurMs = 1000;
        $segments[] = $this->makeStationarySegment(
            phase: 'PUSHBACK',
            point: $taxiOutCoords[0],
            headingStart: $firstTaxiHdg,
            headingEnd: $firstTaxiHdg,
            altFt: $origElevFt,
            startMs: $cursorMs,
            durMs: $dwellDurMs,
            cumDistKm: $cumDistKm,
            windKts: $origGroundWindKts,
        );
        $cursorMs += $dwellDurMs;

        // 3. TAXI_OUT along filleted taxi_nodes graph to runway hold-short
        $taxiOutLenKm = max(0.06, $this->polylineDistanceKm($taxiOutCoords));
        $effTaxiOutKts = max(10.0, min($taxiSpeedKts, (float) ($taxiOutPath['avg_speed_kts'] ?? $taxiSpeedKts)));
        $taxiOutDurMs = $this->distanceDurationRealMs($taxiOutLenKm, 4.0, $effTaxiOutKts, $timeScale, 1500);

        $segments[] = $this->makeMovingSegment(
            phase: 'TAXI_OUT',
            kind: 'polyline',
            points: $taxiOutCoords,
            vStartKts: 4.0,
            vEndKts: $effTaxiOutKts,
            accelProfile: 'scurve',
            altStartFt: $origElevFt,
            altEndFt: $origElevFt,
            altProfile: 'linear',
            startMs: $cursorMs,
            durMs: $taxiOutDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $origGroundWindKts,
            extra: [
                'heading_start' => round(TrajectoryEvaluator::wrapDeg($firstTaxiHdg), 2),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg($taxiOutEndHdg), 2),
            ]
        );
        $cursorMs += $taxiOutDurMs;
        $cumDistKm += $taxiOutLenKm;

        // 4. LINEUP_WAIT: smooth curved alignment arc from hold_short onto runway centerline tangent to runway.heading_deg (0° snap!)
        $lineupCurve = $this->buildLineupAlignmentCurve(
            $taxiOutCoords[$toCount - 1],
            $taxiOutEndHdg,
            $originRunway['threshold_start'],
            $origRwyHdg,
            $origRwyLenM
        );
        $lineupPts = $lineupCurve['points'];
        $lineupEndPt = $lineupCurve['end_pt'];
        $lineupJoinDistM = $lineupCurve['join_dist_m'];
        $lineupLenKm = max(0.05, $this->polylineDistanceKm($lineupPts));
        $lineupGameSec = max(25.0, (float) ($groundCfg['lineup_wait_game_sec'] ?? 45));
        $lineupDurMs = $this->gameSecToRealMs($lineupGameSec, $timeScale, 1200);

        $segments[] = $this->makeMovingSegment(
            phase: 'LINEUP_WAIT',
            kind: 'polyline',
            points: $lineupPts,
            vStartKts: min(10.0, $effTaxiOutKts),
            vEndKts: 2.0,
            accelProfile: 'linear',
            altStartFt: $origElevFt,
            altEndFt: $origElevFt,
            altProfile: 'linear',
            startMs: $cursorMs,
            durMs: $lineupDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $origGroundWindKts,
            extra: [
                'heading_start' => round(TrajectoryEvaluator::wrapDeg($taxiOutEndHdg), 2),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg($origRwyHdg), 2),
            ]
        );
        $cursorMs += $lineupDurMs;
        $cumDistKm += $lineupLenKm;

        $departedAtMs = $cursorMs;

        // 5. TAKEOFF_ROLL (0 to v_rotate_kts straight down active runway centerline; level until rotation u >= 0.85!)
        $origSurface = strtoupper((string) ($originMetar['surface'] ?? 'DRY'));
        $origSurfMult = $this->surfaceRunwayMultiplier($origSurface);
        $reqTakeoffM = $plane
            ? (float) $plane->requiredTakeoffRunwayM($origElevFt, $origSurfMult)
            : 2100.0;
        $rollDistM = max($lineupJoinDistM + 550.0, min($origRwyLenM * 0.88, $reqTakeoffM * 0.80));
        $rollFrac = min(0.92, $rollDistM / $origRwyLenM);

        $liftoffPt = TrajectoryEvaluator::slerp(
            (float) $originRunway['threshold_start'][1],
            (float) $originRunway['threshold_start'][0],
            (float) $originRunway['threshold_end'][1],
            (float) $originRunway['threshold_end'][0],
            $rollFrac
        );
        $rollPts = [$lineupEndPt, $liftoffPt];
        $rollLenKm = max(0.45, $this->polylineDistanceKm($rollPts));
        $rollDurMs = $this->distanceDurationRealMs($rollLenKm, 0.0, $vRotateKts, $timeScale, 1500);

        $segments[] = $this->makeMovingSegment(
            phase: 'TAKEOFF_ROLL',
            kind: 'polyline',
            points: $rollPts,
            vStartKts: 0.0,
            vEndKts: $vRotateKts,
            accelProfile: 'linear',
            altStartFt: $origElevFt,
            altEndFt: $origElevFt + 50,
            altProfile: 'takeoff_rotation',
            startMs: $cursorMs,
            durMs: $rollDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $origGroundWindKts,
            extra: [
                'heading_start' => round(TrajectoryEvaluator::wrapDeg($origRwyHdg), 2),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg($origRwyHdg), 2),
            ]
        );
        $cursorMs += $rollDurMs;
        $cumDistKm += $rollLenKm;

        $airborneAtMs = $cursorMs;

        // 6-11. AIRBORNE ROUTE: SID_CLIMB -> ENROUTE_CRUISE -> Dubins STAR_APPROACH (11km straight 3° ILS) -> FLARE_ROLLOUT -> TAXI_IN -> OFFBOARDING
        $airSegments = $this->buildAirborneAndArrivalSegments(
            startPt: $liftoffPt,
            startHeadingDeg: $origRwyHdg,
            startAltFt: $origElevFt + 50,
            startGsKts: $vRotateKts,
            enrouteWaypoints: $rawWaypoints,
            destRunway: $destRunway,
            destGate: $destGate,
            destMetar: $destMetar,
            cruiseAltFt: $cruiseAltFt,
            cruiseTasKts: $cruiseTasKts,
            cruiseGsKts: $cruiseGsKts,
            vRefKts: $vRefKts,
            climbFpm: $climbFpm,
            descentFpm: $descentFpm,
            maxBankDeg: $maxBankDeg,
            windComponentKts: $windComponentKts,
            timeScale: $timeScale,
            cursorMs: $cursorMs,
            cumDistKm: $cumDistKm,
            plane: $plane,
            isMidFlightRebuild: false,
            offboardingGameSec: isset($options['offboarding_game_sec'])
                ? (float) $options['offboarding_game_sec']
                : $this->estimateOffboardingGameSec($flight, $plane),
            startWindKts: $origGroundWindKts,
            isExpedited: false,
        );

        foreach ($airSegments['segments'] as $seg) {
            $segments[] = $seg;
        }

        $totalDistKm = $airSegments['total_dist_km'];
        $endMs = $airSegments['end_ms'];
        $touchdownAtMs = $airSegments['touchdown_ms'];
        $arrivedGateAtMs = $airSegments['arrived_gate_ms'];

        return [
            'version' => 1,
            'route_version' => max(1, (int) ($flight->route_version ?? 1)),
            'time_scale' => round($timeScale, 4),
            'speed_mode' => $speedMode,
            'base_cruise_tas_kts' => round($baseCruiseTasKts, 2),
            'total_distance_km' => round($totalDistKm, 2),
            'air_distance_km' => round(max(1.0, $totalDistKm - $cumDistKm), 2),
            'cruise_alt_ft' => $cruiseAltFt,
            'cruise_tas_kts' => (int) round($cruiseTasKts),
            'cruise_gs_kts' => (int) round($cruiseGsKts),
            'cruise_mach' => round($cruiseMach, 3),
            'max_bank_deg' => round($maxBankDeg, 1),
            'wind_component_kts' => round($windComponentKts, 1),
            'origin_elev_ft' => $origElevFt,
            'dest_elev_ft' => $destElevFt,
            'origin_iata' => $origIata,
            'dest_iata' => $destIata,
            'dep_runway' => (string) ($originRunway['runway_id'] ?? ''),
            'arr_runway' => (string) ($destRunway['runway_id'] ?? ''),
            'dep_gate' => (string) $origGate['gate_code'],
            'arr_gate' => (string) $destGate['gate_code'],
            'start_ms' => (int) $startAt->getTimestampMs(),
            'taxi_out_at_ms' => $taxiOutAtMs,
            'departed_at_ms' => $departedAtMs,
            'airborne_ms' => $airborneAtMs,
            'touchdown_ms' => $touchdownAtMs,
            'arrived_gate_ms' => $arrivedGateAtMs,
            'end_ms' => $endMs,
            'segments' => $segments,
        ];
    }

    /**
     * Rebuilds a flight's remaining trajectory mid-flight (RTB, NOTAM detour, Weather Deviation,
     * Direct-To, Priority Approach, or Emergency Diversion).
     * NEVER wipes the flown trail! Appends flown portion to flown_history_json, caps cruise altitude
     * by physical climb+descent feasibility for remaining distance, generates a smooth bank-limited turn
     * from live (lat, lng, heading_deg), and increments route_version.
     *
     * @param  array<string, mixed>  $liveState
     * @param  array<int, array{0: float, 1: float}>  $newWaypoints
     * @param  array<string, mixed>  $destRunway
     * @param  array<string, mixed>  $destMetar
     * @return array<string, mixed>
     */
    public function rebuildMidFlightTrajectory(
        Flight $flight,
        array $liveState,
        array $newWaypoints,
        array $destRunway,
        array $destMetar,
        float $windComponentKts,
        float $effectiveTimeScale,
        string $reason = 'reroute',
    ): array {
        $flight->loadMissing(['airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport']);
        $plane = $flight->airlineAirplane?->airplane;
        $mode = $flight->flight_mode ?? ($flight->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER);
        $timeScale = max(0.0167, $effectiveTimeScale);

        $oldTraj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $nowMs = (int) ($liveState['at_ms'] ?? now()->getTimestampMs());

        // 1. Preserve every flown coordinate permanently in flown_history_json (ZERO trail wipes!)
        $existingHistory = is_array($flight->flown_history_json) ? $flight->flown_history_json : [];
        $flownSlice = $this->extractFlownCoordsUpTo($oldTraj, $nowMs, $liveState);
        if (count($flownSlice) >= 2) {
            $existingHistory[] = $flownSlice;
        }
        $newRouteVersion = max(1, (int) ($flight->route_version ?? ($oldTraj['route_version'] ?? 1))) + 1;

        $flight->flown_history_json = $existingHistory;
        $flight->route_version = $newRouteVersion;

        $livePt = [(float) $liveState['lng'], (float) $liveState['lat']];
        $liveHeading = (float) ($liveState['heading_deg'] ?? 0.0);
        $liveAltFt = max(1500, (int) ($liveState['alt_ft'] ?? ($flight->cleared_cruise_alt_ft ?: 32000)));
        $liveGsKts = max(120.0, (float) ($liveState['gs_kts'] ?? (($plane?->speed_kmh ?? 820) / self::KTS_TO_KMH)));
        $liveWindKts = (float) ($liveState['wind_kts'] ?? $windComponentKts);
        $flownKmSoFar = max(0.0, (float) ($liveState['flown_km'] ?? 0.0));

        // Aerodynamic performance (respects active speed mode & emergency speed penalties without compounding!)
        $speedMode = $flight->activeSpeedMode();
        $speedFactor = $this->speedModeFactor($speedMode);
        if ($reason === 'engine_failure' || $flight->emergency_type?->value === 'engine_failure') {
            $speedFactor = (float) config('game.emergency.engine_failure_speed_factor', 0.78);
        } elseif ($reason === 'econ_speed') {
            $speedFactor = 0.93;
        } elseif ($reason === 'high_speed') {
            $speedFactor = 1.06;
        } elseif ($reason === 'priority_approach') {
            $speedFactor = max($speedFactor, 1.04);
        }

        $baseCruiseTasKts = isset($oldTraj['base_cruise_tas_kts'])
            ? (float) $oldTraj['base_cruise_tas_kts']
            : max(120.0, ((float) ($plane?->speed_kmh ?? 820)) / self::KTS_TO_KMH);
        $cruiseTasKts = max(120.0, $baseCruiseTasKts * $speedFactor);
        $cruiseGsKts = max(100.0, $cruiseTasKts + $windComponentKts);
        $vRefKts = max(70.0, (float) ($plane?->v_ref_kts ?? 134));
        $climbFpm = max(500.0, (float) ($plane?->climb_fpm ?? 2200));
        $descentFpm = max(500.0, (float) ($plane?->descent_fpm ?? 1800));
        $maxBankDeg = max(15.0, min(30.0, (float) ($plane?->max_bank_deg ?? 25)));

        $destIata = strtoupper((string) ($destRunway['iata'] ?? 'DIV'));
        $destElevFt = (int) ($destRunway['elevation_ft'] ?? 0);
        $destGate = $this->resolveGateSpec($destIata, $mode, $destRunway, []);

        // Normalize waypoints so they begin cleanly at livePt
        $cleanWaypoints = [$livePt];
        foreach ($newWaypoints as $wp) {
            if (! is_array($wp) || count($wp) < 2) {
                continue;
            }
            $last = $cleanWaypoints[count($cleanWaypoints) - 1];
            if (TrajectoryEvaluator::haversineKm($last[1], $last[0], (float) $wp[1], (float) $wp[0]) > 2.0) {
                $cleanWaypoints[] = [(float) $wp[0], (float) $wp[1]];
            }
        }
        if (count($cleanWaypoints) < 2) {
            $cleanWaypoints[] = $destRunway['threshold_start'];
        }

        // Physical climb+descent altitude cap for remaining distance (NEVER rocket 6,000 -> 35,000 ft near destination!)
        $remRouteKm = max(5.0, $this->polylineDistanceKm($cleanWaypoints));
        $targetAltFt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: $liveAltFt);
        if ($reason === 'cabin_depressurization' || $flight->emergency_type?->value === 'cabin_depressurization') {
            $targetAltFt = min($targetAltFt, (int) config('game.emergency.depressurization_target_alt_ft', 10000));
        } elseif ($reason === 'engine_failure' || $flight->emergency_type?->value === 'engine_failure') {
            $targetAltFt = min($targetAltFt, (int) config('game.emergency.engine_failure_max_fl_ft', 26000));
        }

        $feasibleAltFt = $destElevFt + max(2500, (int) round($remRouteKm * 92.0));
        if ($remRouteKm < 150.0) {
            // Already within terminal approach/descent zone: never climb above current altitude or terminal IAF altitude!
            $feasibleAltFt = min($feasibleAltFt, max($liveAltFt, $destElevFt + 3400));
        } elseif ($liveAltFt < ($targetAltFt - 4000) && $remRouteKm < 260.0) {
            $feasibleAltFt = min($feasibleAltFt, $liveAltFt + (int) round($remRouteKm * 35.0));
        }
        $targetAltFt = max($destElevFt + 2000, min($targetAltFt, $feasibleAltFt));

        [, $effectiveMach] = TrajectoryEvaluator::isaAirspeeds($cruiseTasKts, (float) $targetAltFt);

        $built = $this->buildAirborneAndArrivalSegments(
            startPt: $livePt,
            startHeadingDeg: $liveHeading,
            startAltFt: $liveAltFt,
            startGsKts: $liveGsKts,
            enrouteWaypoints: $cleanWaypoints,
            destRunway: $destRunway,
            destGate: $destGate,
            destMetar: $destMetar,
            cruiseAltFt: $targetAltFt,
            cruiseTasKts: $cruiseTasKts,
            cruiseGsKts: $cruiseGsKts,
            vRefKts: $vRefKts,
            climbFpm: $climbFpm,
            descentFpm: $descentFpm,
            maxBankDeg: $maxBankDeg,
            windComponentKts: $windComponentKts,
            timeScale: $timeScale,
            cursorMs: $nowMs,
            cumDistKm: $flownKmSoFar,
            plane: $plane,
            isMidFlightRebuild: true,
            offboardingGameSec: $this->estimateOffboardingGameSec($flight, $plane),
            startWindKts: $liveWindKts,
            isExpedited: $reason === 'priority_approach',
        );

        return [
            'version' => 1,
            'route_version' => $newRouteVersion,
            'rebuild_reason' => $reason,
            'time_scale' => round($timeScale, 4),
            'speed_mode' => $speedMode,
            'base_cruise_tas_kts' => round($baseCruiseTasKts, 2),
            'total_distance_km' => round($built['total_dist_km'], 2),
            'air_distance_km' => round(max(1.0, $built['total_dist_km'] - $flownKmSoFar), 2),
            'cruise_alt_ft' => $targetAltFt,
            'cruise_tas_kts' => (int) round($cruiseTasKts),
            'cruise_gs_kts' => (int) round($cruiseGsKts),
            'cruise_mach' => round($effectiveMach, 3),
            'max_bank_deg' => round($maxBankDeg, 1),
            'wind_component_kts' => round($windComponentKts, 1),
            'origin_elev_ft' => (int) ($oldTraj['origin_elev_ft'] ?? 0),
            'dest_elev_ft' => $destElevFt,
            'origin_iata' => (string) ($oldTraj['origin_iata'] ?? ($flight->originAirport?->airport?->iata_code ?? '')),
            'dest_iata' => $destIata,
            'dep_runway' => (string) ($oldTraj['dep_runway'] ?? ($flight->active_runway_dep ?? '')),
            'arr_runway' => (string) ($destRunway['runway_id'] ?? ''),
            'dep_gate' => (string) ($oldTraj['dep_gate'] ?? ($flight->assigned_gate_code ?? '')),
            'arr_gate' => (string) $destGate['gate_code'],
            'start_ms' => (int) ($oldTraj['start_ms'] ?? $nowMs),
            'taxi_out_at_ms' => (int) ($oldTraj['taxi_out_at_ms'] ?? $nowMs),
            'departed_at_ms' => (int) ($oldTraj['departed_at_ms'] ?? $nowMs),
            'airborne_ms' => (int) ($oldTraj['airborne_ms'] ?? $nowMs),
            'touchdown_ms' => $built['touchdown_ms'],
            'arrived_gate_ms' => $built['arrived_gate_ms'],
            'end_ms' => $built['end_ms'],
            'flown_history' => $existingHistory,
            'segments' => $built['segments'],
        ];
    }

    /**
     * Real STEP_CLIMB_FL execution:
     * Slices current trajectory_json at $now->getTimestampMs(), inserts a smooth climb/descent transition
     * segment (liveAlt -> targetAlt at 1500-2000 fpm), updates subsequent cruise segments' altitudes to
     * $targetAltFt, adjusts descent start (TOD_nm ≈ ΔFL / 3), and increments route_version.
     *
     * @return array{trajectory: array<string, mixed>, timestamps: array<string, ?Carbon>, route_version: int}
     */
    public function applyStepClimbToTrajectory(
        Flight $flight,
        int $targetAltFt,
        CarbonInterface $now,
        float $effectiveTimeScale,
    ): array {
        $traj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $segments = $traj['segments'] ?? [];
        $newVersion = max(1, (int) ($flight->route_version ?? ($traj['route_version'] ?? 1))) + 1;

        if (empty($segments)) {
            $traj['route_version'] = $newVersion;
            $traj['cruise_alt_ft'] = $targetAltFt;

            return [
                'trajectory' => $traj,
                'timestamps' => $this->extractTimestampsFromTrajectory($traj),
                'route_version' => $newVersion,
            ];
        }

        $nowMs = (int) $now->getTimestampMs();
        $timeScale = max(0.0167, $effectiveTimeScale);
        $live = TrajectoryEvaluator::evaluateTrajectory($traj, $nowMs, 0);
        $segIdx = (int) $live['segment_index'];
        $liveAltFt = (int) $live['alt_ft'];
        $liveGsKts = max(120.0, (float) ($live['gs_kts'] ?: ($traj['cruise_gs_kts'] ?? 430.0)));
        $livePt = [(float) $live['lng'], (float) $live['lat']];
        $liveHdg = (float) $live['heading_deg'];
        $liveWind = (float) ($live['wind_kts'] ?? ($traj['wind_component_kts'] ?? 0.0));
        $destElevFt = (int) ($traj['dest_elev_ft'] ?? 0);
        $cruiseWind = (float) ($traj['wind_component_kts'] ?? $liveWind);
        $cruiseGsKts = max(120.0, (float) ($traj['cruise_gs_kts'] ?? $liveGsKts));

        $newSegments = [];
        // Keep completed segments before $segIdx untouched
        for ($i = 0; $i < $segIdx; $i++) {
            $newSegments[] = $segments[$i];
        }

        $activeSeg = $segments[$segIdx];
        $activePhase = (string) ($activeSeg['phase'] ?? '');
        $activeKind = (string) ($activeSeg['kind'] ?? 'geodesic');

        // If on ground, holding, or already in terminal STAR/ILS, just update metadata cleanly
        if (TrajectoryEvaluator::isGroundPhase($activePhase)
            || $activeKind === 'stationary'
            || $activeKind === 'holding'
            || ! empty($activeSeg['is_terminal_star'])
            || ! empty($activeSeg['is_ils_final'])) {
            for ($i = $segIdx; $i < count($segments); $i++) {
                $s = $segments[$i];
                if (($s['phase'] ?? '') === 'ENROUTE_CRUISE') {
                    $s['start_alt_ft'] = $targetAltFt;
                    $s['end_alt_ft'] = $targetAltFt;
                }
                $newSegments[] = $s;
            }
            $traj['cruise_alt_ft'] = $targetAltFt;
            $traj['route_version'] = $newVersion;
            $traj['segments'] = $newSegments;
            $this->syncTrajectoryMilestones($traj);

            return [
                'trajectory' => $traj,
                'timestamps' => $this->extractTimestampsFromTrajectory($traj),
                'route_version' => $newVersion,
            ];
        }

        // 1. Slice active segment's completed past half up to $nowMs
        $segCumStart = (float) ($activeSeg['cum_dist_start_km'] ?? 0.0);
        $segLenKm = max(0.001, (float) ($activeSeg['length_km'] ?? 0.001));
        $segFlownKm = TrajectoryEvaluator::clamp((float) ($live['seg_dist_km'] ?? ($live['flown_km'] - $segCumStart)), 0.0, $segLenKm);
        $activePts = $activeSeg['points'] ?? [];
        $activeCum = $activeSeg['cum_pts_km'] ?? $this->buildCumDistances($activePts);

        if ($segFlownKm > 0.05 && $nowMs > (int) ($activeSeg['start_ms'] ?? 0)) {
            $pastPts = $this->slicePolylineByKm($activePts, $activeCum, 0.0, $segFlownKm);
            if (count($pastPts) >= 2) {
                $pastSeg = $activeSeg;
                $pastSeg['end_ms'] = $nowMs;
                $pastSeg['end_alt_ft'] = $liveAltFt;
                $pastSeg['v_end_kts'] = round($liveGsKts, 2);
                $pastSeg['wind_end_kts'] = round($liveWind, 1);
                $pastSeg['points'] = $this->roundPoints($pastPts);
                $pastSeg['cum_pts_km'] = $this->buildCumDistances($pastSeg['points']);
                $pastSeg['length_km'] = round((float) ($pastSeg['cum_pts_km'][count($pastSeg['cum_pts_km']) - 1] ?? $segFlownKm), 4);
                $pastSeg['heading_end'] = round(TrajectoryEvaluator::wrapDeg($liveHdg), 2);
                $newSegments[] = $pastSeg;
            }
        }

        // 2. Collect remaining en-route airway polyline up to the first terminal STAR/ILS/ground segment
        $remEnroutePts = [$livePt];
        $tailStartIdx = count($segments);
        $starEntryAltFt = min($targetAltFt, $destElevFt + 3400);
        $starEndV = $cruiseGsKts;
        $starEndWind = $cruiseWind;
        $starEndHdg = $liveHdg;

        for ($i = $segIdx; $i < count($segments); $i++) {
            $s = $segments[$i];
            $ph = (string) ($s['phase'] ?? '');
            $kd = (string) ($s['kind'] ?? 'geodesic');
            if (TrajectoryEvaluator::isGroundPhase($ph)
                || $kd === 'stationary'
                || $kd === 'holding'
                || ! empty($s['is_terminal_star'])
                || ! empty($s['is_ils_final'])) {
                $tailStartIdx = $i;
                if (isset($s['start_alt_ft'])) {
                    $starEntryAltFt = min($targetAltFt, (int) $s['start_alt_ft']);
                }
                if (isset($s['v_start_kts']) && (float) $s['v_start_kts'] > 80.0) {
                    $starEndV = (float) $s['v_start_kts'];
                }
                if (isset($s['wind_start_kts'])) {
                    $starEndWind = (float) $s['wind_start_kts'];
                }
                if (isset($s['heading_start'])) {
                    $starEndHdg = (float) $s['heading_start'];
                }
                break;
            }

            $pts = $s['points'] ?? [];
            $cum = $s['cum_pts_km'] ?? $this->buildCumDistances($pts);
            $slice = ($i === $segIdx)
                ? $this->slicePolylineByKm($pts, $cum, $segFlownKm, (float) ($cum[count($cum) - 1] ?? 0.0))
                : $pts;
            foreach ($slice as $pt) {
                $remEnroutePts[] = $pt;
            }
            $starEntryAltFt = min($targetAltFt, (int) ($s['end_alt_ft'] ?? $starEntryAltFt));
            $starEndV = max(130.0, (float) ($s['v_end_kts'] ?? $starEndV));
            $starEndWind = (float) ($s['wind_end_kts'] ?? ($s['wind_kts'] ?? $starEndWind));
            $starEndHdg = (float) ($s['heading_end'] ?? $starEndHdg);
        }

        $remEnroutePts = $this->dedupePoints($remEnroutePts, 0.02);
        $remCum = $this->buildCumDistances($remEnroutePts);
        $remLenKm = (float) ($remCum[count($remCum) - 1] ?? 0.0);

        $cursorMs = $nowMs;
        $cumDistKm = (float) ($live['flown_km'] ?? ($segCumStart + $segFlownKm));

        if ($remLenKm >= 1.0 && count($remEnroutePts) >= 2) {
            // Step transition segment: 1,500-2,000 fpm (1800 climb / 1600 descent)
            $deltaAltFt = $targetAltFt - $liveAltFt;
            $rateFpm = $deltaAltFt >= 0 ? 1800.0 : 1600.0;
            $stepGameMin = abs($deltaAltFt) / $rateFpm;
            $stepDistKm = abs($deltaAltFt) >= 100
                ? max(4.0, ($stepGameMin / 60.0) * ($cruiseGsKts * self::KTS_TO_KMH))
                : 0.0;

            // Recalculated physical TOD (TOD_nm ≈ ΔFL / 3 => Δalt_ft / 1000 * 3 * 1.852 km)
            $deltaDescFt = max(0, $targetAltFt - $starEntryAltFt);
            $todDistKm = $deltaDescFt > 200
                ? max(12.0, ($deltaDescFt / 1000.0) * 3.0 * self::KTS_TO_KMH)
                : 0.0;

            if (($stepDistKm + $todDistKm) > ($remLenKm * 0.88)) {
                $sc = ($remLenKm * 0.88) / max(1.0, $stepDistKm + $todDistKm);
                $stepDistKm *= $sc;
                $todDistKm *= $sc;
            }
            $todAtKm = max($stepDistKm, $remLenKm - $todDistKm);

            // 2a. Smooth Step Climb / Descent Transition Segment
            if ($stepDistKm >= 0.8 && abs($deltaAltFt) >= 100) {
                $stepPts = $this->slicePolylineByKm($remEnroutePts, $remCum, 0.0, $stepDistKm);
                $stepLenKm = max(0.5, $this->polylineDistanceKm($stepPts));
                $stepDurMs = $this->distanceDurationRealMs($stepLenKm, $liveGsKts, $cruiseGsKts, $timeScale, 1200);

                $newSegments[] = $this->makeMovingSegment(
                    phase: 'ENROUTE_CRUISE',
                    kind: 'geodesic',
                    points: $stepPts,
                    vStartKts: $liveGsKts,
                    vEndKts: $cruiseGsKts,
                    accelProfile: abs($cruiseGsKts - $liveGsKts) < 2.0 ? 'constant' : 'scurve',
                    altStartFt: $liveAltFt,
                    altEndFt: $targetAltFt,
                    altProfile: 'scurve',
                    startMs: $cursorMs,
                    durMs: $stepDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: ($liveWind + $cruiseWind) * 0.5,
                    extra: [
                        'wind_start_kts' => round($liveWind, 1),
                        'wind_end_kts' => round($cruiseWind, 1),
                        'heading_start' => round(TrajectoryEvaluator::wrapDeg($liveHdg), 2),
                    ]
                );
                $cursorMs += $stepDurMs;
                $cumDistKm += $stepLenKm;
                $liveGsKts = $cruiseGsKts;
                $liveWind = $cruiseWind;
            }

            // 2b. Updated Cruise Segment at $targetAltFt
            if (($todAtKm - $stepDistKm) > 1.0) {
                $cruisePts = $this->slicePolylineByKm($remEnroutePts, $remCum, $stepDistKm, $todAtKm);
                $cruiseLenKm = max(0.5, $this->polylineDistanceKm($cruisePts));
                $cruiseDurMs = $this->distanceDurationRealMs($cruiseLenKm, $liveGsKts, $cruiseGsKts, $timeScale, 1000);

                $newSegments[] = $this->makeMovingSegment(
                    phase: 'ENROUTE_CRUISE',
                    kind: 'geodesic',
                    points: $cruisePts,
                    vStartKts: $liveGsKts,
                    vEndKts: $cruiseGsKts,
                    accelProfile: abs($cruiseGsKts - $liveGsKts) < 2.0 ? 'constant' : 'scurve',
                    altStartFt: $targetAltFt,
                    altEndFt: $targetAltFt,
                    altProfile: 'linear',
                    startMs: $cursorMs,
                    durMs: $cruiseDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: $cruiseWind,
                    extra: [
                        'wind_start_kts' => round($liveWind, 1),
                        'wind_end_kts' => round($cruiseWind, 1),
                    ]
                );
                $cursorMs += $cruiseDurMs;
                $cumDistKm += $cruiseLenKm;
                $liveGsKts = $cruiseGsKts;
                $liveWind = $cruiseWind;
            }

            // 2c. Adjusted STAR_APPROACH Descent (new TOD -> terminal STAR entry)
            if (($remLenKm - $todAtKm) > 0.8) {
                $descPts = $this->slicePolylineByKm($remEnroutePts, $remCum, $todAtKm, $remLenKm);
                $descLenKm = max(0.5, $this->polylineDistanceKm($descPts));
                $descDurMs = $this->distanceDurationRealMs($descLenKm, $liveGsKts, $starEndV, $timeScale, 1200);

                $newSegments[] = $this->makeMovingSegment(
                    phase: 'STAR_APPROACH',
                    kind: 'geodesic',
                    points: $descPts,
                    vStartKts: $liveGsKts,
                    vEndKts: $starEndV,
                    accelProfile: 'scurve',
                    altStartFt: $targetAltFt,
                    altEndFt: $starEntryAltFt,
                    altProfile: 'hermite',
                    startMs: $cursorMs,
                    durMs: $descDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: ($liveWind + $starEndWind) * 0.5,
                    extra: [
                        'wind_start_kts' => round($liveWind, 1),
                        'wind_end_kts' => round($starEndWind, 1),
                        'vs_start_fpm' => 0.0,
                        'vs_end_fpm' => -950.0,
                        'heading_end' => round(TrajectoryEvaluator::wrapDeg($starEndHdg), 2),
                    ]
                );
                $cursorMs += $descDurMs;
                $cumDistKm += $descLenKm;
            }
        }

        // 3. Re-attach untouched terminal STAR + ILS + Ground segments shifted seamlessly in time & distance
        for ($i = $tailStartIdx; $i < count($segments); $i++) {
            $seg = $segments[$i];
            $durMs = max(500, (int) ($seg['end_ms'] ?? 0) - (int) ($seg['start_ms'] ?? 0));
            $seg['start_ms'] = $cursorMs;
            $seg['end_ms'] = $cursorMs + $durMs;
            $seg['cum_dist_start_km'] = round($cumDistKm, 3);
            $cursorMs += $durMs;
            $cumDistKm += max(0.0, (float) ($seg['length_km'] ?? 0.0));
            $newSegments[] = $seg;
        }

        $traj['cruise_alt_ft'] = $targetAltFt;
        $traj['route_version'] = $newVersion;
        $traj['time_scale'] = round($timeScale, 4);
        $traj['total_distance_km'] = round($cumDistKm, 2);
        $traj['segments'] = $newSegments;
        $this->syncTrajectoryMilestones($traj);

        return [
            'trajectory' => $traj,
            'timestamps' => $this->extractTimestampsFromTrajectory($traj),
            'route_version' => $newVersion,
        ];
    }

    /**
     * Real 3-mode SPEED_CHANGE execution ('econ' = 0.93x, 'normal' = 1.00x, 'high_speed' = 1.06x).
     * Computes speeds strictly from baseline cruise TAS/GS (NEVER mutates traj['time_scale'] and NEVER compounds!).
     * Updates v_start_kts / v_end_kts on future airborne cruise/climb segments, recomputes exact segment
     * start_ms / end_ms using match $effectiveTimeScale, and increments route_version.
     *
     * @return array{trajectory: array<string, mixed>, timestamps: array<string, ?Carbon>, route_version: int, effective_gs_kts: int, effective_mach: float}
     */
    public function applySpeedModeToTrajectory(
        Flight $flight,
        string $speedMode,
        CarbonInterface $now,
        float $effectiveTimeScale,
    ): array {
        $flight->loadMissing('airlineAirplane.airplane');
        $plane = $flight->airlineAirplane?->airplane;

        $normalizedMode = match (strtolower(trim($speedMode))) {
            'econ' => 'econ',
            'high_speed', 'fast', 'max' => 'high_speed',
            default => 'normal',
        };
        $speedFactor = $this->speedModeFactor($normalizedMode);
        if ($flight->emergency_type?->value === 'engine_failure') {
            $speedFactor *= (float) config('game.emergency.engine_failure_speed_factor', 0.78);
        }

        $traj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $segments = $traj['segments'] ?? [];
        $timeScale = max(0.0167, $effectiveTimeScale);
        $newVersion = max(1, (int) ($flight->route_version ?? ($traj['route_version'] ?? 1))) + 1;

        $baseCruiseTasKts = isset($traj['base_cruise_tas_kts']) && (float) $traj['base_cruise_tas_kts'] > 80.0
            ? (float) $traj['base_cruise_tas_kts']
            : max(120.0, ((float) ($plane?->speed_kmh ?? 820)) / self::KTS_TO_KMH);
        $windKts = (float) ($traj['wind_component_kts'] ?? ($flight->wind_component_kts ?? 0.0));
        $newCruiseTasKts = max(120.0, $baseCruiseTasKts * $speedFactor);
        $newCruiseGsKts = max(100.0, $newCruiseTasKts + $windKts);
        $cruiseAltFt = (int) ($traj['cruise_alt_ft'] ?? ($flight->cleared_cruise_alt_ft ?: ($plane?->cruise_altitude_ft ?? 35000)));
        [, $effectiveMach] = TrajectoryEvaluator::isaAirspeeds($newCruiseTasKts, (float) $cruiseAltFt);

        if (empty($segments)) {
            $traj['speed_mode'] = $normalizedMode;
            $traj['base_cruise_tas_kts'] = round($baseCruiseTasKts, 2);
            $traj['cruise_tas_kts'] = (int) round($newCruiseTasKts);
            $traj['cruise_gs_kts'] = (int) round($newCruiseGsKts);
            $traj['cruise_mach'] = round($effectiveMach, 3);
            $traj['route_version'] = $newVersion;

            return [
                'trajectory' => $traj,
                'timestamps' => $this->extractTimestampsFromTrajectory($traj),
                'route_version' => $newVersion,
                'effective_gs_kts' => (int) round($newCruiseGsKts),
                'effective_mach' => round($effectiveMach, 3),
            ];
        }

        $nowMs = (int) $now->getTimestampMs();
        $live = TrajectoryEvaluator::evaluateTrajectory($traj, $nowMs, 0);
        $segIdx = (int) $live['segment_index'];
        $liveGsKts = max(90.0, (float) ($live['gs_kts'] ?: $newCruiseGsKts));
        $liveAltFt = (int) $live['alt_ft'];
        $liveHdg = (float) $live['heading_deg'];
        $liveWind = (float) ($live['wind_kts'] ?? $windKts);
        $destElevFt = (int) ($traj['dest_elev_ft'] ?? 0);

        $newSegments = [];
        for ($i = 0; $i < $segIdx; $i++) {
            $newSegments[] = $segments[$i];
        }

        $cursorMs = $nowMs;
        $prevEndV = $liveGsKts;

        for ($i = $segIdx; $i < count($segments); $i++) {
            $seg = $segments[$i];
            $ph = (string) ($seg['phase'] ?? '');
            $kd = (string) ($seg['kind'] ?? 'geodesic');
            $oldStart = (int) ($seg['start_ms'] ?? $cursorMs);
            $oldEnd = max($oldStart + 500, (int) ($seg['end_ms'] ?? ($oldStart + 500)));
            $oldDur = $oldEnd - $oldStart;

            $isCruiseEditable = ($ph === 'ENROUTE_CRUISE')
                || ($ph === 'SID_CLIMB' && (int) ($seg['end_alt_ft'] ?? 0) > 10000)
                || ($ph === 'STAR_APPROACH' && empty($seg['is_terminal_star']) && empty($seg['is_ils_final']) && (int) ($seg['start_alt_ft'] ?? 0) > ($destElevFt + 4500));

            if ($i === $segIdx) {
                if ($isCruiseEditable && $kd !== 'stationary' && $kd !== 'holding' && ! empty($seg['points'])) {
                    $segLenKm = max(0.001, (float) ($seg['length_km'] ?? 0.001));
                    $segCumStart = (float) ($seg['cum_dist_start_km'] ?? 0.0);
                    $segFlownKm = TrajectoryEvaluator::clamp((float) ($live['seg_dist_km'] ?? ($live['flown_km'] - $segCumStart)), 0.0, $segLenKm);
                    $pts = $seg['points'];
                    $cum = $seg['cum_pts_km'] ?? $this->buildCumDistances($pts);

                    // Past portion up to $nowMs
                    if ($segFlownKm > 0.05 && $nowMs > $oldStart) {
                        $pastPts = $this->slicePolylineByKm($pts, $cum, 0.0, $segFlownKm);
                        if (count($pastPts) >= 2) {
                            $pastSeg = $seg;
                            $pastSeg['end_ms'] = $nowMs;
                            $pastSeg['end_alt_ft'] = $liveAltFt;
                            $pastSeg['v_end_kts'] = round($liveGsKts, 2);
                            $pastSeg['wind_end_kts'] = round($liveWind, 1);
                            $pastSeg['points'] = $this->roundPoints($pastPts);
                            $pastSeg['cum_pts_km'] = $this->buildCumDistances($pastSeg['points']);
                            $pastSeg['length_km'] = round((float) ($pastSeg['cum_pts_km'][count($pastSeg['cum_pts_km']) - 1] ?? $segFlownKm), 4);
                            $pastSeg['heading_end'] = round(TrajectoryEvaluator::wrapDeg($liveHdg), 2);
                            $newSegments[] = $pastSeg;
                        }
                    }

                    // Remaining portion of active segment with smooth speed transition to $newCruiseGsKts
                    $remPts = $this->slicePolylineByKm($pts, $cum, $segFlownKm, (float) ($cum[count($cum) - 1] ?? $segLenKm));
                    $remLenKm = max(0.05, $this->polylineDistanceKm($remPts));
                    if (count($remPts) >= 2 && $remLenKm > 0.05) {
                        $targetEndV = ($ph === 'STAR_APPROACH')
                            ? max(130.0, (float) ($seg['v_end_kts'] ?? 210.0))
                            : $newCruiseGsKts;
                        // On cruise segment, ramp smoothly from $liveGsKts -> $newCruiseGsKts over first ~35 km then hold $newCruiseGsKts
                        if ($ph === 'ENROUTE_CRUISE' && $remLenKm > 45.0 && abs($liveGsKts - $newCruiseGsKts) >= 2.0) {
                            $remCum = $this->buildCumDistances($remPts);
                            $rampKm = min(35.0, $remLenKm * 0.25);

                            $rampPts = $this->slicePolylineByKm($remPts, $remCum, 0.0, $rampKm);
                            $rampLen = max(0.5, $this->polylineDistanceKm($rampPts));
                            $rampDur = $this->distanceDurationRealMs($rampLen, $liveGsKts, $newCruiseGsKts, $timeScale, 800);
                            $rampSeg = $seg;
                            $rampSeg['start_ms'] = $cursorMs;
                            $rampSeg['end_ms'] = $cursorMs + $rampDur;
                            $rampSeg['start_alt_ft'] = $liveAltFt;
                            $rampSeg['end_alt_ft'] = (int) ($seg['end_alt_ft'] ?? $liveAltFt);
                            $rampSeg['v_start_kts'] = round($liveGsKts, 2);
                            $rampSeg['v_end_kts'] = round($newCruiseGsKts, 2);
                            $rampSeg['accel_profile'] = 'scurve';
                            $rampSeg['wind_start_kts'] = round($liveWind, 1);
                            $rampSeg['points'] = $this->roundPoints($rampPts);
                            $rampSeg['cum_pts_km'] = $this->buildCumDistances($rampSeg['points']);
                            $rampSeg['length_km'] = round($rampLen, 4);
                            $rampSeg['cum_dist_start_km'] = round($segCumStart + $segFlownKm, 3);
                            $rampSeg['heading_start'] = round(TrajectoryEvaluator::wrapDeg($liveHdg), 2);
                            $newSegments[] = $rampSeg;
                            $cursorMs += $rampDur;

                            $holdPts = $this->slicePolylineByKm($remPts, $remCum, $rampKm, $remLenKm);
                            $holdLen = max(0.5, $this->polylineDistanceKm($holdPts));
                            $holdDur = $this->distanceDurationRealMs($holdLen, $newCruiseGsKts, $newCruiseGsKts, $timeScale, 800);
                            $holdSeg = $seg;
                            $holdSeg['start_ms'] = $cursorMs;
                            $holdSeg['end_ms'] = $cursorMs + $holdDur;
                            $holdSeg['start_alt_ft'] = (int) ($seg['end_alt_ft'] ?? $liveAltFt);
                            $holdSeg['end_alt_ft'] = (int) ($seg['end_alt_ft'] ?? $liveAltFt);
                            $holdSeg['v_start_kts'] = round($newCruiseGsKts, 2);
                            $holdSeg['v_end_kts'] = round($newCruiseGsKts, 2);
                            $holdSeg['accel_profile'] = 'constant';
                            $holdSeg['points'] = $this->roundPoints($holdPts);
                            $holdSeg['cum_pts_km'] = $this->buildCumDistances($holdSeg['points']);
                            $holdSeg['length_km'] = round($holdLen, 4);
                            $holdSeg['cum_dist_start_km'] = round($segCumStart + $segFlownKm + $rampLen, 3);
                            $newSegments[] = $holdSeg;
                            $cursorMs += $holdDur;
                            $prevEndV = $newCruiseGsKts;
                        } else {
                            $vStart = $ph === 'ENROUTE_CRUISE' ? $newCruiseGsKts : $liveGsKts;
                            $remDur = $this->distanceDurationRealMs($remLenKm, $vStart, $targetEndV, $timeScale, 800);
                            $futSeg = $seg;
                            $futSeg['start_ms'] = $cursorMs;
                            $futSeg['end_ms'] = $cursorMs + $remDur;
                            $futSeg['start_alt_ft'] = $liveAltFt;
                            $futSeg['v_start_kts'] = round($vStart, 2);
                            $futSeg['v_end_kts'] = round($targetEndV, 2);
                            $futSeg['accel_profile'] = abs($targetEndV - $vStart) < 2.0 ? 'constant' : 'scurve';
                            $futSeg['wind_start_kts'] = round($liveWind, 1);
                            $futSeg['points'] = $this->roundPoints($remPts);
                            $futSeg['cum_pts_km'] = $this->buildCumDistances($futSeg['points']);
                            $futSeg['length_km'] = round($remLenKm, 4);
                            $futSeg['cum_dist_start_km'] = round($segCumStart + $segFlownKm, 3);
                            $futSeg['heading_start'] = round(TrajectoryEvaluator::wrapDeg($liveHdg), 2);
                            $newSegments[] = $futSeg;
                            $cursorMs += $remDur;
                            $prevEndV = $targetEndV;
                        }
                    }
                } else {
                    // Active non-cruise segment (e.g. low climb, holding, terminal ILS): keep timing untouched!
                    $newSegments[] = $seg;
                    $cursorMs = max($nowMs, $oldEnd);
                    $prevEndV = (float) ($seg['v_end_kts'] ?? $prevEndV);
                }

                continue;
            }

            // Future segments ($i > $segIdx)
            $segLenKm = max(0.0, (float) ($seg['length_km'] ?? 0.0));
            if ($isCruiseEditable && $segLenKm > 0.1) {
                if ($ph === 'ENROUTE_CRUISE') {
                    $vStart = $newCruiseGsKts;
                    $vEnd = $newCruiseGsKts;
                    $seg['accel_profile'] = 'constant';
                } elseif ($ph === 'SID_CLIMB') {
                    $vStart = min($newCruiseGsKts, max(180.0, $prevEndV));
                    $vEnd = $newCruiseGsKts;
                    $seg['accel_profile'] = 'scurve';
                } else {
                    // Enroute STAR_APPROACH descent
                    $vStart = $newCruiseGsKts;
                    $vEnd = max(130.0, (float) ($seg['v_end_kts'] ?? 210.0));
                    $seg['accel_profile'] = 'scurve';
                }
                $newDur = $this->distanceDurationRealMs($segLenKm, $vStart, $vEnd, $timeScale, 800);
                $seg['v_start_kts'] = round($vStart, 2);
                $seg['v_end_kts'] = round($vEnd, 2);
                $seg['start_ms'] = $cursorMs;
                $seg['end_ms'] = $cursorMs + $newDur;
                $cursorMs += $newDur;
                $prevEndV = $vEnd;
            } else {
                // Ground / terminal ILS / holding segments keep exact physical duration, shifted smoothly
                $seg['start_ms'] = $cursorMs;
                $seg['end_ms'] = $cursorMs + $oldDur;
                $cursorMs += $oldDur;
                $prevEndV = (float) ($seg['v_end_kts'] ?? $prevEndV);
            }

            $newSegments[] = $seg;
        }

        // CRITICAL: preserve match time_scale — NEVER mutate traj['time_scale'] by $speedFactor!
        $traj['time_scale'] = round($timeScale, 4);
        $traj['speed_mode'] = $normalizedMode;
        $traj['base_cruise_tas_kts'] = round($baseCruiseTasKts, 2);
        $traj['cruise_tas_kts'] = (int) round($newCruiseTasKts);
        $traj['cruise_gs_kts'] = (int) round($newCruiseGsKts);
        $traj['cruise_mach'] = round($effectiveMach, 3);
        $traj['route_version'] = $newVersion;
        $traj['segments'] = $newSegments;
        $this->syncTrajectoryMilestones($traj);

        return [
            'trajectory' => $traj,
            'timestamps' => $this->extractTimestampsFromTrajectory($traj),
            'route_version' => $newVersion,
            'effective_gs_kts' => (int) round($newCruiseGsKts),
            'effective_mach' => round($effectiveMach, 3),
        ];
    }

    /**
     * Real PRIORITY_APPROACH execution:
     * Expedites remaining arrival (cancels any active holding, trims extra downwind/base delay into
     * direct smooth Dubins intercept onto FAF, slightly faster clean approach speed) while keeping
     * trajectory_json 100% consistent with timestamps (touchdown_at, arrived_gate_at, landed_at).
     *
     * @param  array<string, mixed>  $liveState
     * @param  array<string, mixed>  $destRunway
     * @param  array<string, mixed>  $destMetar
     * @return array{trajectory: array<string, mixed>, timestamps: array<string, ?Carbon>, route_version: int}
     */
    public function applyPriorityApproachToTrajectory(
        Flight $flight,
        array $liveState,
        array $destRunway,
        array $destMetar,
        float $windComponentKts,
        CarbonInterface $now,
        float $effectiveTimeScale,
    ): array {
        $live = ! empty($liveState['lat']) || ! empty($liveState['lng'])
            ? $liveState
            : TrajectoryEvaluator::evaluate($flight, $now);
        $live['at_ms'] = (int) $now->getTimestampMs();

        $livePt = [(float) $live['lng'], (float) $live['lat']];
        $destPt = $destRunway['threshold_start'] ?? [
            (float) ($flight->destinationAirport?->airport?->longitude ?? 0.0),
            (float) ($flight->destinationAirport?->airport?->latitude ?? 0.0),
        ];

        $newTraj = $this->rebuildMidFlightTrajectory(
            flight: $flight,
            liveState: $live,
            newWaypoints: [$livePt, $destPt],
            destRunway: $destRunway,
            destMetar: $destMetar,
            windComponentKts: $windComponentKts,
            effectiveTimeScale: $effectiveTimeScale,
            reason: 'priority_approach',
        );

        return [
            'trajectory' => $newTraj,
            'timestamps' => $this->extractTimestampsFromTrajectory($newTraj),
            'route_version' => (int) ($newTraj['route_version'] ?? 1),
        ];
    }

    /**
     * Inserts a real aviation HOLDING racetrack pattern at $holdFix for $holdRealSeconds.
     * - Strips any prior HOLDING segments (prevents nested loops!)
     * - Rounds $holdDurMs to exact integer laps so aircraft exits cleanly at fix heading inboundHdg (ZERO 4.67 km teleport / -113° snap!)
     * - Preserves flown trail in flown_history_json and straight 11km ILS final!
     *
     * @param  array<string, mixed>  $liveState
     * @param  array<string, mixed>  $holdFix  ['lng' => float, 'lat' => float, 'inbound_hdg' => ?float] or [lng, lat]
     * @return array<string, mixed>
     */
    public function insertHoldingPattern(
        Flight $flight,
        array $liveState,
        array $holdFix,
        int $holdRealSeconds,
        float $effectiveTimeScale,
    ): array {
        $oldTraj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $nowMs = (int) ($liveState['at_ms'] ?? now()->getTimestampMs());
        $timeScale = max(0.0167, $effectiveTimeScale);
        $rawHoldDurMs = max(4000, $holdRealSeconds * 1000);

        // Save flown track into flown_history_json
        $existingHistory = is_array($flight->flown_history_json) ? $flight->flown_history_json : [];
        $flownSlice = $this->extractFlownCoordsUpTo($oldTraj, $nowMs, $liveState);
        if (count($flownSlice) >= 2) {
            $existingHistory[] = $flownSlice;
        }
        $newRouteVersion = max(1, (int) ($flight->route_version ?? ($oldTraj['route_version'] ?? 1))) + 1;
        $flight->flown_history_json = $existingHistory;
        $flight->route_version = $newRouteVersion;

        $fixLng = (float) ($holdFix['lng'] ?? ($holdFix[0] ?? $liveState['lng']));
        $fixLat = (float) ($holdFix['lat'] ?? ($holdFix[1] ?? $liveState['lat']));
        $fixPt = [$fixLng, $fixLat];
        $livePt = [(float) $liveState['lng'], (float) $liveState['lat']];
        $liveHdg = (float) ($liveState['heading_deg'] ?? 0.0);
        $distToFix = TrajectoryEvaluator::haversineKm($livePt[1], $livePt[0], $fixLat, $fixLng);
        $inboundHdg = isset($holdFix['inbound_hdg'])
            ? TrajectoryEvaluator::wrapDeg((float) $holdFix['inbound_hdg'])
            : ($distToFix < 0.5 ? $liveHdg : TrajectoryEvaluator::finalBearing($livePt[1], $livePt[0], $fixLat, $fixLng));

        $holdAltFt = max(4000, min(20000, (int) ($liveState['alt_ft'] ?? 10000)));
        $holdKts = 220.0;
        $vMs = $holdKts * self::KTS_TO_MS;
        $turnRadiusKm = max(1.8, min(5.5, ($vMs * $vMs) / (self::GRAVITY_MS2 * tan(deg2rad(25.0))) / 1000.0));
        $legKm = max(4.5, ($holdKts * self::KTS_TO_KMH) / 60.0); // 1-minute standard leg!
        $lapKm = (2.0 * $legKm) + (2.0 * M_PI * $turnRadiusKm);
        $lapGameSec = ($lapKm / ($holdKts * self::KTS_TO_KMH)) * 3600.0;
        $lapRealMs = max(3000, (int) round(($lapGameSec / $timeScale) * 1000.0));

        // Round holding duration to exact integer number of laps -> exits EXACTLY at ($fixLng, $fixLat) heading $inboundHdg!
        $laps = max(1, (int) round($rawHoldDurMs / $lapRealMs));
        $holdDurMs = $laps * $lapRealMs;

        $holdWindKts = round((float) ($liveState['wind_kts'] ?? (($oldTraj['wind_component_kts'] ?? 0.0) * 0.35)), 1);
        $flownKm = max(0.0, (float) ($liveState['flown_km'] ?? 0.0));
        $cursorMs = $nowMs;
        $newSegments = [];

        // Lead-in curve from live position to hold fix if > 1.0 km away
        if ($distToFix > 1.0) {
            $leadPts = $this->generateSmoothTurnIntoTarget($livePt, $liveHdg, $fixPt, $holdKts, 22.0);
            $leadLenKm = max(0.5, $this->polylineDistanceKm($leadPts));
            $leadDurMs = $this->distanceDurationRealMs($leadLenKm, max(140.0, (float) ($liveState['gs_kts'] ?? $holdKts)), $holdKts, $timeScale, 1500);
            $nLead = count($leadPts);
            if (! isset($holdFix['inbound_hdg']) && $nLead >= 2) {
                $inboundHdg = TrajectoryEvaluator::finalBearing($leadPts[$nLead - 2][1], $leadPts[$nLead - 2][0], $leadPts[$nLead - 1][1], $leadPts[$nLead - 1][0]);
            }

            $newSegments[] = $this->makeMovingSegment(
                phase: 'STAR_APPROACH',
                kind: 'geodesic',
                points: $leadPts,
                vStartKts: max(140.0, (float) ($liveState['gs_kts'] ?? $holdKts)),
                vEndKts: $holdKts,
                accelProfile: 'scurve',
                altStartFt: (int) ($liveState['alt_ft'] ?? $holdAltFt),
                altEndFt: $holdAltFt,
                altProfile: 'scurve',
                startMs: $cursorMs,
                durMs: $leadDurMs,
                cumDistStartKm: $flownKm,
                windKts: $holdWindKts,
                extra: [
                    'heading_start' => round(TrajectoryEvaluator::wrapDeg($liveHdg), 2),
                    'heading_end' => round(TrajectoryEvaluator::wrapDeg($inboundHdg), 2),
                ]
            );
            $cursorMs += $leadDurMs;
            $flownKm += $leadLenKm;
        }

        // Racetrack HOLDING segment (exact integer laps -> exit position == $fixPt, exit heading == $inboundHdg!)
        $holdDistKm = $laps * $lapKm;
        $newSegments[] = [
            'phase' => 'HOLDING',
            'kind' => 'holding',
            'start_ms' => $cursorMs,
            'end_ms' => $cursorMs + $holdDurMs,
            'start_alt_ft' => $holdAltFt,
            'end_alt_ft' => $holdAltFt,
            'alt_profile' => 'linear',
            'v_start_kts' => $holdKts,
            'v_end_kts' => $holdKts,
            'accel_profile' => 'constant',
            'heading_start' => round($inboundHdg, 2),
            'heading_end' => round($inboundHdg, 2),
            'reverse_heading' => false,
            'length_km' => round($holdDistKm, 3),
            'cum_dist_start_km' => round($flownKm, 3),
            'wind_kts' => $holdWindKts,
            'wind_start_kts' => $holdWindKts,
            'wind_end_kts' => $holdWindKts,
            'points' => [[round($fixLng, 6), round($fixLat, 6)]],
            'cum_pts_km' => [0.0],
            'hold' => [
                'fix_lng' => round($fixLng, 6),
                'fix_lat' => round($fixLat, 6),
                'inbound_hdg' => round($inboundHdg, 2),
                'turn_dir' => 1,
                'turn_radius_km' => round($turnRadiusKm, 3),
                'leg_length_km' => round($legKm, 3),
                'lap_duration_ms' => $lapRealMs,
            ],
        ];
        $cursorMs += $holdDurMs;
        $flownKm += $holdDistKm;

        // Re-attach remaining non-holding segments cleanly from exact exit point ($fixPt, $inboundHdg)!
        $oldSegments = $oldTraj['segments'] ?? [];
        $tailSegments = [];
        foreach ($oldSegments as $seg) {
            $ph = (string) ($seg['phase'] ?? '');
            $kd = (string) ($seg['kind'] ?? '');
            // Strip any prior HOLDING segments (prevents nested holding loops!) and pre-departure ground phases
            if ($ph === 'HOLDING' || $kd === 'holding' || in_array($ph, ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL'], true)) {
                continue;
            }
            if ((int) ($seg['end_ms'] ?? 0) > $nowMs) {
                $tailSegments[] = $seg;
            }
        }

        $connectedExit = false;
        foreach ($tailSegments as $seg) {
            $segDur = max(1000, (int) ($seg['end_ms'] ?? 0) - (int) ($seg['start_ms'] ?? 0));

            if (! $connectedExit && ($seg['kind'] ?? '') !== 'stationary' && ! empty($seg['points'])) {
                $connectedExit = true;
                $origPts = $seg['points'];

                if (! empty($seg['is_ils_final']) && count($origPts) >= 2) {
                    // Preserve straight 11km ILS final intact! Insert a smooth connecting turn from $fixPt into $origPts[0] (FAF)
                    $fafTarget = $origPts[0];
                    $distFixToFaf = TrajectoryEvaluator::haversineKm($fixLat, $fixLng, (float) $fafTarget[1], (float) $fafTarget[0]);
                    if ($distFixToFaf > 0.5) {
                        $connPts = $this->generateSmoothTurnIntoTarget($fixPt, $inboundHdg, $fafTarget, $holdKts, 22.0);
                        $connLen = max(0.5, $this->polylineDistanceKm($connPts));
                        $connDur = $this->distanceDurationRealMs($connLen, $holdKts, max(130.0, (float) ($seg['v_start_kts'] ?? 180.0)), $timeScale, 1500);
                        $newSegments[] = $this->makeMovingSegment(
                            phase: 'STAR_APPROACH',
                            kind: 'geodesic',
                            points: $connPts,
                            vStartKts: $holdKts,
                            vEndKts: max(130.0, (float) ($seg['v_start_kts'] ?? 180.0)),
                            accelProfile: 'scurve',
                            altStartFt: $holdAltFt,
                            altEndFt: (int) ($seg['start_alt_ft'] ?? $holdAltFt),
                            altProfile: 'scurve',
                            startMs: $cursorMs,
                            durMs: $connDur,
                            cumDistStartKm: $flownKm,
                            windKts: $holdWindKts,
                            extra: [
                                'is_terminal_star' => true,
                                'heading_start' => round($inboundHdg, 2),
                                'heading_end' => round((float) ($seg['heading_start'] ?? $inboundHdg), 2),
                            ]
                        );
                        $cursorMs += $connDur;
                        $flownKm += $connLen;
                    }
                } else {
                    // Connect cleanly from exact holding exit ($fixPt, $inboundHdg) to remaining segment target
                    $endPt = $origPts[count($origPts) - 1];
                    $connPts = $this->generateSmoothTurnIntoTarget($fixPt, $inboundHdg, $endPt, $holdKts, 22.0);
                    $segLen = max(0.5, $this->polylineDistanceKm($connPts));
                    $seg['points'] = $this->roundPoints($connPts);
                    $seg['cum_pts_km'] = $this->buildCumDistances($seg['points']);
                    $seg['length_km'] = round($segLen, 4);
                    $seg['start_alt_ft'] = $holdAltFt;
                    $seg['v_start_kts'] = $holdKts;
                    $seg['heading_start'] = round($inboundHdg, 2);
                    $segDur = $this->distanceDurationRealMs($segLen, $holdKts, max(120.0, (float) ($seg['v_end_kts'] ?? 160.0)), $timeScale, 1500);
                }
            }

            $seg['start_ms'] = $cursorMs;
            $seg['end_ms'] = $cursorMs + $segDur;
            $seg['cum_dist_start_km'] = round($flownKm, 3);
            $cursorMs += $segDur;
            $flownKm += max(0.0, (float) ($seg['length_km'] ?? 0.0));
            $newSegments[] = $seg;
        }

        $traj = $oldTraj;
        $traj['route_version'] = $newRouteVersion;
        $traj['time_scale'] = round($timeScale, 4);
        $traj['total_distance_km'] = round($flownKm, 2);
        $traj['flown_history'] = $existingHistory;
        $traj['segments'] = $newSegments;
        $this->syncTrajectoryMilestones($traj);

        return $traj;
    }

    /**
     * Zero-jump mathematical rescaling of trajectory timestamps when match speed_multiplier changes (1x..240x).
     * Adjusts the currently active segment's start_ms & end_ms so u_now is preserved identically at $now!
     *
     * @return array<string, mixed>
     */
    public function rescaleTrajectoryForSpeedChange(
        Flight $flight,
        float $oldTimeScale,
        float $newTimeScale,
        CarbonInterface $now,
    ): array {
        $traj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $segments = $traj['segments'] ?? [];
        if (empty($segments) || $oldTimeScale <= 0.0 || $newTimeScale <= 0.0) {
            return $traj;
        }

        $ratio = $oldTimeScale / $newTimeScale;
        $nowMs = (int) $now->getTimestampMs();
        $newSegments = [];
        $foundActive = false;
        $cursorMs = $nowMs;

        foreach ($segments as $seg) {
            $sStart = (int) ($seg['start_ms'] ?? 0);
            $sEnd = max($sStart + 1, (int) ($seg['end_ms'] ?? ($sStart + 1)));
            $oldDur = $sEnd - $sStart;

            if ($sEnd <= $nowMs && ! $foundActive) {
                $newSegments[] = $seg;

                continue;
            }

            if (! $foundActive) {
                $foundActive = true;
                if ($sStart < $nowMs) {
                    $uNow = TrajectoryEvaluator::clamp(($nowMs - $sStart) / $oldDur, 0.0, 1.0);
                    $newDur = max(500, (int) round($oldDur * $ratio));
                    $newStart = (int) round($nowMs - ($uNow * $newDur));
                    $newEnd = $newStart + $newDur;

                    $seg['start_ms'] = $newStart;
                    $seg['end_ms'] = $newEnd;
                    if (($seg['kind'] ?? '') === 'holding' && isset($seg['hold']['lap_duration_ms'])) {
                        $seg['hold']['lap_duration_ms'] = max(1500, (int) round(((float) $seg['hold']['lap_duration_ms']) * $ratio));
                    }
                    $cursorMs = $newEnd;
                } else {
                    $leadGap = (int) round(($sStart - $nowMs) * $ratio);
                    $newDur = max(500, (int) round($oldDur * $ratio));
                    $seg['start_ms'] = $nowMs + $leadGap;
                    $seg['end_ms'] = $seg['start_ms'] + $newDur;
                    if (($seg['kind'] ?? '') === 'holding' && isset($seg['hold']['lap_duration_ms'])) {
                        $seg['hold']['lap_duration_ms'] = max(1500, (int) round(((float) $seg['hold']['lap_duration_ms']) * $ratio));
                    }
                    $cursorMs = $seg['end_ms'];
                }
                $newSegments[] = $seg;

                continue;
            }

            $newDur = max(500, (int) round($oldDur * $ratio));
            $seg['start_ms'] = $cursorMs;
            $seg['end_ms'] = $cursorMs + $newDur;
            if (($seg['kind'] ?? '') === 'holding' && isset($seg['hold']['lap_duration_ms'])) {
                $seg['hold']['lap_duration_ms'] = max(1500, (int) round(((float) $seg['hold']['lap_duration_ms']) * $ratio));
            }
            $cursorMs = $seg['end_ms'];
            $newSegments[] = $seg;
        }

        $traj['time_scale'] = round($newTimeScale, 4);
        $traj['segments'] = $newSegments;
        $this->syncTrajectoryMilestones($traj);

        return $traj;
    }

    /**
     * Shifts every timestamp in trajectory_json by +$pausedSeconds (supports both positive pause shifts
     * and negative demo-seeder alignment shifts!).
     *
     * @return array<string, mixed>
     */
    public function shiftTrajectoryForPause(Flight $flight, int $pausedSeconds): array
    {
        $traj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        if (empty($traj['segments']) || $pausedSeconds === 0) {
            return $traj;
        }

        $shiftMs = $pausedSeconds * 1000;
        foreach (['start_ms', 'taxi_out_at_ms', 'departed_at_ms', 'airborne_ms', 'touchdown_ms', 'arrived_gate_ms', 'end_ms'] as $k) {
            if (isset($traj[$k]) && is_numeric($traj[$k])) {
                $traj[$k] = (int) $traj[$k] + $shiftMs;
            }
        }

        foreach ($traj['segments'] as &$seg) {
            if (isset($seg['start_ms'])) {
                $seg['start_ms'] = (int) $seg['start_ms'] + $shiftMs;
            }
            if (isset($seg['end_ms'])) {
                $seg['end_ms'] = (int) $seg['end_ms'] + $shiftMs;
            }
        }
        unset($seg);

        return $traj;
    }

    /**
     * Builds SID_CLIMB -> ENROUTE_CRUISE -> Dubins STAR_APPROACH (Straight-in / Base / Parallel Downwind)
     * -> Straight 11km 3° ILS Final -> FLARE_ROLLOUT -> TAXI_IN (30° rapid exit + filleted) -> OFFBOARDING.
     *
     * @param  array{0: float, 1: float}  $startPt
     * @param  array<int, array{0: float, 1: float}>  $enrouteWaypoints
     * @param  array<string, mixed>  $destRunway
     * @param  array<string, mixed>  $destGate
     * @param  array<string, mixed>  $destMetar
     * @return array{segments: array<int, array<string, mixed>>, total_dist_km: float, touchdown_ms: int, arrived_gate_ms: int, end_ms: int}
     */
    private function buildAirborneAndArrivalSegments(
        array $startPt,
        float $startHeadingDeg,
        int $startAltFt,
        float $startGsKts,
        array $enrouteWaypoints,
        array $destRunway,
        array $destGate,
        array $destMetar,
        int $cruiseAltFt,
        float $cruiseTasKts,
        float $cruiseGsKts,
        float $vRefKts,
        float $climbFpm,
        float $descentFpm,
        float $maxBankDeg,
        float $windComponentKts,
        float $timeScale,
        int $cursorMs,
        float $cumDistKm,
        mixed $plane,
        bool $isMidFlightRebuild,
        float $offboardingGameSec,
        float $startWindKts = 0.0,
        bool $isExpedited = false,
    ): array {
        $segments = [];
        $destElevFt = (int) ($destRunway['elevation_ft'] ?? 0);
        $destHeading = TrajectoryEvaluator::wrapDeg((float) ($destRunway['heading_deg'] ?? 270.0));
        $destThrStart = $destRunway['threshold_start'];
        $destThrEnd = $destRunway['threshold_end'];
        $destRwyLenM = max(1000.0, (float) ($destRunway['length_m'] ?? 3400));
        $destHeadwind = (float) ($destRunway['headwind_kts'] ?? ($destMetar['headwind_kts'] ?? 0.0));
        $destGroundWindKts = round(-$destHeadwind, 1);

        // Touchdown 300m past threshold; 3° ILS Final Approach Fix (FAF) 11 km out on extended centerline!
        $reciprocalDestHdg = TrajectoryEvaluator::wrapDeg($destHeading + 180.0);
        $tdFrac = min(0.25, 300.0 / $destRwyLenM);
        $touchdownPt = TrajectoryEvaluator::slerp(
            (float) $destThrStart[1],
            (float) $destThrStart[0],
            (float) $destThrEnd[1],
            (float) $destThrEnd[0],
            $tdFrac
        );
        $fafDistKm = 11.0; // ~5.94 nm -> 3° glideslope = 1,950 ft above threshold!
        $fafPt = $this->offsetPointKm($destThrStart[0], $destThrStart[1], $reciprocalDestHdg, $fafDistKm);
        $fafAltFt = min($cruiseAltFt, $destElevFt + 1950);

        // Extract interior enroute waypoints (detours, weather bypasses, etc.)
        $interior = [];
        $wpCount = count($enrouteWaypoints);
        for ($i = 1; $i < $wpCount - 1; $i++) {
            $interior[] = [(float) $enrouteWaypoints[$i][0], (float) $enrouteWaypoints[$i][1]];
        }

        // Build Real Dubins-Aligned STAR Procedure (Straight-in |Δ|<=55°, Base 55-125°, Parallel Downwind |Δ|>125°!)
        $approachOriginPt = ! empty($interior) ? $interior[count($interior) - 1] : $startPt;
        $starEndV = $isExpedited
            ? min($cruiseGsKts, max($vRefKts + 55.0, 230.0))
            : min($cruiseGsKts, max($vRefKts + 45.0, 210.0));
        $fafSpeedKts = $isExpedited
            ? min($starEndV, max($vRefKts + 30.0, 175.0))
            : min($starEndV, max($vRefKts + 22.0, 165.0));
        $finalTouchGsKts = max(65.0, $vRefKts - $destHeadwind);

        $starProc = $this->buildDubinsStarProcedure(
            approachOriginPt: $approachOriginPt,
            destThrStart: $destThrStart,
            destHeading: $destHeading,
            fafDistKm: $fafDistKm,
            fafPt: $fafPt,
            approachSpeedKts: $starEndV,
            maxBankDeg: $maxBankDeg,
            isExpedited: $isExpedited,
        );

        $starEntryPt = $starProc['entry_pt'];
        $starEntryAltFt = min($cruiseAltFt, $destElevFt + (int) $starProc['entry_alt_agl_ft']);

        // First target after startPt
        $firstTarget = ! empty($interior) ? $interior[0] : $starEntryPt;

        // Initial climb-out along runway heading (fresh takeoff) + smooth bank-limited turn onto airway!
        if (! $isMidFlightRebuild) {
            $climbOutPt = $this->offsetPointKm($startPt[0], $startPt[1], $startHeadingDeg, 2.8);
            $turnArc = $this->generateSmoothTurnIntoTarget($climbOutPt, $startHeadingDeg, $firstTarget, min(230.0, $cruiseGsKts), min(22.0, $maxBankDeg));
            $departChain = array_merge([$startPt], $turnArc);
        } else {
            $departChain = $this->generateSmoothTurnIntoTarget($startPt, $startHeadingDeg, $firstTarget, min($startGsKts, $cruiseGsKts), min(24.0, $maxBankDeg));
        }

        // If direct flight (empty interior) on a short hop where departure turn noticeably shifted arrival bearing, refine Dubins STAR once!
        if (empty($interior) && count($departChain) >= 2) {
            $penult = $departChain[count($departChain) - 2];
            $actualArrBrg = TrajectoryEvaluator::finalBearing($penult[1], $penult[0], $starEntryPt[1], $starEntryPt[0]);
            if (abs(TrajectoryEvaluator::shortestAngleDelta($actualArrBrg, $starProc['entry_hdg'])) > 5.0
                && TrajectoryEvaluator::haversineKm($penult[1], $penult[0], $destThrStart[1], $destThrStart[0]) > 25.0) {
                $starProc = $this->buildDubinsStarProcedure(
                    approachOriginPt: $penult,
                    destThrStart: $destThrStart,
                    destHeading: $destHeading,
                    fafDistKm: $fafDistKm,
                    fafPt: $fafPt,
                    approachSpeedKts: $starEndV,
                    maxBankDeg: $maxBankDeg,
                    isExpedited: $isExpedited,
                );
                $starEntryPt = $starProc['entry_pt'];
                $starEntryAltFt = min($cruiseAltFt, $destElevFt + (int) $starProc['entry_alt_agl_ft']);
                $departChain[count($departChain) - 1] = $starEntryPt;
            }
        }

        // Assemble full en-route spine — NEVER append duplicate $starEntryPt when $interior is empty!
        $spineRaw = $departChain;
        for ($i = 1; $i < count($interior); $i++) {
            $spineRaw[] = $interior[$i];
        }
        if (! empty($interior)) {
            $lastSpine = $spineRaw[count($spineRaw) - 1];
            if (TrajectoryEvaluator::haversineKm($lastSpine[1], $lastSpine[0], $starEntryPt[1], $starEntryPt[0]) > 0.5) {
                $spineRaw[] = $starEntryPt;
            }
        }

        // Fillet interior airway bends smoothly (<= 14 km radius so 0% intrusion into 50-75km No-Fly buffers!)
        $airwayPath = $this->filletAirwayCorners($spineRaw, $cruiseGsKts, $maxBankDeg);
        $airwayCum = $this->buildCumDistances($airwayPath);
        $airwayLenKm = max(2.0, (float) $airwayCum[count($airwayCum) - 1]);

        $nAir = count($airwayPath);
        $airwayEndHdg = $nAir >= 2
            ? TrajectoryEvaluator::finalBearing($airwayPath[$nAir - 2][1], $airwayPath[$nAir - 2][0], $airwayPath[$nAir - 1][1], $airwayPath[$nAir - 1][0])
            : $startHeadingDeg;

        // Physical TOC & TOD distances
        $deltaClimbFt = max(0, $cruiseAltFt - $startAltFt);
        $avgClimbKts = min($cruiseGsKts, max(180.0, ($startGsKts + $cruiseGsKts) * 0.5));
        $tocDistKm = $deltaClimbFt > 200
            ? (($deltaClimbFt / $climbFpm) / 60.0) * ($avgClimbKts * self::KTS_TO_KMH)
            : 0.0;

        // Physical TOD rule: TOD_nm ≈ ΔFL / 3 => Δalt_ft / 1000 * 3.0 * 1.852 km
        $deltaDescFt = max(0, $cruiseAltFt - $starEntryAltFt);
        $todDistKm = $deltaDescFt > 200
            ? max(12.0, ($deltaDescFt / 1000.0) * 3.0 * self::KTS_TO_KMH)
            : 0.0;

        // Clamp TOC + TOD cleanly on short routes so climb & descent never invert!
        if (($tocDistKm + $todDistKm) > ($airwayLenKm * 0.78)) {
            $scale = ($airwayLenKm * 0.78) / max(1.0, $tocDistKm + $todDistKm);
            $tocDistKm *= $scale;
            $todDistKm *= $scale;
        }

        $todAtKm = max($tocDistKm, $airwayLenKm - $todDistKm);
        $curWind = $startWindKts;
        $midStarWind = round(($windComponentKts * 0.35) + ($destGroundWindKts * 0.65), 1);

        // 6. SID_CLIMB (respecting 250 kt IAS limit below 10,000 ft + continuous C1 Hermite V/S & wind!)
        if ($tocDistKm > 1.0) {
            if ($startAltFt < 10000 && $cruiseAltFt > 10500) {
                $frac10k = TrajectoryEvaluator::clamp((10000.0 - $startAltFt) / max(1.0, $cruiseAltFt - $startAltFt), 0.18, 0.45);
                $d10kKm = max(2.5, $tocDistKm * $frac10k);
                $lowClimbPts = $this->slicePolylineByKm($airwayPath, $airwayCum, 0.0, $d10kKm);
                $lowLenKm = max(0.5, $this->polylineDistanceKm($lowClimbPts));
                $v10kKts = min($cruiseGsKts, 250.0 + max(-30.0, min(40.0, $windComponentKts * 0.35)));
                $lowDurMs = $this->distanceDurationRealMs($lowLenKm, $startGsKts, $v10kKts, $timeScale, 1500);
                $w10k = round($windComponentKts * 0.45, 1);

                $segments[] = $this->makeMovingSegment(
                    phase: 'SID_CLIMB',
                    kind: 'geodesic',
                    points: $lowClimbPts,
                    vStartKts: $startGsKts,
                    vEndKts: $v10kKts,
                    accelProfile: 'scurve',
                    altStartFt: $startAltFt,
                    altEndFt: 10000,
                    altProfile: 'hermite',
                    startMs: $cursorMs,
                    durMs: $lowDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: ($curWind + $w10k) * 0.5,
                    extra: [
                        'wind_start_kts' => round($curWind, 1),
                        'wind_end_kts' => $w10k,
                        'vs_start_fpm' => round($isMidFlightRebuild ? 0.0 : min(1200.0, $climbFpm * 0.55), 1),
                        'vs_end_fpm' => round($climbFpm * 0.9, 1),
                        'heading_start' => round(TrajectoryEvaluator::wrapDeg($startHeadingDeg), 2),
                    ]
                );
                $cursorMs += $lowDurMs;
                $cumDistKm += $lowLenKm;
                $curWind = $w10k;

                $highClimbPts = $this->slicePolylineByKm($airwayPath, $airwayCum, $d10kKm, $tocDistKm);
                $highLenKm = max(0.5, $this->polylineDistanceKm($highClimbPts));
                $highDurMs = $this->distanceDurationRealMs($highLenKm, $v10kKts, $cruiseGsKts, $timeScale, 1500);

                $segments[] = $this->makeMovingSegment(
                    phase: 'SID_CLIMB',
                    kind: 'geodesic',
                    points: $highClimbPts,
                    vStartKts: $v10kKts,
                    vEndKts: $cruiseGsKts,
                    accelProfile: 'scurve',
                    altStartFt: 10000,
                    altEndFt: $cruiseAltFt,
                    altProfile: 'hermite',
                    startMs: $cursorMs,
                    durMs: $highDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: ($curWind + $windComponentKts) * 0.5,
                    extra: [
                        'wind_start_kts' => round($curWind, 1),
                        'wind_end_kts' => round($windComponentKts, 1),
                        'vs_start_fpm' => round($climbFpm * 0.9, 1),
                        'vs_end_fpm' => 0.0,
                    ]
                );
                $cursorMs += $highDurMs;
                $cumDistKm += $highLenKm;
                $curWind = $windComponentKts;
            } else {
                $climbPts = $this->slicePolylineByKm($airwayPath, $airwayCum, 0.0, $tocDistKm);
                $climbLenKm = max(0.5, $this->polylineDistanceKm($climbPts));
                $climbDurMs = $this->distanceDurationRealMs($climbLenKm, $startGsKts, $cruiseGsKts, $timeScale, 1500);

                $segments[] = $this->makeMovingSegment(
                    phase: 'SID_CLIMB',
                    kind: 'geodesic',
                    points: $climbPts,
                    vStartKts: $startGsKts,
                    vEndKts: $cruiseGsKts,
                    accelProfile: 'scurve',
                    altStartFt: $startAltFt,
                    altEndFt: $cruiseAltFt,
                    altProfile: 'hermite',
                    startMs: $cursorMs,
                    durMs: $climbDurMs,
                    cumDistStartKm: $cumDistKm,
                    windKts: ($curWind + $windComponentKts) * 0.5,
                    extra: [
                        'wind_start_kts' => round($curWind, 1),
                        'wind_end_kts' => round($windComponentKts, 1),
                        'vs_start_fpm' => round($isMidFlightRebuild ? 0.0 : min(1200.0, $climbFpm * 0.55), 1),
                        'vs_end_fpm' => 0.0,
                        'heading_start' => round(TrajectoryEvaluator::wrapDeg($startHeadingDeg), 2),
                    ]
                );
                $cursorMs += $climbDurMs;
                $cumDistKm += $climbLenKm;
                $curWind = $windComponentKts;
            }
        }

        // 7. ENROUTE_CRUISE (TOC -> TOD, constant cruise altitude & wind-adjusted GS)
        if (($todAtKm - $tocDistKm) > 1.0) {
            $cruisePts = $this->slicePolylineByKm($airwayPath, $airwayCum, $tocDistKm, $todAtKm);
            $cruiseLenKm = max(0.5, $this->polylineDistanceKm($cruisePts));
            $cruiseStartAlt = $tocDistKm > 1.0 ? $cruiseAltFt : $startAltFt;
            $cruiseStartV = $tocDistKm > 1.0 ? $cruiseGsKts : $startGsKts;
            $cruiseDurMs = $this->distanceDurationRealMs($cruiseLenKm, $cruiseStartV, $cruiseGsKts, $timeScale, 1500);

            $extraCruise = [
                'wind_start_kts' => round($curWind, 1),
                'wind_end_kts' => round($windComponentKts, 1),
            ];
            if ($tocDistKm <= 1.0) {
                $extraCruise['heading_start'] = round(TrajectoryEvaluator::wrapDeg($startHeadingDeg), 2);
            }

            $segments[] = $this->makeMovingSegment(
                phase: 'ENROUTE_CRUISE',
                kind: 'geodesic',
                points: $cruisePts,
                vStartKts: $cruiseStartV,
                vEndKts: $cruiseGsKts,
                accelProfile: abs($cruiseStartV - $cruiseGsKts) < 1.0 ? 'constant' : 'scurve',
                altStartFt: $cruiseStartAlt,
                altEndFt: $cruiseAltFt,
                altProfile: $cruiseStartAlt === $cruiseAltFt ? 'linear' : 'scurve',
                startMs: $cursorMs,
                durMs: $cruiseDurMs,
                cumDistStartKm: $cumDistKm,
                windKts: ($curWind + $windComponentKts) * 0.5,
                extra: $extraCruise,
            );
            $cursorMs += $cruiseDurMs;
            $cumDistKm += $cruiseLenKm;
            $curWind = $windComponentKts;
        }

        // 8a. STAR_APPROACH En-Route Descent (TOD -> Dubins STAR Entry)
        if (($airwayLenKm - $todAtKm) > 0.8) {
            $starPts = $this->slicePolylineByKm($airwayPath, $airwayCum, $todAtKm, $airwayLenKm);
            $starLenKm = max(0.5, $this->polylineDistanceKm($starPts));
            $hasPriorAir = ($todAtKm > $tocDistKm) || ($tocDistKm > 1.0);
            $starStartAlt = $hasPriorAir ? $cruiseAltFt : $startAltFt;
            $starStartV = $hasPriorAir ? $cruiseGsKts : $startGsKts;
            $starDurMs = $this->distanceDurationRealMs($starLenKm, $starStartV, $starEndV, $timeScale, 1500);

            $extraDesc = [
                'wind_start_kts' => round($curWind, 1),
                'wind_end_kts' => $midStarWind,
                'vs_start_fpm' => 0.0,
                'vs_end_fpm' => round(-min(1000.0, $descentFpm * 0.55), 1),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg($airwayEndHdg), 2),
            ];
            if (! $hasPriorAir) {
                $extraDesc['heading_start'] = round(TrajectoryEvaluator::wrapDeg($startHeadingDeg), 2);
            }

            $segments[] = $this->makeMovingSegment(
                phase: 'STAR_APPROACH',
                kind: 'geodesic',
                points: $starPts,
                vStartKts: $starStartV,
                vEndKts: $starEndV,
                accelProfile: 'scurve',
                altStartFt: $starStartAlt,
                altEndFt: $starEntryAltFt,
                altProfile: 'hermite',
                startMs: $cursorMs,
                durMs: $starDurMs,
                cumDistStartKm: $cumDistKm,
                windKts: ($curWind + $midStarWind) * 0.5,
                extra: $extraDesc,
            );
            $cursorMs += $starDurMs;
            $cumDistKm += $starLenKm;
            $curWind = $midStarWind;
        }

        // 8b. STAR_APPROACH Dubins Terminal Procedure (Straight-in Arc / Base 90° Arc / Parallel Downwind + 180° Semicircle -> FAF tangent onto destHeading!)
        $procPts = $starProc['procedure_pts'];
        $procStartV = empty($segments) ? $startGsKts : $starEndV;
        $procStartAlt = empty($segments) ? $startAltFt : $starEntryAltFt;
        $procStartHdg = empty($segments) ? $startHeadingDeg : $airwayEndHdg;

        if (count($procPts) >= 2 && $this->polylineDistanceKm($procPts) > 0.35) {
            $procPts = $this->dedupePoints($procPts, 0.02);
            $procLenKm = max(0.4, $this->polylineDistanceKm($procPts));
            $procDurMs = $this->distanceDurationRealMs($procLenKm, $procStartV, $fafSpeedKts, $timeScale, 1500);

            $segments[] = $this->makeMovingSegment(
                phase: 'STAR_APPROACH',
                kind: 'geodesic',
                points: $procPts,
                vStartKts: $procStartV,
                vEndKts: $fafSpeedKts,
                accelProfile: 'scurve',
                altStartFt: $procStartAlt,
                altEndFt: $fafAltFt,
                altProfile: 'hermite',
                startMs: $cursorMs,
                durMs: $procDurMs,
                cumDistStartKm: $cumDistKm,
                windKts: ($curWind + $destGroundWindKts) * 0.5,
                extra: [
                    'is_terminal_star' => true,
                    'wind_start_kts' => round($curWind, 1),
                    'wind_end_kts' => $destGroundWindKts,
                    'vs_start_fpm' => round(-min(1000.0, $descentFpm * 0.55), 1),
                    'vs_end_fpm' => -820.0,
                    'heading_start' => round(TrajectoryEvaluator::wrapDeg($procStartHdg), 2),
                    'heading_end' => round($destHeading, 2),
                ]
            );
            $cursorMs += $procDurMs;
            $cumDistKm += $procLenKm;
            $curWind = $destGroundWindKts;
            $ilsStartV = $fafSpeedKts;
            $ilsStartAlt = $fafAltFt;
            $ilsPts = $this->dedupePoints([$procPts[count($procPts) - 1], $fafPt, $destThrStart, $touchdownPt], 0.02);
        } else {
            // Very close-in rebuild inside FAF: fly straight/curved from $starEntryPt -> $destThrStart -> $touchdownPt
            $ilsStartV = $procStartV;
            $ilsStartAlt = $procStartAlt;
            $ilsPts = $this->dedupePoints([$starEntryPt, $destThrStart, $touchdownPt], 0.02);
        }

        // 8c. STAR_APPROACH 11 km 100% Straight 3° ILS Final (FAF -> Threshold -> Touchdown 300m past threshold, 0° crab, smooth flare!)
        $ilsLenKm = max(0.8, $this->polylineDistanceKm($ilsPts));
        $ilsDurMs = $this->distanceDurationRealMs($ilsLenKm, $ilsStartV, $finalTouchGsKts, $timeScale, 1800);

        $segments[] = $this->makeMovingSegment(
            phase: 'STAR_APPROACH',
            kind: 'geodesic',
            points: $ilsPts,
            vStartKts: $ilsStartV,
            vEndKts: $finalTouchGsKts,
            accelProfile: 'linear',
            altStartFt: $ilsStartAlt,
            altEndFt: $destElevFt,
            altProfile: 'ils_flare',
            startMs: $cursorMs,
            durMs: $ilsDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $destGroundWindKts,
            extra: [
                'is_ils_final' => true,
                'wind_start_kts' => $destGroundWindKts,
                'wind_end_kts' => $destGroundWindKts,
                'heading_start' => round($destHeading, 2),
                'heading_end' => round($destHeading, 2),
            ]
        );
        $cursorMs += $ilsDurMs;
        $cumDistKm += $ilsLenKm;

        $touchdownMs = $cursorMs;

        // 9. FLARE_ROLLOUT (touchdown 300m past threshold -> braking along runway centerline to forward-facing 30° Rapid Exit!)
        $destSurface = strtoupper((string) ($destMetar['surface'] ?? 'DRY'));
        $destSurfMult = $this->surfaceRunwayMultiplier($destSurface);
        $reqLandM = $plane
            ? (float) $plane->requiredLandingRunwayM($destElevFt, $destSurfMult)
            : 1650.0;
        $targetRolloutFrac = TrajectoryEvaluator::clamp((300.0 + ($reqLandM * 0.78)) / $destRwyLenM, 0.35, 0.94);

        $rapidExit = $this->selectRapidExit($destRunway, $targetRolloutFrac);
        $exitOnRwyPt = $rapidExit !== null
            ? $rapidExit['coords']
            : TrajectoryEvaluator::slerp(
                (float) $destThrStart[1],
                (float) $destThrStart[0],
                (float) $destThrEnd[1],
                (float) $destThrEnd[0],
                $targetRolloutFrac
            );

        $rolloutPts = [$touchdownPt, $exitOnRwyPt];
        $rolloutLenKm = max(0.35, $this->polylineDistanceKm($rolloutPts));
        $rolloutDurMs = $this->distanceDurationRealMs($rolloutLenKm, $finalTouchGsKts, 20.0, $timeScale, 1500);

        $segments[] = $this->makeMovingSegment(
            phase: 'FLARE_ROLLOUT',
            kind: 'polyline',
            points: $rolloutPts,
            vStartKts: $finalTouchGsKts,
            vEndKts: 20.0,
            accelProfile: 'linear',
            altStartFt: $destElevFt,
            altEndFt: $destElevFt,
            altProfile: 'linear',
            startMs: $cursorMs,
            durMs: $rolloutDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $destGroundWindKts,
            extra: [
                'wind_start_kts' => $destGroundWindKts,
                'wind_end_kts' => $destGroundWindKts,
                'heading_start' => round($destHeading, 2),
                'heading_end' => round($destHeading, 2),
            ]
        );
        $cursorMs += $rolloutDurMs;
        $cumDistKm += $rolloutLenKm;

        // 10. TAXI_IN (forward-facing 30° rapid exit -> filleted taxi_nodes graph -> assigned gate, ZERO duplicate gate point!)
        $destIata = strtoupper((string) ($destRunway['iata'] ?? ''));
        $taxiSpeedKts = max(10.0, (float) config('game.atc_ground_phases.taxi_speed_kts', 18));

        if (! empty($destRunway['is_diversion'])) {
            $apronPt = $destRunway['apron_coords'] ?? $destGate['pushback_coords'];
            $standPt = $destRunway['stand_coords'] ?? $destGate['coords'];
            $taxiInRaw = $this->dedupePoints([$exitOnRwyPt, $apronPt, $standPt], 0.002);
            $effTaxiInKts = 15.0;
        } else {
            $exitNode = (string) ($rapidExit['taxi_node'] ?? ($destRunway['opposite_hold_short_node'] ?? 'twy_a3'));
            $taxiInPath = $this->runways->findTaxiPath($destIata, $exitNode, (string) $destGate['gate_node']);
            $graphCoords = $taxiInPath['coords'] ?? [];
            $taxiInRaw = $this->dedupePoints(array_merge([$exitOnRwyPt], $graphCoords, [$destGate['coords']]), 0.002);
            $effTaxiInKts = max(10.0, min($taxiSpeedKts, (float) ($taxiInPath['avg_speed_kts'] ?? $taxiSpeedKts)));
        }

        $taxiInCoords = $this->filletGroundTaxiCorners($taxiInRaw, 30.0);
        if (count($taxiInCoords) < 2) {
            $taxiInCoords = [$exitOnRwyPt, $destGate['coords']];
        }
        $taxiInLenKm = max(0.08, $this->polylineDistanceKm($taxiInCoords));
        $taxiInDurMs = $this->distanceDurationRealMs($taxiInLenKm, min(20.0, $effTaxiInKts), 3.0, $timeScale, 1800);

        $segments[] = $this->makeMovingSegment(
            phase: 'TAXI_IN',
            kind: 'polyline',
            points: $taxiInCoords,
            vStartKts: min(20.0, $effTaxiInKts),
            vEndKts: 3.0,
            accelProfile: 'scurve',
            altStartFt: $destElevFt,
            altEndFt: $destElevFt,
            altProfile: 'linear',
            startMs: $cursorMs,
            durMs: $taxiInDurMs,
            cumDistStartKm: $cumDistKm,
            windKts: $destGroundWindKts,
            extra: [
                'wind_start_kts' => $destGroundWindKts,
                'wind_end_kts' => $destGroundWindKts,
                'heading_start' => round($destHeading, 2),
                'heading_end' => round(TrajectoryEvaluator::wrapDeg((float) $destGate['heading_deg']), 2),
            ]
        );
        $cursorMs += $taxiInDurMs;
        $cumDistKm += $taxiInLenKm;

        $arrivedGateMs = $cursorMs;

        // 11. OFFBOARDING
        if ($offboardingGameSec > 0.0) {
            $offDurMs = $this->gameSecToRealMs($offboardingGameSec, $timeScale, 1500);
            $segments[] = $this->makeStationarySegment(
                phase: 'OFFBOARDING',
                point: $destGate['coords'],
                headingStart: (float) $destGate['heading_deg'],
                headingEnd: (float) $destGate['heading_deg'],
                altFt: $destElevFt,
                startMs: $cursorMs,
                durMs: $offDurMs,
                cumDistKm: $cumDistKm,
                windKts: $destGroundWindKts,
            );
            $cursorMs += $offDurMs;
        }

        return [
            'segments' => $segments,
            'total_dist_km' => $cumDistKm,
            'touchdown_ms' => $touchdownMs,
            'arrived_gate_ms' => $arrivedGateMs,
            'end_ms' => $cursorMs,
        ];
    }

    /**
     * Real Aviation Dubins-Aligned STAR Approach Procedure:
     * - |Δ| <= 55° (Straight-in): smooth bank-limited circular arc tangent to BOTH incoming track AND destHeading,
     *   joining extended centerline at/before FAF (11 km) so the entire final 11 km is 100% straight along destHeading!
     * - 55° < |Δ| <= 125° (Base entry): lateral base waypoint offset 10-14 km on approaching side + smooth 90° arc
     *   tangent onto destHeading at/before FAF!
     * - |Δ| > 125° (Downwind entry, e.g. IKA/LHR/JFK -> DXB RWY 30R): parallel Downwind offset 10-14 km laterally
     *   on approaching side (heading destHeading + 180°), flying abeam to FAF + 6 km, then executing a smooth 180°
     *   base-to-final semicircle (R = 5-7 km) tangent onto destHeading at FAF (11 km)!
     *
     * @param  array{0: float, 1: float}  $approachOriginPt
     * @param  array{0: float, 1: float}  $destThrStart
     * @param  array{0: float, 1: float}  $fafPt
     * @return array{entry_pt: array{0: float, 1: float}, entry_hdg: float, procedure_pts: array<int, array{0: float, 1: float}>, entry_alt_agl_ft: int, sector: string}
     */
    private function buildDubinsStarProcedure(
        array $approachOriginPt,
        array $destThrStart,
        float $destHeading,
        float $fafDistKm,
        array $fafPt,
        float $approachSpeedKts,
        float $maxBankDeg,
        bool $isExpedited = false,
    ): array {
        $recipHdg = TrajectoryEvaluator::wrapDeg($destHeading + 180.0);
        $distToDestKm = TrajectoryEvaluator::haversineKm(
            $approachOriginPt[1],
            $approachOriginPt[0],
            $destThrStart[1],
            $destThrStart[0]
        );

        $arrivalBrg = $distToDestKm > 0.5
            ? TrajectoryEvaluator::finalBearing($approachOriginPt[1], $approachOriginPt[0], $destThrStart[1], $destThrStart[0])
            : $destHeading;
        $delta = TrajectoryEvaluator::shortestAngleDelta($arrivalBrg, $destHeading);
        $absDelta = abs($delta);

        // Very close rebuild already inside/near FAF: connect directly onto centerline without backtracking!
        if ($distToDestKm < 22.0 && $absDelta <= 90.0) {
            return [
                'entry_pt' => $fafDistKm < $distToDestKm ? $fafPt : $destThrStart,
                'entry_hdg' => $arrivalBrg,
                'procedure_pts' => $fafDistKm < $distToDestKm ? [$fafPt] : [],
                'entry_alt_agl_ft' => 2200,
                'sector' => 'close_in',
            ];
        }

        // Approaching lateral side of the runway (+1 = RIGHT of destHeading, -1 = LEFT of destHeading)
        $fromAirportToIncoming = $distToDestKm > 0.5
            ? TrajectoryEvaluator::bearing($destThrStart[1], $destThrStart[0], $approachOriginPt[1], $approachOriginPt[0])
            : $recipHdg;
        $relFromSide = TrajectoryEvaluator::shortestAngleDelta($destHeading, $fromAirportToIncoming);
        $sideSign = $relFromSide >= 0.0 ? 1 : -1;
        $lateralBrg = TrajectoryEvaluator::wrapDeg($destHeading + ($sideSign * 90.0));

        // Join centerline at or slightly before FAF (11 km) so final 11 km is 100% straight on destHeading!
        $joinDistKm = $fafDistKm + ($isExpedited ? 0.5 : 1.0);
        $joinPt = $this->offsetPointKm($destThrStart[0], $destThrStart[1], $recipHdg, $joinDistKm);

        // ------------------------------------------------------------------
        // SECTOR 1: Straight-In Entry (|Δ| <= 55°)
        // ------------------------------------------------------------------
        if ($absDelta <= 55.0) {
            $rKm = $isExpedited ? 5.2 : 6.8;
            $rKm = min($rKm, max(2.2, $distToDestKm * 0.22));
            $arc = $this->generateTangentEntryArc($approachOriginPt, $joinPt, $destHeading, $rKm);

            $procPts = $arc['arc_pts'];
            $procPts[] = $fafPt;

            return [
                'entry_pt' => $arc['entry_pt'],
                'entry_hdg' => $arc['entry_hdg'],
                'procedure_pts' => $this->dedupePoints($procPts, 0.02),
                'entry_alt_agl_ft' => 2600,
                'sector' => 'straight_in',
            ];
        }

        // ------------------------------------------------------------------
        // SECTOR 2: Base Entry (55° < |Δ| <= 125°)
        // ------------------------------------------------------------------
        if ($absDelta <= 125.0) {
            $turnR = $isExpedited ? 5.0 : 6.0;
            $turnR = min($turnR, max(3.0, $distToDestKm * 0.16));
            $baseExtraKm = $isExpedited ? 4.0 : 5.5; // Total lateral offset = turnR + baseExtraKm = 11.5 km (in 10-14 km!)

            // 90° circular base-to-final arc center offset $turnR laterally from $joinPt
            $turnCenter = $this->offsetPointKm($joinPt[0], $joinPt[1], $lateralBrg, $turnR);
            // Base leg flies perpendicular TOWARD extended centerline: $baseHdg = destHeading - sideSign * 90°
            $baseHdg = TrajectoryEvaluator::wrapDeg($destHeading - ($sideSign * 90.0));
            // Start of 90° turn is $turnR behind $turnCenter along $recipHdg
            $baseTurnStart = $this->offsetPointKm($turnCenter[0], $turnCenter[1], $recipHdg, $turnR);
            // Lateral base entry waypoint is offset $baseExtraKm further out along $lateralBrg (10-14 km total lateral!)
            $baseEntryAnchor = $this->offsetPointKm($baseTurnStart[0], $baseTurnStart[1], $lateralBrg, $baseExtraKm);

            // Smooth tangent entry arc from en-route track onto $baseHdg ending at $baseEntryAnchor
            $entryR = min(5.5, max(2.5, $distToDestKm * 0.14));
            $entryArc = $this->generateTangentEntryArc($approachOriginPt, $baseEntryAnchor, $baseHdg, $entryR);

            // Sample exact 90° base-to-final circular arc (turning $turnDir = $sideSign from $baseHdg onto $destHeading!)
            $baseArcPts = [];
            $steps90 = 12;
            for ($s = 0; $s <= $steps90; $s++) {
                $radial = TrajectoryEvaluator::wrapDeg($recipHdg + ($sideSign * 90.0 * ($s / $steps90)));
                $baseArcPts[] = $this->offsetPointKm($turnCenter[0], $turnCenter[1], $radial, $turnR);
            }

            $procPts = array_merge($entryArc['arc_pts'], [$baseTurnStart], $baseArcPts, [$joinPt, $fafPt]);

            return [
                'entry_pt' => $entryArc['entry_pt'],
                'entry_hdg' => $entryArc['entry_hdg'],
                'procedure_pts' => $this->dedupePoints($procPts, 0.02),
                'entry_alt_agl_ft' => 3400,
                'sector' => 'base',
            ];
        }

        // ------------------------------------------------------------------
        // SECTOR 3: Parallel Downwind Entry (|Δ| > 125°, e.g., IKA/LHR/JFK -> DXB RWY 30R!)
        // NEVER overfly airport to Community 721! Fly parallel downwind 10-14 km laterally,
        // then smooth 180° base-to-final semicircle (R = 5-7 km, apex at FAF + 6 km) tangent onto FAF!
        // ------------------------------------------------------------------
        $semiR = $isExpedited ? 5.0 : 6.0; // Lateral downwind offset = 2 * semiR = 12.0 km (10-14 km!)
        if ($distToDestKm < 45.0) {
            $semiR = max(3.5, min($semiR, $distToDestKm * 0.13));
        }

        $semiJoinPt = $this->offsetPointKm($destThrStart[0], $destThrStart[1], $recipHdg, $fafDistKm + 0.5);
        // Semicircle center offset $semiR laterally from $semiJoinPt
        $semiCenter = $this->offsetPointKm($semiJoinPt[0], $semiJoinPt[1], $lateralBrg, $semiR);
        // End of parallel downwind (start of 180° semicircle) is offset 2 * $semiR laterally from $semiJoinPt
        $downwindEndPt = $this->offsetPointKm($semiJoinPt[0], $semiJoinPt[1], $lateralBrg, 2.0 * $semiR);

        // Parallel downwind entry anchor: abeam threshold (+3 km ahead along destHeading on normal, -2 km if expedited/short)
        $downwindLeadKm = ($isExpedited || $distToDestKm < 60.0) ? -2.0 : 3.0;
        $abeamRefPt = $downwindLeadKm >= 0.0
            ? $this->offsetPointKm($destThrStart[0], $destThrStart[1], $destHeading, $downwindLeadKm)
            : $this->offsetPointKm($destThrStart[0], $destThrStart[1], $recipHdg, abs($downwindLeadKm));
        $downwindEntryAnchor = $this->offsetPointKm($abeamRefPt[0], $abeamRefPt[1], $lateralBrg, 2.0 * $semiR);

        // Smooth tangent entry arc from en-route leg onto parallel downwind ($recipHdg)!
        $entryR = min(6.0, max(2.8, $distToDestKm * 0.14));
        $entryArc = $this->generateTangentEntryArc($approachOriginPt, $downwindEntryAnchor, $recipHdg, $entryR);

        // Exact 180° Base-to-Final Semicircle (20 steps, 9°/step, turning $turnDir = $sideSign from $recipHdg -> $destHeading!)
        // Apex sits at FAF + $semiR (~FAF + 6 km), rolling out EXACTLY tangent onto $destHeading at $semiJoinPt!
        $semiPts = [];
        $steps180 = 20;
        for ($s = 0; $s <= $steps180; $s++) {
            $radial = TrajectoryEvaluator::wrapDeg($lateralBrg + ($sideSign * 180.0 * ($s / $steps180)));
            $semiPts[] = $this->offsetPointKm($semiCenter[0], $semiCenter[1], $radial, $semiR);
        }

        $procPts = array_merge($entryArc['arc_pts'], [$downwindEndPt], $semiPts, [$semiJoinPt, $fafPt]);

        return [
            'entry_pt' => $entryArc['entry_pt'],
            'entry_hdg' => $entryArc['entry_hdg'],
            'procedure_pts' => $this->dedupePoints($procPts, 0.02),
            'entry_alt_agl_ft' => 4200,
            'sector' => 'downwind',
        ];
    }

    /**
     * Computes a bank-limited circular entry arc ending at $targetPt tangent to $targetHdg,
     * whose start point $entry_pt is tangent to the incoming great-circle leg from $fromPt (2-iteration exact!).
     *
     * @param  array{0: float, 1: float}  $fromPt
     * @param  array{0: float, 1: float}  $targetPt
     * @return array{arc_pts: array<int, array{0: float, 1: float}>, entry_pt: array{0: float, 1: float}, entry_hdg: float}
     */
    private function generateTangentEntryArc(
        array $fromPt,
        array $targetPt,
        float $targetHdg,
        float $radiusKm,
    ): array {
        $distKm = TrajectoryEvaluator::haversineKm($fromPt[1], $fromPt[0], $targetPt[1], $targetPt[0]);
        if ($distKm < 2.0) {
            return ['arc_pts' => [$targetPt], 'entry_pt' => $targetPt, 'entry_hdg' => $targetHdg];
        }

        $r = min($radiusKm, max(1.2, $distKm * 0.28));
        $inHdg = TrajectoryEvaluator::finalBearing($fromPt[1], $fromPt[0], $targetPt[1], $targetPt[0]);
        $arcStart = $targetPt;
        $turnAngle = 0.0;
        $center = $targetPt;
        $startRadial = 0.0;
        $endRadial = 0.0;

        for ($iter = 0; $iter < 2; $iter++) {
            $turnAngle = TrajectoryEvaluator::shortestAngleDelta($inHdg, $targetHdg);
            if (abs($turnAngle) < 2.5) {
                return ['arc_pts' => [$targetPt], 'entry_pt' => $targetPt, 'entry_hdg' => $inHdg];
            }

            // Cap single entry arc sweep at 120° for clean geometry
            $clampedTurn = TrajectoryEvaluator::clamp($turnAngle, -120.0, 120.0);
            $turnDir = $clampedTurn >= 0.0 ? 1 : -1;
            $centerBrg = TrajectoryEvaluator::wrapDeg($targetHdg + ($turnDir * 90.0));
            $center = $this->offsetPointKm($targetPt[0], $targetPt[1], $centerBrg, $r);
            $endRadial = TrajectoryEvaluator::wrapDeg($targetHdg - ($turnDir * 90.0));
            $startRadial = TrajectoryEvaluator::wrapDeg($endRadial - $clampedTurn);
            $arcStart = $this->offsetPointKm($center[0], $center[1], $startRadial, $r);

            $dStart = TrajectoryEvaluator::haversineKm($fromPt[1], $fromPt[0], $arcStart[1], $arcStart[0]);
            if ($dStart > 1.5) {
                $inHdg = TrajectoryEvaluator::finalBearing($fromPt[1], $fromPt[0], $arcStart[1], $arcStart[0]);
            }
            $turnAngle = $clampedTurn;
        }

        $sweepDeg = abs($turnAngle);
        $steps = max(3, (int) ceil($sweepDeg / 7.5));
        $pts = [];
        for ($s = 0; $s <= $steps; $s++) {
            $radial = TrajectoryEvaluator::wrapDeg($startRadial + ($turnAngle * ($s / $steps)));
            $pts[] = $this->offsetPointKm($center[0], $center[1], $radial, $r);
        }
        $pts[count($pts) - 1] = $targetPt;

        return [
            'arc_pts' => $this->dedupePoints($pts, 0.02),
            'entry_pt' => $pts[0],
            'entry_hdg' => $inHdg,
        ];
    }

    /**
     * Generates a physically bank-limited Dubins-like circular turn arc from $startPt heading $startHeadingDeg
     * smoothly tangent onto the line pointing directly toward $targetPt!
     * Fixed clamp prevents $lo > $hi inversion on short targets (< 6.43 km).
     *
     * @param  array{0: float, 1: float}  $startPt
     * @param  array{0: float, 1: float}  $targetPt
     * @return array<int, array{0: float, 1: float}>
     */
    private function generateSmoothTurnIntoTarget(
        array $startPt,
        float $startHeadingDeg,
        array $targetPt,
        float $speedKts,
        float $bankDeg,
    ): array {
        $distKm = TrajectoryEvaluator::haversineKm($startPt[1], $startPt[0], $targetPt[1], $targetPt[0]);
        if ($distKm < 1.0) {
            return [$startPt, $targetPt];
        }

        $targetBearing = TrajectoryEvaluator::bearing($startPt[1], $startPt[0], $targetPt[1], $targetPt[0]);
        $delta = TrajectoryEvaluator::shortestAngleDelta($startHeadingDeg, $targetBearing);

        if (abs($delta) < 3.5) {
            return [$startPt, $targetPt];
        }

        $vMs = max(80.0, $speedKts) * self::KTS_TO_MS;
        $rawRadiusKm = ($vMs * $vMs) / (self::GRAVITY_MS2 * tan(deg2rad(max(12.0, $bankDeg)))) / 1000.0;
        // Fixed non-inverting clamp: $maxR always upper-bounds $radiusKm even when $distKm < 6.43 km!
        $maxR = min(14.0, $distKm * 0.28);
        $radiusKm = max(0.15, min($maxR, max(min(1.8, $maxR), $rawRadiusKm)));

        $turnDir = $delta >= 0.0 ? 1 : -1;
        $centerBearing = TrajectoryEvaluator::wrapDeg($startHeadingDeg + ($turnDir * 90.0));
        $center = $this->offsetPointKm($startPt[0], $startPt[1], $centerBearing, $radiusKm);

        $dCenterToTarget = TrajectoryEvaluator::haversineKm($center[1], $center[0], $targetPt[1], $targetPt[0]);
        $startRadial = TrajectoryEvaluator::wrapDeg($startHeadingDeg - ($turnDir * 90.0));

        if ($dCenterToTarget <= ($radiusKm * 1.15)) {
            $sweepDeg = min(150.0, abs($delta));
        } else {
            $centerToTargetBrg = TrajectoryEvaluator::bearing($center[1], $center[0], $targetPt[1], $targetPt[0]);
            $alphaDeg = rad2deg(acos(TrajectoryEvaluator::clamp($radiusKm / $dCenterToTarget, -0.999, 0.999)));
            $exitRadial = TrajectoryEvaluator::wrapDeg($centerToTargetBrg - ($turnDir * $alphaDeg));

            $sweepDeg = $turnDir > 0
                ? TrajectoryEvaluator::wrapDeg($exitRadial - $startRadial)
                : TrajectoryEvaluator::wrapDeg($startRadial - $exitRadial);
            if ($sweepDeg > 290.0) {
                $sweepDeg = abs($delta);
            }
        }

        // Sample densely (<= 8° per step) so evaluatePolyline treats the arc smoothly!
        $steps = max(3, (int) ceil($sweepDeg / 8.0));
        $pts = [$startPt];
        for ($s = 1; $s <= $steps; $s++) {
            $radial = TrajectoryEvaluator::wrapDeg($startRadial + ($turnDir * $sweepDeg * ($s / $steps)));
            $pts[] = $this->offsetPointKm($center[0], $center[1], $radial, $radiusKm);
        }
        $pts[] = $targetPt;

        return $this->dedupePoints($pts, 0.02);
    }

    /**
     * Builds a 2-stage J-curve pushback path from gate stand to apron pushback point:
     * 55% straight back along reciprocal gate heading, 45% smooth J-curve into pushback spot.
     *
     * @param  array{0: float, 1: float}  $gateCoords
     * @param  array{0: float, 1: float}  $pbCoords
     * @return array<int, array{0: float, 1: float}>
     */
    private function buildPushbackJCurve(
        array $gateCoords,
        array $pbCoords,
        float $gateHdg,
        float $firstTaxiHdg,
    ): array {
        $distKm = TrajectoryEvaluator::haversineKm($gateCoords[1], $gateCoords[0], $pbCoords[1], $pbCoords[0]);
        if ($distKm < 0.015) {
            return [$gateCoords, $pbCoords];
        }

        // Stage 1: 55% straight back from gate
        $pMid = TrajectoryEvaluator::slerp($gateCoords[1], $gateCoords[0], $pbCoords[1], $pbCoords[0], 0.55);

        // Stage 2: 45% gentle curved tail swing toward opposite of firstTaxiHdg
        $ctrlBase = TrajectoryEvaluator::slerp($gateCoords[1], $gateCoords[0], $pbCoords[1], $pbCoords[0], 0.85);
        $tailSwingDir = TrajectoryEvaluator::wrapDeg($firstTaxiHdg + 180.0);
        $swingOffsetKm = min(0.015, $distKm * 0.14);
        $pCtrl = $this->offsetPointKm($ctrlBase[0], $ctrlBase[1], $tailSwingDir, $swingOffsetKm);

        $pts = [$gateCoords, $pMid];
        for ($s = 1; $s <= 5; $s++) {
            $t = $s / 5.0;
            $u = 1.0 - $t;
            $pts[] = [
                ($u * $u * $pMid[0]) + (2.0 * $u * $t * $pCtrl[0]) + ($t * $t * $pbCoords[0]),
                ($u * $u * $pMid[1]) + (2.0 * $u * $t * $pCtrl[1]) + ($t * $t * $pbCoords[1]),
            ];
        }
        $pts[count($pts) - 1] = $pbCoords;

        return $this->dedupePoints($pts, 0.002);
    }

    /**
     * Applies smooth nosewheel corner fillets (R = 25-40m) at every taxiway corner > 15°.
     *
     * @param  array<int, array{0: float, 1: float}>  $raw
     * @return array<int, array{0: float, 1: float}>
     */
    private function filletGroundTaxiCorners(array $raw, float $radiusM = 30.0): array
    {
        $clean = $this->dedupePoints($raw, 0.002);
        $n = count($clean);
        if ($n <= 2) {
            return $clean;
        }

        $out = [$clean[0]];
        for ($i = 1; $i < $n - 1; $i++) {
            $prev = $clean[$i - 1];
            $curr = $clean[$i];
            $next = $clean[$i + 1];

            $dInM = TrajectoryEvaluator::haversineKm($prev[1], $prev[0], $curr[1], $curr[0]) * 1000.0;
            $dOutM = TrajectoryEvaluator::haversineKm($curr[1], $curr[0], $next[1], $next[0]) * 1000.0;

            if ($dInM < 12.0 || $dOutM < 12.0) {
                $out[] = $curr;

                continue;
            }

            $hIn = TrajectoryEvaluator::finalBearing($prev[1], $prev[0], $curr[1], $curr[0]);
            $hOut = TrajectoryEvaluator::bearing($curr[1], $curr[0], $next[1], $next[0]);
            $turnDeg = abs(TrajectoryEvaluator::shortestAngleDelta($hIn, $hOut));

            if ($turnDeg <= 15.0) {
                $out[] = $curr;

                continue;
            }

            $idealTrimM = $radiusM * tan(deg2rad(min(145.0, $turnDeg) * 0.5));
            $maxTrimM = min($dInM * 0.42, $dOutM * 0.42);
            $trimM = min(max(8.0, min(45.0, $idealTrimM)), $maxTrimM);

            if ($trimM < 4.0) {
                $out[] = $curr;

                continue;
            }

            $pIn = TrajectoryEvaluator::slerp($curr[1], $curr[0], $prev[1], $prev[0], $trimM / $dInM);
            $pOut = TrajectoryEvaluator::slerp($curr[1], $curr[0], $next[1], $next[0], $trimM / $dOutM);

            $steps = max(4, (int) ceil($turnDeg / 14.0));
            $out[] = $pIn;
            for ($s = 1; $s < $steps; $s++) {
                $t = $s / $steps;
                $u = 1.0 - $t;
                $out[] = [
                    ($u * $u * $pIn[0]) + (2.0 * $u * $t * $curr[0]) + ($t * $t * $pOut[0]),
                    ($u * $u * $pIn[1]) + (2.0 * $u * $t * $curr[1]) + ($t * $t * $pOut[1]),
                ];
            }
            $out[] = $pOut;
        }
        $out[] = $clean[$n - 1];

        return $this->dedupePoints($out, 0.002);
    }

    /**
     * Builds a smooth cubic Bezier alignment arc from hold_short onto the runway centerline
     * tangent to $taxiOutEndHdg at entry and tangent to $rwyHdg at exit (0.0° heading jump into TAKEOFF_ROLL!).
     *
     * @param  array{0: float, 1: float}  $holdShortPt
     * @param  array{0: float, 1: float}  $thrStartPt
     * @return array{points: array<int, array{0: float, 1: float}>, end_pt: array{0: float, 1: float}, join_dist_m: float}
     */
    private function buildLineupAlignmentCurve(
        array $holdShortPt,
        float $taxiEndHdg,
        array $thrStartPt,
        float $rwyHdg,
        float $rwyLenM,
    ): array {
        // Project holdShortPt onto runway forward axis to guarantee a 100% forward monotonic alignment arc!
        $distFromThrM = TrajectoryEvaluator::haversineKm($thrStartPt[1], $thrStartPt[0], $holdShortPt[1], $holdShortPt[0]) * 1000.0;
        $brgThrToHs = $distFromThrM > 1.0
            ? TrajectoryEvaluator::bearing($thrStartPt[1], $thrStartPt[0], $holdShortPt[1], $holdShortPt[0])
            : $rwyHdg;
        $angleDiffRad = deg2rad(TrajectoryEvaluator::shortestAngleDelta($rwyHdg, $brgThrToHs));
        $alongRwyM = $distFromThrM * cos($angleDiffRad);

        // Join runway at least 35m past threshold and at least 65m ahead of hold_short's projection
        $joinDistM = max(35.0, min(min(180.0, $rwyLenM * 0.08), max(35.0, $alongRwyM + 65.0)));
        $p3 = $this->offsetPointKm($thrStartPt[0], $thrStartPt[1], $rwyHdg, $joinDistM / 1000.0);
        $p0 = $holdShortPt;

        $spanM = max(25.0, TrajectoryEvaluator::haversineKm($p0[1], $p0[0], $p3[1], $p3[0]) * 1000.0);
        $hInM = min(55.0, max(18.0, $spanM * 0.38));
        $hOutM = min(65.0, max(20.0, $spanM * 0.44));

        $p1 = $this->offsetPointKm($p0[0], $p0[1], $taxiEndHdg, $hInM / 1000.0);
        $p2 = $this->offsetPointKm($p3[0], $p3[1], TrajectoryEvaluator::wrapDeg($rwyHdg + 180.0), $hOutM / 1000.0);

        $pts = [];
        $steps = 12;
        for ($s = 0; $s <= $steps; $s++) {
            $t = $s / $steps;
            $u = 1.0 - $t;
            $u2 = $u * $u;
            $t2 = $t * $t;
            $pts[] = [
                ($u2 * $u * $p0[0]) + (3.0 * $u2 * $t * $p1[0]) + (3.0 * $u * $t2 * $p2[0]) + ($t2 * $t * $p3[0]),
                ($u2 * $u * $p0[1]) + (3.0 * $u2 * $t * $p1[1]) + (3.0 * $u * $t2 * $p2[1]) + ($t2 * $t * $p3[1]),
            ];
        }

        // Add short 15m final straight alignment point on runway centerline
        $endPt = $this->offsetPointKm($thrStartPt[0], $thrStartPt[1], $rwyHdg, ($joinDistM + 15.0) / 1000.0);
        $pts[] = $endPt;

        return [
            'points' => $this->dedupePoints($pts, 0.002),
            'end_pt' => $endPt,
            'join_dist_m' => $joinDistM + 15.0,
        ];
    }

    /**
     * Rounds intermediate airway corners using bank-limited quadratic Bezier fillets (<= 14 km radius)
     * strictly preserving 0% intrusion against 50-75 km sovereign No-Fly Zone buffers.
     *
     * @param  array<int, array{0: float, 1: float}>  $raw
     * @return array<int, array{0: float, 1: float}>
     */
    private function filletAirwayCorners(array $raw, float $cruiseGsKts, float $maxBankDeg): array
    {
        $clean = $this->dedupePoints($raw, 0.02);
        $n = count($clean);
        if ($n <= 2) {
            return $clean;
        }

        $vMs = max(120.0, $cruiseGsKts) * self::KTS_TO_MS;
        $bankRadiusKm = ($vMs * $vMs) / (self::GRAVITY_MS2 * tan(deg2rad(max(15.0, $maxBankDeg)))) / 1000.0;
        $maxFilletKm = min(14.0, max(3.0, $bankRadiusKm));

        $out = [$clean[0]];
        for ($i = 1; $i < $n - 1; $i++) {
            $prev = $clean[$i - 1];
            $curr = $clean[$i];
            $next = $clean[$i + 1];

            $dIn = TrajectoryEvaluator::haversineKm($prev[1], $prev[0], $curr[1], $curr[0]);
            $dOut = TrajectoryEvaluator::haversineKm($curr[1], $curr[0], $next[1], $next[0]);

            // Only fillet sharp interior airway waypoints, leave already-sampled fine turn arcs untouched
            if ($dIn < 18.0 || $dOut < 18.0) {
                $out[] = $curr;

                continue;
            }

            $hIn = TrajectoryEvaluator::finalBearing($prev[1], $prev[0], $curr[1], $curr[0]);
            $hOut = TrajectoryEvaluator::bearing($curr[1], $curr[0], $next[1], $next[0]);
            $turnDeg = abs(TrajectoryEvaluator::shortestAngleDelta($hIn, $hOut));
            if ($turnDeg < 6.0) {
                $out[] = $curr;

                continue;
            }

            $r = min($maxFilletKm, $dIn * 0.14, $dOut * 0.14);
            $pIn = TrajectoryEvaluator::slerp($curr[1], $curr[0], $prev[1], $prev[0], $r / $dIn);
            $pOut = TrajectoryEvaluator::slerp($curr[1], $curr[0], $next[1], $next[0], $r / $dOut);
            $steps = max(6, (int) ceil($turnDeg / 8.0));
            $out[] = $pIn;
            for ($s = 1; $s < $steps; $s++) {
                $t = $s / $steps;
                $u = 1.0 - $t;
                $out[] = [
                    ($u * $u * $pIn[0]) + (2.0 * $u * $t * $curr[0]) + ($t * $t * $pOut[0]),
                    ($u * $u * $pIn[1]) + (2.0 * $u * $t * $curr[1]) + ($t * $t * $pOut[1]),
                ];
            }
            $out[] = $pOut;
        }
        $out[] = $clean[$n - 1];

        return $this->dedupePoints($out, 0.02);
    }

    /**
     * Extracts already-flown coordinates from an existing trajectory up to $nowMs so reroutes/RTB NEVER wipe trails!
     *
     * @param  array<string, mixed>  $oldTraj
     * @param  array<string, mixed>  $liveState
     * @return array<int, array{0: float, 1: float}>
     */
    private function extractFlownCoordsUpTo(array $oldTraj, int $nowMs, array $liveState): array
    {
        $segments = $oldTraj['segments'] ?? [];
        $coords = [];

        foreach ($segments as $seg) {
            $phase = (string) ($seg['phase'] ?? '');
            if (in_array($phase, ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT'], true)) {
                continue;
            }
            $sStart = (int) ($seg['start_ms'] ?? 0);
            $sEnd = max($sStart + 1, (int) ($seg['end_ms'] ?? ($sStart + 1)));
            if ($sStart > $nowMs) {
                break;
            }

            $pts = $seg['points'] ?? [];
            if ($sEnd <= $nowMs) {
                foreach ($pts as $p) {
                    $coords[] = [round((float) $p[0], 5), round((float) $p[1], 5)];
                }
            } else {
                $u = TrajectoryEvaluator::clamp(($nowMs - $sStart) / ($sEnd - $sStart), 0.0, 1.0);
                [, $f] = TrajectoryEvaluator::speedAndDistanceFraction(
                    (float) ($seg['v_start_kts'] ?? 0.0),
                    (float) ($seg['v_end_kts'] ?? 0.0),
                    (string) ($seg['accel_profile'] ?? 'constant'),
                    $u
                );
                $targetKm = ((float) ($seg['length_km'] ?? 0.0)) * $f;
                $cum = $seg['cum_pts_km'] ?? [];
                foreach ($pts as $idx => $p) {
                    if (isset($cum[$idx]) && (float) $cum[$idx] <= $targetKm) {
                        $coords[] = [round((float) $p[0], 5), round((float) $p[1], 5)];
                    }
                }
                break;
            }
        }

        if (isset($liveState['lng'], $liveState['lat'])) {
            $coords[] = [round((float) $liveState['lng'], 5), round((float) $liveState['lat'], 5)];
        }

        return $this->dedupePoints($coords, 0.05);
    }

    /**
     * @param  array<string, mixed>  $traj
     * @return array<string, ?Carbon>
     */
    private function extractTimestampsFromTrajectory(array $traj): array
    {
        $tz = config('app.timezone');
        $toCarbon = static fn (mixed $ms): ?Carbon => is_numeric($ms)
            ? Carbon::createFromTimestampMs((int) $ms, $tz)
            : null;

        return [
            'taxi_out_at' => $toCarbon($traj['taxi_out_at_ms'] ?? null),
            'departed_at' => $toCarbon($traj['departed_at_ms'] ?? null),
            'airborne_at' => $toCarbon($traj['airborne_ms'] ?? null),
            'touchdown_at' => $toCarbon($traj['touchdown_ms'] ?? null),
            'arrived_gate_at' => $toCarbon($traj['arrived_gate_ms'] ?? null),
            'landed_at' => $toCarbon($traj['end_ms'] ?? null),
        ];
    }

    private function speedModeFactor(string $mode): float
    {
        return match (strtolower(trim($mode))) {
            'econ' => 0.93,
            'high_speed', 'fast', 'max' => 1.06,
            default => 1.00,
        };
    }

    /**
     * @param  array<string, mixed>  $runway
     * @param  array<int, string>  $occupied
     * @return array<string, mixed>
     */
    private function resolveGateSpec(string $iata, FlightModeEnum $mode, array $runway, array $occupied): array
    {
        if (! empty($runway['is_diversion'])) {
            $stand = $runway['stand_coords'] ?? ($runway['threshold_end'] ?? [0.0, 0.0]);
            $apron = $runway['apron_coords'] ?? $stand;

            return [
                'gate_code' => 'RMP1',
                'type' => $mode === FlightModeEnum::CARGO ? 'cargo' : 'pax',
                'coords' => $stand,
                'pushback_node' => 'div_apron',
                'pushback_coords' => $apron,
                'gate_node' => 'div_stand',
                'heading_deg' => TrajectoryEvaluator::wrapDeg((float) ($runway['heading_deg'] ?? 90.0) + 180.0),
                'gate_index' => 0,
            ];
        }

        return $this->runways->pickAvailableGate($iata, $mode, $occupied);
    }

    /**
     * @param  array<string, mixed>  $destRunway
     * @return array<string, mixed>|null
     */
    private function selectRapidExit(array $destRunway, float $targetFrac): ?array
    {
        $exits = $destRunway['rapid_exits'] ?? [];
        if (empty($exits)) {
            return null;
        }

        foreach ($exits as $re) {
            if ((float) ($re['frac'] ?? 0.0) >= $targetFrac) {
                return $re;
            }
        }

        return $exits[count($exits) - 1];
    }

    private function surfaceRunwayMultiplier(string $surface): float
    {
        return match ($surface) {
            'CONTAMINATED' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
            'WET' => (float) config('game.emergency.wet_runway_factor', 1.15),
            default => 1.0,
        };
    }

    private function estimateBoardingGameSec(Flight $flight, mixed $plane): float
    {
        $baseMin = (float) config('game.atc_ground_phases.onboarding_game_min_base', 15);
        $pax = $flight->totalPassengers();
        $cargoTons = $flight->totalCargoKg() / 1000.0;
        $extraMin = $flight->isCargo()
            ? min(35.0, $cargoTons * 0.45)
            : min(35.0, $pax * 0.09);

        return ($baseMin + $extraMin) * 60.0;
    }

    private function estimateOffboardingGameSec(Flight $flight, mixed $plane): float
    {
        $baseMin = (float) config('game.atc_ground_phases.offboarding_game_min_base', 10);
        $pax = $flight->totalPassengers();
        $cargoTons = $flight->totalCargoKg() / 1000.0;
        $extraMin = $flight->isCargo()
            ? min(25.0, $cargoTons * 0.35)
            : min(22.0, $pax * 0.06);

        return ($baseMin + $extraMin) * 60.0;
    }

    private function gameSecToRealMs(float $gameSec, float $timeScale, int $minRealMs = 1000): int
    {
        return max($minRealMs, (int) round(($gameSec / max(0.0167, $timeScale)) * 1000.0));
    }

    private function distanceDurationRealMs(float $distKm, float $vStartKts, float $vEndKts, float $timeScale, int $minRealMs = 1000): int
    {
        $avgKts = max(4.0, 0.5 * ($vStartKts + $vEndKts));
        $avgKmh = $avgKts * self::KTS_TO_KMH;
        $gameSec = ($distKm / $avgKmh) * 3600.0;

        return $this->gameSecToRealMs($gameSec, $timeScale, $minRealMs);
    }

    /**
     * @param  array{0: float, 1: float}  $point
     * @return array<string, mixed>
     */
    private function makeStationarySegment(
        string $phase,
        array $point,
        float $headingStart,
        float $headingEnd,
        int $altFt,
        int $startMs,
        int $durMs,
        float $cumDistKm,
        float $windKts = 0.0,
    ): array {
        $pt = [round((float) $point[0], 6), round((float) $point[1], 6)];
        $w = round($windKts, 1);

        return [
            'phase' => $phase,
            'kind' => 'stationary',
            'start_ms' => $startMs,
            'end_ms' => $startMs + $durMs,
            'start_alt_ft' => $altFt,
            'end_alt_ft' => $altFt,
            'alt_profile' => 'linear',
            'v_start_kts' => 0.0,
            'v_end_kts' => 0.0,
            'accel_profile' => 'constant',
            'heading_start' => round(TrajectoryEvaluator::wrapDeg($headingStart), 2),
            'heading_end' => round(TrajectoryEvaluator::wrapDeg($headingEnd), 2),
            'reverse_heading' => false,
            'length_km' => 0.0,
            'cum_dist_start_km' => round($cumDistKm, 3),
            'wind_kts' => $w,
            'wind_start_kts' => $w,
            'wind_end_kts' => $w,
            'points' => [$pt],
            'cum_pts_km' => [0.0],
        ];
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function makeMovingSegment(
        string $phase,
        string $kind,
        array $points,
        float $vStartKts,
        float $vEndKts,
        string $accelProfile,
        int $altStartFt,
        int $altEndFt,
        string $altProfile,
        int $startMs,
        int $durMs,
        float $cumDistStartKm,
        float $windKts,
        array $extra = [],
    ): array {
        $cleanPts = $this->roundPoints($points);
        $cumPts = $this->buildCumDistances($cleanPts);
        $lenKm = (float) ($cumPts[count($cumPts) - 1] ?? 0.0);

        $n = count($cleanPts);
        $hStart = $n >= 2
            ? TrajectoryEvaluator::bearing($cleanPts[0][1], $cleanPts[0][0], $cleanPts[1][1], $cleanPts[1][0])
            : 0.0;
        $hEnd = $n >= 2
            ? TrajectoryEvaluator::finalBearing($cleanPts[$n - 2][1], $cleanPts[$n - 2][0], $cleanPts[$n - 1][1], $cleanPts[$n - 1][0])
            : $hStart;
        $w = round($windKts, 1);

        return array_merge([
            'phase' => $phase,
            'kind' => $kind,
            'start_ms' => $startMs,
            'end_ms' => $startMs + $durMs,
            'start_alt_ft' => $altStartFt,
            'end_alt_ft' => $altEndFt,
            'alt_profile' => $altProfile,
            'v_start_kts' => round($vStartKts, 2),
            'v_end_kts' => round($vEndKts, 2),
            'accel_profile' => $accelProfile,
            'heading_start' => round(TrajectoryEvaluator::wrapDeg($hStart), 2),
            'heading_end' => round(TrajectoryEvaluator::wrapDeg($hEnd), 2),
            'reverse_heading' => false,
            'length_km' => round($lenKm, 4),
            'cum_dist_start_km' => round($cumDistStartKm, 3),
            'wind_kts' => $w,
            'wind_start_kts' => $w,
            'wind_end_kts' => $w,
            'points' => $cleanPts,
            'cum_pts_km' => $cumPts,
        ], $extra);
    }

    /**
     * @param  array<string, mixed>  $traj
     */
    private function syncTrajectoryMilestones(array &$traj): void
    {
        $segments = $traj['segments'] ?? [];
        if (empty($segments)) {
            return;
        }

        $traj['start_ms'] = (int) $segments[0]['start_ms'];
        $traj['end_ms'] = (int) $segments[count($segments) - 1]['end_ms'];
        $seenPushback = false;
        $seenTakeoff = false;
        $seenFlare = false;
        $seenOffboard = false;

        foreach ($segments as $seg) {
            $phase = (string) ($seg['phase'] ?? '');
            if ($phase === 'PUSHBACK' && ! $seenPushback) {
                $seenPushback = true;
                $traj['taxi_out_at_ms'] = (int) $seg['start_ms'];
            } elseif ($phase === 'TAKEOFF_ROLL' && ! $seenTakeoff) {
                $seenTakeoff = true;
                $traj['departed_at_ms'] = (int) $seg['start_ms'];
                $traj['airborne_ms'] = (int) $seg['end_ms'];
            } elseif ($phase === 'FLARE_ROLLOUT' && ! $seenFlare) {
                $seenFlare = true;
                $traj['touchdown_ms'] = (int) $seg['start_ms'];
            } elseif ($phase === 'OFFBOARDING' && ! $seenOffboard) {
                $seenOffboard = true;
                $traj['arrived_gate_ms'] = (int) $seg['start_ms'];
            }
        }
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @param  array<int, float>  $cum
     * @return array<int, array{0: float, 1: float}>
     */
    private function slicePolylineByKm(array $points, array $cum, float $fromKm, float $toKm): array
    {
        $n = count($points);
        if ($n < 2) {
            return $points;
        }
        $total = (float) $cum[$n - 1];
        $start = TrajectoryEvaluator::clamp($fromKm, 0.0, $total);
        $end = TrajectoryEvaluator::clamp($toKm, $start, $total);

        $out = [$this->pointAtKm($points, $cum, $start)];
        for ($i = 1; $i < $n - 1; $i++) {
            if ((float) $cum[$i] > ($start + 0.05) && (float) $cum[$i] < ($end - 0.05)) {
                $out[] = $points[$i];
            }
        }
        $out[] = $this->pointAtKm($points, $cum, $end);

        return $this->dedupePoints($out, 0.01);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @param  array<int, float>  $cum
     * @return array{0: float, 1: float}
     */
    private function pointAtKm(array $points, array $cum, float $targetKm): array
    {
        $n = count($points);
        for ($i = 0; $i < $n - 1; $i++) {
            if ($targetKm <= (float) $cum[$i + 1] || $i === $n - 2) {
                $len = max(1e-6, (float) $cum[$i + 1] - (float) $cum[$i]);
                $f = TrajectoryEvaluator::clamp(($targetKm - (float) $cum[$i]) / $len, 0.0, 1.0);

                return TrajectoryEvaluator::slerp(
                    (float) $points[$i][1],
                    (float) $points[$i][0],
                    (float) $points[$i + 1][1],
                    (float) $points[$i + 1][0],
                    $f
                );
            }
        }

        return $points[$n - 1];
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return array<int, float>
     */
    private function buildCumDistances(array $points): array
    {
        $cum = [0.0];
        $acc = 0.0;
        for ($i = 0; $i < count($points) - 1; $i++) {
            $acc += TrajectoryEvaluator::haversineKm(
                (float) $points[$i][1],
                (float) $points[$i][0],
                (float) $points[$i + 1][1],
                (float) $points[$i + 1][0]
            );
            $cum[] = round($acc, 4);
        }

        return $cum;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     */
    private function polylineDistanceKm(array $points): float
    {
        $acc = 0.0;
        for ($i = 0; $i < count($points) - 1; $i++) {
            $acc += TrajectoryEvaluator::haversineKm(
                (float) $points[$i][1],
                (float) $points[$i][0],
                (float) $points[$i + 1][1],
                (float) $points[$i + 1][0]
            );
        }

        return $acc;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return array<int, array{0: float, 1: float}>
     */
    private function roundPoints(array $points): array
    {
        return array_values(array_map(
            static fn (array $p): array => [round((float) $p[0], 6), round((float) $p[1], 6)],
            $points
        ));
    }

    /**
     * Deduplicates consecutive points closer than $minSepKm WITHOUT appending a duplicate final point!
     * When the final point is within $minSepKm of the previous kept point, replaces the last point in-place
     * to preserve the exact endpoint with ZERO zero-length legs.
     *
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return array<int, array{0: float, 1: float}>
     */
    private function dedupePoints(array $points, float $minSepKm = 0.005): array
    {
        $n = count($points);
        if ($n <= 1) {
            return $points;
        }
        $out = [$points[0]];
        for ($i = 1; $i < $n; $i++) {
            $prev = $out[count($out) - 1];
            $d = TrajectoryEvaluator::haversineKm((float) $prev[1], (float) $prev[0], (float) $points[$i][1], (float) $points[$i][0]);
            if ($d >= $minSepKm) {
                $out[] = $points[$i];
            } elseif ($i === $n - 1 && count($out) > 1) {
                $out[count($out) - 1] = $points[$i];
            }
        }

        return $out;
    }

    /**
     * @return array{0: float, 1: float} [lng, lat]
     */
    private function offsetPointKm(float $lng, float $lat, float $bearingDeg, float $distanceKm): array
    {
        $ang = $distanceKm / self::EARTH_RADIUS_KM;
        $brng = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lon1 = deg2rad($lng);

        $lat2 = asin(sin($lat1) * cos($ang) + cos($lat1) * sin($ang) * cos($brng));
        $lon2 = $lon1 + atan2(sin($brng) * sin($ang) * cos($lat1), cos($ang) - sin($lat1) * sin($lat2));

        return [round(rad2deg($lon2), 6), round(rad2deg($lat2), 6)];
    }
}
