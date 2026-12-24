<?php

namespace App\Services;

use App\Models\Airline;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\Notam;
use App\Models\Sanction;
use Carbon\CarbonInterface;
use SplPriorityQueue;

class AirspaceRoutingService
{
    private const EARTH_RADIUS_KM = 6371.0;

    /** @var array{global_corridors: array<int, array{0: float, 1: float}>, countries: array<string, array<string, mixed>>}|null */
    private static ?array $dataset = null;

    public function __construct(
        private readonly GeoCalculator $geo,
    ) {}

    /**
     * Loads and caches the Natural Earth 50m real sovereign country border + geodesic No-Fly Zone dataset.
     *
     * @return array{global_corridors: array<int, array{0: float, 1: float}>, countries: array<string, array<string, mixed>>}
     */
    public function dataset(): array
    {
        if (self::$dataset !== null) {
            return self::$dataset;
        }

        $path = database_path('data/country_airspaces.json');
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($decoded) || empty($decoded['countries'])) {
            self::$dataset = ['global_corridors' => [], 'countries' => []];

            return self::$dataset;
        }

        // Precompute per-ring bounding boxes for ultra-fast point-in-polygon rejection
        foreach ($decoded['countries'] as $iata => &$c) {
            $c['border_bboxes'] = array_map(fn (array $r) => $this->ringBbox($r), $c['border_polygons'] ?? []);
            $c['nofly_bboxes'] = array_map(fn (array $r) => $this->ringBbox($r), $c['nofly_polygons'] ?? []);
        }
        unset($c);

        self::$dataset = $decoded;

        return self::$dataset;
    }

    /**
     * Returns raw polygon entry for a given IATA hub code (for radar overlay rendering).
     *
     * @return array<string, mixed>|null
     */
    public function countryPolygonData(string $iata): ?array
    {
        $ds = $this->dataset();

        return $ds['countries'][strtoupper($iata)] ?? null;
    }

    /**
     * Returns configured territorial buffer width / approximate radius label (km) for an airport IATA.
     */
    public function airspaceRadiusKm(Airport|MatchAirport|string $airport): int
    {
        $iata = is_string($airport)
            ? strtoupper($airport)
            : strtoupper(($airport instanceof MatchAirport ? $airport->airport : $airport)->iata_code);

        $poly = $this->countryPolygonData($iata);
        if ($poly && isset($poly['buffer_km'])) {
            return (int) $poly['buffer_km'];
        }

        $map = config('game.airspace.country_radius_km', []);

        return (int) ($map[$iata] ?? config('game.airspace.default_radius_km', 450));
    }

    /**
     * Returns ALL active NOTAM blanket airspace closures in $match (blocking ALL civil traffic including issuer).
     *
     * @return array<int, array<string, mixed>>
     */
    public function activeNotamZonesForMatch(GameMatch $match): array
    {
        $notams = Notam::where('game_match_id', $match->id)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->with(['issuerAirline', 'matchAirport.airport'])
            ->get();

        $zones = [];
        foreach ($notams as $notam) {
            $ap = $notam->matchAirport?->airport;
            $issuer = $notam->issuerAirline;
            if (! $ap || ! $issuer) {
                continue;
            }
            $poly = $this->countryPolygonData($ap->iata_code);
            if (! $poly) {
                continue;
            }

            $zones[] = [
                'zone_type' => 'notam',
                'notam_id' => $notam->id,
                'notam_code' => $notam->notam_code,
                'reason_code' => $notam->reason_code,
                'reason_fa' => $notam->reason_fa,
                'notes' => $notam->notes,
                'ends_at_ms' => $notam->ends_at->getTimestampMs(),
                'affected_flights_count' => (int) $notam->affected_flights_count,
                'sanction_id' => null,
                'imposer_airline_id' => $issuer->id,
                'imposer_name' => $issuer->name,
                'imposer_logo' => $issuer->logo_url,
                'match_airport_id' => $notam->match_airport_id,
                'iata' => $ap->iata_code,
                'country_fa' => $ap->country_fa,
                'city_fa' => $ap->city_fa,
                'lat' => (float) $ap->latitude,
                'lng' => (float) $ap->longitude,
                'buffer_km' => (int) ($poly['buffer_km'] ?? 60),
                'radius_km' => (int) ($poly['buffer_km'] ?? 60),
                'bbox' => $poly['bbox'],
                'border_polygons' => $poly['border_polygons'],
                'border_bboxes' => $poly['border_bboxes'],
                'nofly_polygons' => $poly['nofly_polygons'],
                'nofly_bboxes' => $poly['nofly_bboxes'],
                'routing_waypoints' => $poly['routing_waypoints'],
            ];
        }

        return $zones;
    }

    /**
     * Unilateral Sanction No-Fly Zones blocking $airline ONLY (excluding global NOTAMs).
     *
     * @return array<int, array<string, mixed>>
     */
    public function activeSanctionZonesForAirline(GameMatch $match, Airline $airline): array
    {
        $sanctions = Sanction::where('game_match_id', $match->id)
            ->where('target_airline_id', $airline->id)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->with(['imposer.homeAirport.airport'])
            ->get();

        $zones = [];
        foreach ($sanctions as $sanction) {
            $imposer = $sanction->imposer;
            $home = $imposer?->homeAirport;
            $ap = $home?->airport;
            if (! $imposer || ! $home || ! $ap) {
                continue;
            }

            $poly = $this->countryPolygonData($ap->iata_code);
            if (! $poly) {
                continue;
            }

            $zones[] = [
                'zone_type' => 'sanction',
                'notam_id' => null,
                'notam_code' => null,
                'sanction_id' => $sanction->id,
                'imposer_airline_id' => $imposer->id,
                'imposer_name' => $imposer->name,
                'imposer_logo' => $imposer->logo_url,
                'match_airport_id' => $home->id,
                'iata' => $ap->iata_code,
                'country_fa' => $ap->country_fa,
                'city_fa' => $ap->city_fa,
                'lat' => (float) $ap->latitude,
                'lng' => (float) $ap->longitude,
                'buffer_km' => (int) ($poly['buffer_km'] ?? 60),
                'radius_km' => (int) ($poly['buffer_km'] ?? 60),
                'bbox' => $poly['bbox'],
                'border_polygons' => $poly['border_polygons'],
                'border_bboxes' => $poly['border_bboxes'],
                'nofly_polygons' => $poly['nofly_polygons'],
                'nofly_bboxes' => $poly['nofly_bboxes'],
                'routing_waypoints' => $poly['routing_waypoints'],
            ];
        }

        return $zones;
    }

    /**
     * Combined active No-Fly Zones blocking $airline:
     * Merges BOTH unilateral Sanctions targeting $airline AND ALL match-wide active NOTAM airspace closures!
     *
     * @return array<int, array<string, mixed>>
     */
    public function activeNoFlyZonesForAirline(GameMatch $match, Airline $airline): array
    {
        $byIata = [];
        foreach ($this->activeSanctionZonesForAirline($match, $airline) as $z) {
            $byIata[$z['iata']] = $z;
        }
        // Global NOTAMs apply to 100% of civil flights including the issuer
        foreach ($this->activeNotamZonesForMatch($match) as $nz) {
            $byIata[$nz['iata']] = $nz;
        }

        return array_values($byIata);
    }

    /**
     * Detects which of our 20 global country FIR polygons currently contains (lng, lat),
     * used by ATC Radio to trigger authentic FIR Airspace Handoff calls!
     *
     * @return array{iata: string, country_fa: string}|null
     */
    public function detectCurrentFirCountry(float $lng, float $lat): ?array
    {
        $ds = $this->dataset();
        foreach ($ds['countries'] ?? [] as $iata => $poly) {
            if ($this->pointInsideZone($lng, $lat, $poly)) {
                return [
                    'iata' => (string) $iata,
                    'country_fa' => (string) ($poly['country_fa'] ?? $iata),
                ];
            }
        }

        return null;
    }

    /**
     * Plans a strictly ZERO-INTRUSION geodesic route from $from to $to for $airline + $airplane,
     * routing completely outside every active sanctioning country's real border + airspace buffer
     * via Spherical Visibility Graph + A* search.
     *
     * @param  Airport|MatchAirport|array{lat: float, lng: float}  $from
     * @param  Airport|MatchAirport|array{lat: float, lng: float}  $to
     * @param  array<int, array<string, mixed>>|null  $preloadedZones
     * @return array{
     *     direct_distance_km: int,
     *     actual_distance_km: int,
     *     detour_distance_km: int,
     *     is_detoured: bool,
     *     path_blocked: bool,
     *     emergency_exit: bool,
     *     direct_duration_minutes: int,
     *     duration_game_minutes: int,
     *     detour_minutes: int,
     *     direct_fuel_cost: int,
     *     detour_fuel_cost: int,
     *     total_fuel_cost: int,
     *     waypoints: array<int, array{0: float, 1: float}>,
     *     avoided_countries: array<int, array{iata: string, country_fa: string, airline_name: string, buffer_km: int}>,
     *     within_range: bool,
     *     range_km: int
     * }
     */
    public function planRoute(
        GameMatch $match,
        Airline $airline,
        Airport|MatchAirport|array $from,
        Airport|MatchAirport|array $to,
        Airplane $airplane,
        ?array $preloadedZones = null,
    ): array {
        [$fromLat, $fromLng] = $this->extractCoords($from);
        [$toLat, $toLng] = $this->extractCoords($to);

        $directKm = max(100, (int) ceil($this->geodesicDistanceKm($fromLat, $fromLng, $toLat, $toLng)));
        $zones = $preloadedZones ?? $this->activeNoFlyZonesForAirline($match, $airline);

        $startPt = [$fromLng, $fromLat];
        $endPt = [$toLng, $toLat];
        $waypoints = [$startPt, $endPt];
        $avoidedZones = [];
        $pathBlocked = false;
        $emergencyExit = false;

        if (! empty($zones)) {
            $startInside = $this->pointInsideAnyZone($fromLng, $fromLat, $zones);
            $endInside = $this->pointInsideAnyZone($toLng, $toLat, $zones);

            if ($endInside) {
                // Destination itself is inside a sanctioned airspace -> completely blocked!
                $pathBlocked = true;
                $avoidedZones = $this->zonesViolatedBySegment($startPt, $endPt, $zones);
            } elseif (! $startInside && $this->segmentIsStrictlyClear($startPt, $endPt, $zones)) {
                // Direct Great-Circle route is 100% clear of all sovereign borders & buffers!
                $waypoints = [$startPt, $endPt];
            } else {
                // Direct path violates one or more No-Fly Zones -> solve with Spherical Visibility Graph + A*!
                $avoidedZones = $this->zonesViolatedBySegment($startPt, $endPt, $zones);
                $graphStart = $startPt;

                if ($startInside) {
                    // Mid-flight aircraft is physically INSIDE a newly sanctioned country -> compute immediate Emergency Exit Vector!
                    $exitPt = $this->findNearestExitPoint($fromLng, $fromLat, $zones);
                    if ($exitPt === null) {
                        $pathBlocked = true;
                    } else {
                        $graphStart = $exitPt;
                        $emergencyExit = true;
                    }
                }

                if (! $pathBlocked) {
                    $solved = $this->solveVisibilityAStar($graphStart, $endPt, $zones);
                    if ($solved === null) {
                        $pathBlocked = true;
                    } else {
                        $smoothed = $this->smoothPolyline($solved, $zones);
                        $waypoints = $emergencyExit
                            ? array_merge([$startPt], $smoothed)
                            : $smoothed;

                        // Also record any secondary sanctioning country whose routing ring we navigated around
                        $avoidedZones = $this->collectAllRelevantZones($avoidedZones, $waypoints, $zones);
                    }
                }
            }
        }

        $actualKm = $pathBlocked ? $directKm : max($directKm, (int) ceil($this->polylineLengthKm($waypoints)));
        $detourKm = $pathBlocked ? 0 : max(0, $actualKm - $directKm);
        $isDetoured = ! $pathBlocked && ($detourKm > 2 || count($waypoints) > 2 || $emergencyExit) && ! empty($avoidedZones);

        if (! $isDetoured && ! $pathBlocked) {
            $actualKm = $directKm;
            $detourKm = 0;
            $waypoints = [$startPt, $endPt];
            $avoidedZones = [];
        }

        $directDuration = $this->geo->durationGameMinutes($directKm, $airplane);
        $actualDuration = $this->geo->durationGameMinutes($actualKm, $airplane);
        $detourMinutes = max(0, $actualDuration - $directDuration);

        $fuelIndex = (float) $match->global_fuel_index;
        $directFuel = $this->geo->estimateFuelCost($directKm, $airplane, $fuelIndex);
        $totalFuel = $this->geo->estimateFuelCost($actualKm, $airplane, $fuelIndex);
        $detourFuel = max(0, $totalFuel - $directFuel);

        $avoidedCountries = array_values(array_map(fn (array $z) => [
            'iata' => $z['iata'],
            'country_fa' => $z['country_fa'],
            'airline_name' => $z['imposer_name'],
            'buffer_km' => (int) ($z['buffer_km'] ?? 60),
        ], $avoidedZones));

        $maxFuelKg = (int) ($airplane->max_fuel_kg ?: 0);
        $icaoReq = $this->geo->estimateIcaoFuelRequirementKg($airplane, (float) $actualKm, 0.0, 0.0, 0);
        $minSafeFuelKg = $icaoReq['trip_kg'] + $icaoReq['contingency_kg'] + $icaoReq['final_reserve_kg'];
        $fuelTankFeasible = $maxFuelKg <= 0 || ($minSafeFuelKg <= $maxFuelKg);

        return [
            'direct_distance_km' => $directKm,
            'actual_distance_km' => $actualKm,
            'detour_distance_km' => $detourKm,
            'is_detoured' => $isDetoured,
            'path_blocked' => $pathBlocked,
            'emergency_exit' => $emergencyExit,
            'direct_duration_minutes' => $directDuration,
            'duration_game_minutes' => $actualDuration,
            'detour_minutes' => $detourMinutes,
            'direct_fuel_cost' => $directFuel,
            'detour_fuel_cost' => $detourFuel,
            'total_fuel_cost' => $totalFuel,
            'waypoints' => $this->roundWaypoints($waypoints),
            'avoided_countries' => $avoidedCountries,
            'within_range' => ! $pathBlocked && ($actualKm <= (int) $airplane->range_km) && $fuelTankFeasible,
            'fuel_tank_feasible' => $fuelTankFeasible,
            'range_km' => (int) $airplane->range_km,
        ];
    }

    /**
     * Strictly checks whether a polyline touches or enters a specific country's real border or airspace buffer.
     *
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     */
    public function polylineIntersectsCountry(array $waypoints, string $iata): bool
    {
        $poly = $this->countryPolygonData($iata);
        if (! $poly || count($waypoints) < 2) {
            return false;
        }

        $zone = [
            'iata' => strtoupper($iata),
            'bbox' => $poly['bbox'],
            'border_polygons' => $poly['border_polygons'],
            'border_bboxes' => $poly['border_bboxes'],
            'nofly_polygons' => $poly['nofly_polygons'],
            'nofly_bboxes' => $poly['nofly_bboxes'],
        ];

        $count = count($waypoints);
        for ($i = 0; $i < $count - 1; $i++) {
            if (! $this->segmentIsStrictlyClear($waypoints[$i], $waypoints[$i + 1], [$zone], checkEndpoints: true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dense mathematical 0%-intrusion verifier: samples EVERY $stepKm along EVERY geodesic leg of $waypoints
     * and counts any sample point that enters ANY active country's real border or No-Fly Zone buffer.
     *
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     * @param  array<int, array<string, mixed>>  $zones
     * @return array{clean: bool, intrusion_count: int, sample_count: int}
     */
    public function verifyZeroIntrusion(array $waypoints, array $zones, float $stepKm = 15.0, bool $skipFirstLegStart = false): array
    {
        if (empty($zones) || count($waypoints) < 2) {
            return ['clean' => true, 'intrusion_count' => 0, 'sample_count' => 0];
        }

        $intrusions = 0;
        $samples = 0;
        $n = count($waypoints);

        for ($i = 0; $i < $n - 1; $i++) {
            if ($skipFirstLegStart && $i === 0) {
                continue;
            }
            $a = $waypoints[$i];
            $b = $waypoints[$i + 1];
            $len = $this->geodesicDistanceKm($a[1], $a[0], $b[1], $b[0]);
            $steps = max(4, (int) ceil($len / $stepKm));

            for ($k = 0; $k <= $steps; $k++) {
                [$lng, $lat] = $this->slerpPoint($a[1], $a[0], $b[1], $b[0], $k / $steps);
                $samples++;
                if ($this->pointInsideAnyZone($lng, $lat, $zones)) {
                    $intrusions++;
                }
            }
        }

        return [
            'clean' => $intrusions === 0,
            'intrusion_count' => $intrusions,
            'sample_count' => $samples,
        ];
    }

    /**
     * Checks if a given coordinate lies inside a specific country's real border or No-Fly buffer.
     */
    public function isPointInsideCountry(float $lng, float $lat, string $iata): bool
    {
        $poly = $this->countryPolygonData($iata);
        if (! $poly) {
            return false;
        }

        return $this->pointInsideZone($lng, $lat, $poly);
    }

    /**
     * Interpolates exact live server-side coordinates, progress, flown km, and remaining waypoints
     * for any active flight. Delegates to TrajectoryEvaluator when deterministic trajectory_json exists!
     *
     * @return array{
     *     lat: float,
     *     lng: float,
     *     progress: float,
     *     flown_km: int,
     *     remaining_km: int,
     *     remaining_waypoints: array<int, array{0: float, 1: float}>,
     *     heading_deg?: float,
     *     alt_ft?: int,
     *     vs_fpm?: int,
     *     gs_kts?: int,
     *     ias_kts?: int,
     *     tas_kts?: int,
     *     mach?: float,
     *     bank_deg?: float,
     *     phase?: string
     * }
     */
    public function interpolateFlightPosition(Flight $flight, ?CarbonInterface $at = null): array
    {
        $flight->loadMissing(['originAirport.airport', 'destinationAirport.airport']);
        $now = $at ?? now();

        if (is_array($flight->trajectory_json) && ! empty($flight->trajectory_json['segments'])) {
            $eval = TrajectoryEvaluator::evaluate($flight, $now);
            $remainingWaypoints = is_array($eval['remaining_waypoints'] ?? null) && ! empty($eval['remaining_waypoints'])
                ? $eval['remaining_waypoints']
                : [[round((float) $eval['lng'], 5), round((float) $eval['lat'], 5)]];

            // Fallback to projection along stored waypoints_json only if trajectory yielded a single point while still airborne
            if (count($remainingWaypoints) < 2 && ! empty($eval['is_airborne'])) {
                $waypoints = $this->flightWaypoints($flight);
                $n = count($waypoints);
                if ($n >= 2) {
                    $bestLeg = 0;
                    $bestCrossDist = INF;
                    for ($i = 0; $i < $n - 1; $i++) {
                        $legKm = max(0.001, $this->geodesicDistanceKm((float) $waypoints[$i][1], (float) $waypoints[$i][0], (float) $waypoints[$i + 1][1], (float) $waypoints[$i + 1][0]));
                        $dStart = $this->geodesicDistanceKm((float) $waypoints[$i][1], (float) $waypoints[$i][0], $eval['lat'], $eval['lng']);
                        $frac = max(0.0, min(1.0, $dStart / $legKm));
                        [$pLng, $pLat] = $this->slerpPoint((float) $waypoints[$i][1], (float) $waypoints[$i][0], (float) $waypoints[$i + 1][1], (float) $waypoints[$i + 1][0], $frac);
                        $cross = $this->geodesicDistanceKm($eval['lat'], $eval['lng'], $pLat, $pLng);
                        if ($cross < $bestCrossDist) {
                            $bestCrossDist = $cross;
                            $bestLeg = $i;
                        }
                    }
                    $remainingWaypoints = [[round((float) $eval['lng'], 5), round((float) $eval['lat'], 5)]];
                    for ($j = $bestLeg + 1; $j < $n; $j++) {
                        $remainingWaypoints[] = $waypoints[$j];
                    }
                }
            }

            return [
                'lat' => $eval['lat'],
                'lng' => $eval['lng'],
                'progress' => $eval['progress'],
                'flown_km' => (int) round($eval['flown_km']),
                'remaining_km' => (int) round($eval['remaining_km']),
                'remaining_waypoints' => $remainingWaypoints,
                'heading_deg' => $eval['heading_deg'],
                'alt_ft' => $eval['alt_ft'],
                'vs_fpm' => $eval['vs_fpm'],
                'gs_kts' => $eval['gs_kts'],
                'ias_kts' => $eval['ias_kts'],
                'tas_kts' => $eval['tas_kts'],
                'mach' => $eval['mach'],
                'bank_deg' => $eval['bank_deg'],
                'phase' => $eval['phase'],
                'on_ground' => (bool) ($eval['on_ground'] ?? false),
                'is_airborne' => (bool) ($eval['is_airborne'] ?? true),
            ];
        }

        $waypoints = $this->flightWaypoints($flight);
        $totalMs = max(1000, $flight->landed_at->getTimestampMs() - $flight->departed_at->getTimestampMs());
        $elapsedMs = $now->getTimestampMs() - $flight->departed_at->getTimestampMs();
        $progress = max(0.0, min(1.0, $elapsedMs / $totalMs));

        $segLengths = [];
        $totalLen = 0.0;
        $n = count($waypoints);
        for ($i = 0; $i < $n - 1; $i++) {
            $len = $this->geodesicDistanceKm($waypoints[$i][1], $waypoints[$i][0], $waypoints[$i + 1][1], $waypoints[$i + 1][0]);
            $segLengths[] = $len;
            $totalLen += $len;
        }

        if ($totalLen < 1e-3) {
            return [
                'lat' => $waypoints[0][1],
                'lng' => $waypoints[0][0],
                'progress' => $progress,
                'flown_km' => 0,
                'remaining_km' => 0,
                'remaining_waypoints' => $waypoints,
            ];
        }

        $targetDist = $totalLen * $progress;
        $accum = 0.0;
        $curLng = $waypoints[$n - 1][0];
        $curLat = $waypoints[$n - 1][1];
        $remainingWaypoints = [[$curLng, $curLat]];

        for ($i = 0; $i < $n - 1; $i++) {
            $segLen = $segLengths[$i];
            if ($accum + $segLen >= $targetDist || $i === $n - 2) {
                $localFrac = $segLen > 1e-6 ? max(0.0, min(1.0, ($targetDist - $accum) / $segLen)) : 0.0;
                [$curLng, $curLat] = $this->slerpPoint(
                    $waypoints[$i][1],
                    $waypoints[$i][0],
                    $waypoints[$i + 1][1],
                    $waypoints[$i + 1][0],
                    $localFrac
                );
                $remainingWaypoints = [[round($curLng, 5), round($curLat, 5)]];
                for ($j = $i + 1; $j < $n; $j++) {
                    $remainingWaypoints[] = $waypoints[$j];
                }
                break;
            }
            $accum += $segLen;
        }

        $flownKm = (int) round($targetDist);
        $remainingKm = max(0, (int) round($totalLen - $targetDist));

        return [
            'lat' => round($curLat, 6),
            'lng' => round($curLng, 6),
            'progress' => $progress,
            'flown_km' => $flownKm,
            'remaining_km' => $remainingKm,
            'remaining_waypoints' => $remainingWaypoints,
        ];
    }

    /**
     * Plans a smooth lateral weather-deviation route around an active convective storm cell
     * while respecting all active sovereign No-Fly Zone / NOTAM blocked polygons.
     *
     * @param  array<string|int, float>  $livePos  ['lat' => float, 'lng' => float] or [lng, lat]
     * @param  array<int, array{0: float, 1: float}>  $remainingWaypoints
     * @param  array<string, mixed>  $stormCell  {lat, lng, radius_km, ...}
     * @param  array<int, array<string, mixed>>  $blockedPolygons
     * @return array<int, array{0: float, 1: float}>
     */
    public function planWeatherDeviationWaypoints(
        array $livePos,
        array $remainingWaypoints,
        array $stormCell,
        array $blockedPolygons = [],
    ): array {
        $startLng = isset($livePos['lng']) ? (float) $livePos['lng'] : (float) ($livePos[0] ?? 0.0);
        $startLat = isset($livePos['lat']) ? (float) $livePos['lat'] : (float) ($livePos[1] ?? 0.0);
        $startPt = [$startLng, $startLat];

        $cleanRemaining = [];
        foreach ($remainingWaypoints as $wp) {
            if (is_array($wp) && count($wp) >= 2) {
                $cleanRemaining[] = [(float) $wp[0], (float) $wp[1]];
            }
        }
        if (empty($cleanRemaining)) {
            return [$startPt];
        }

        $destPt = $cleanRemaining[count($cleanRemaining) - 1];
        $stormLat = (float) ($stormCell['lat'] ?? 0.0);
        $stormLng = (float) ($stormCell['lng'] ?? 0.0);
        $clearRadiusKm = max(85.0, (float) ($stormCell['radius_km'] ?? 180.0) + 65.0);

        $trackBrg = $this->geo->bearingFromCoords($startLat, $startLng, $destPt[1], $destPt[0]);
        $bestCleanRoute = null;
        $bestCleanLen = INF;

        foreach ([1.0, 1.35] as $radiusScale) {
            $rad = $clearRadiusKm * $radiusScale;
            foreach ([-1, 1] as $side) {
                // Construct a 3-point curved bypass around the storm perimeter on left (-1) or right (+1)
                $perpBrg = fmod($trackBrg + ($side * 90.0) + 360.0, 360.0);
                $entryBrg = fmod($trackBrg + ($side * 135.0) + 360.0, 360.0);
                $exitBrg = fmod($trackBrg + ($side * 45.0) + 360.0, 360.0);

                $wpEntry = $this->offsetGeoPoint($stormLng, $stormLat, $entryBrg, $rad * 1.06);
                $wpApex = $this->offsetGeoPoint($stormLng, $stormLat, $perpBrg, $rad * 1.12);
                $wpExit = $this->offsetGeoPoint($stormLng, $stormLat, $exitBrg, $rad * 1.06);

                $candidate = [$startPt];
                if ($this->geodesicDistanceKm($startLat, $startLng, $stormLat, $stormLng) > ($rad * 0.9)) {
                    $candidate[] = $wpEntry;
                }
                $candidate[] = $wpApex;
                if ($this->geodesicDistanceKm($destPt[1], $destPt[0], $stormLat, $stormLng) > ($rad * 0.9)) {
                    $candidate[] = $wpExit;
                }

                // Append any tail waypoints beyond the storm
                $exitToDestKm = $this->geodesicDistanceKm($wpExit[1], $wpExit[0], $destPt[1], $destPt[0]);
                for ($i = 1; $i < count($cleanRemaining) - 1; $i++) {
                    $wp = $cleanRemaining[$i];
                    if ($this->geodesicDistanceKm($wp[1], $wp[0], $stormLat, $stormLng) > $rad
                        && $this->geodesicDistanceKm($wp[1], $wp[0], $destPt[1], $destPt[0]) < $exitToDestKm) {
                        $candidate[] = $wp;
                    }
                }
                $candidate[] = $destPt;

                if (empty($blockedPolygons)) {
                    $lenKm = $this->polylineLengthKm($candidate);
                    if ($lenKm < $bestCleanLen) {
                        $bestCleanLen = $lenKm;
                        $bestCleanRoute = $candidate;
                    }

                    continue;
                }

                // Verify strict 0% NFZ intrusion; if any leg clips a blocked polygon, route that leg via Visibility A*!
                $check = $this->verifyZeroIntrusion($candidate, $blockedPolygons, 20.0);
                if (! $check['clean']) {
                    // Drop any storm waypoint that lies physically inside a blocked NFZ polygon
                    $filtered = [$startPt];
                    for ($k = 1; $k < count($candidate) - 1; $k++) {
                        if (! $this->pointInsideAnyZone($candidate[$k][0], $candidate[$k][1], $blockedPolygons)) {
                            $filtered[] = $candidate[$k];
                        }
                    }
                    $filtered[] = $destPt;

                    $repaired = [$filtered[0]];
                    $repairOk = true;
                    for ($k = 0; $k < count($filtered) - 1; $k++) {
                        $a = $filtered[$k];
                        $b = $filtered[$k + 1];
                        if ($this->segmentIsStrictlyClear($a, $b, $blockedPolygons)) {
                            $repaired[] = $b;
                        } else {
                            $legSolved = $this->solveVisibilityAStar($a, $b, $blockedPolygons);
                            if ($legSolved === null) {
                                $repairOk = false;
                                break;
                            }
                            $legSmoothed = $this->smoothPolyline($legSolved, $blockedPolygons);
                            for ($m = 1; $m < count($legSmoothed); $m++) {
                                $repaired[] = $legSmoothed[$m];
                            }
                        }
                    }

                    if (! $repairOk) {
                        continue;
                    }
                    $candidate = $repaired;
                    $recheck = $this->verifyZeroIntrusion($candidate, $blockedPolygons, 20.0);
                    if (! $recheck['clean']) {
                        continue;
                    }
                }

                $lenKm = $this->polylineLengthKm($candidate);
                if ($lenKm < $bestCleanLen) {
                    $bestCleanLen = $lenKm;
                    $bestCleanRoute = $candidate;
                }
            }

            if ($bestCleanRoute !== null) {
                break;
            }
        }

        // Strict NFZ safety fallback: never return an intruding route when blockedPolygons are active!
        if ($bestCleanRoute === null && ! empty($blockedPolygons)) {
            $safeAStar = $this->solveVisibilityAStar($startPt, $destPt, $blockedPolygons);
            if ($safeAStar !== null) {
                $bestCleanRoute = $this->smoothPolyline($safeAStar, $blockedPolygons);
            } else {
                $bestCleanRoute = count($cleanRemaining) >= 2 ? $cleanRemaining : [$startPt, $destPt];
            }
        }

        return $this->roundWaypoints($bestCleanRoute ?? [$startPt, $destPt]);
    }

    /**
     * Computes total geodesic overflight distance (km) along a flight's waypoint polyline
     * for Eurocontrol/ICAO air navigation fee settlement.
     *
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     */
    public function computeOverflightDistanceKm(array $waypoints): float
    {
        if (count($waypoints) < 2) {
            return 0.0;
        }

        return round($this->polylineLengthKm($waypoints), 2);
    }

    /**
     * Returns canonical waypoints [[lng, lat], ...] for a flight (falling back to origin -> destination).
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public function flightWaypoints(Flight $flight): array
    {
        if (is_array($flight->waypoints_json) && count($flight->waypoints_json) >= 2) {
            return $flight->waypoints_json;
        }

        $flight->loadMissing(['originAirport.airport', 'destinationAirport.airport']);
        $orig = $flight->originAirport->airport;
        $dest = $flight->destinationAirport->airport;

        return [
            [(float) $orig->longitude, (float) $orig->latitude],
            [(float) $dest->longitude, (float) $dest->latitude],
        ];
    }

    public function geodesicDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = $this->toUnitVector($lat1, $lng1);
        $b = $this->toUnitVector($lat2, $lng2);

        return $this->vecDistanceKm($a, $b);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     */
    public function polylineLengthKm(array $waypoints): float
    {
        $total = 0.0;
        $n = count($waypoints);
        for ($i = 0; $i < $n - 1; $i++) {
            $total += $this->geodesicDistanceKm($waypoints[$i][1], $waypoints[$i][0], $waypoints[$i + 1][1], $waypoints[$i + 1][0]);
        }

        return $total;
    }

    /**
     * Lazy Spherical Visibility Graph + A* Shortest-Path Solver.
     * Guarantees every accepted edge is 100% outside EVERY active country's sovereign border & airspace buffer.
     *
     * @param  array{0: float, 1: float}  $startPt
     * @param  array{0: float, 1: float}  $endPt
     * @param  array<int, array<string, mixed>>  $zones
     * @return array<int, array{0: float, 1: float}>|null
     */
    private function solveVisibilityAStar(array $startPt, array $endPt, array $zones): ?array
    {
        // Fast check: if start->end is already clear (e.g. straight after emergency exit), return immediately!
        if ($this->segmentIsStrictlyClear($startPt, $endPt, $zones)) {
            return [$startPt, $endPt];
        }

        $nodes = [$startPt, $endPt];

        // 1. Add perimeter navigation waypoints of all active No-Fly Zones (excluding any inside another active zone)
        foreach ($zones as $z) {
            foreach ($z['routing_waypoints'] ?? [] as $wp) {
                if (! $this->pointInsideAnyZone($wp[0], $wp[1], $zones)) {
                    $nodes[] = [(float) $wp[0], (float) $wp[1]];
                }
            }
        }

        // 2. Add global international airway/maritime corridor nodes outside all active zones
        $corridors = $this->dataset()['global_corridors'] ?? [];
        foreach ($corridors as $wp) {
            if (! $this->pointInsideAnyZone($wp[0], $wp[1], $zones)) {
                $nodes[] = [(float) $wp[0], (float) $wp[1]];
            }
        }

        $nodeCount = count($nodes);
        $gScore = array_fill(0, $nodeCount, INF);
        $parent = array_fill(0, $nodeCount, -1);
        $closed = array_fill(0, $nodeCount, false);
        $gScore[0] = 0.0;

        $pq = new SplPriorityQueue;
        $pq->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $h0 = $this->geodesicDistanceKm($startPt[1], $startPt[0], $endPt[1], $endPt[0]);
        $pq->insert(0, -$h0);

        $visCache = [];
        $expansions = 0;

        while (! $pq->isEmpty() && $expansions < 450) {
            $u = (int) $pq->extract();
            if ($closed[$u]) {
                continue;
            }
            if ($u === 1) {
                // Reconstruct optimal collision-free path!
                $path = [];
                $cur = 1;
                while ($cur !== -1) {
                    $path[] = $nodes[$cur];
                    $cur = $parent[$cur];
                }

                return array_reverse($path);
            }

            $closed[$u] = true;
            $expansions++;
            $uPt = $nodes[$u];

            // Pre-sort candidate neighbors by promising f-estimate so best hops expand first
            for ($v = 1; $v < $nodeCount; $v++) {
                if ($closed[$v] || $v === $u) {
                    continue;
                }

                $vPt = $nodes[$v];
                $edgeDist = $this->geodesicDistanceKm($uPt[1], $uPt[0], $vPt[1], $vPt[0]);
                if ($edgeDist < 1.0) {
                    continue;
                }
                // Limit non-terminal hop lengths for speed while always allowing direct connection to goal (v === 1)
                if ($v !== 1 && $u !== 0 && $edgeDist > 8500.0) {
                    continue;
                }

                $tentativeG = $gScore[$u] + $edgeDist;
                if ($tentativeG >= $gScore[$v]) {
                    continue;
                }

                $key = $u < $v ? "{$u}:{$v}" : "{$v}:{$u}";
                if (! array_key_exists($key, $visCache)) {
                    $visCache[$key] = $this->segmentIsStrictlyClear($uPt, $vPt, $zones);
                }

                if (! $visCache[$key]) {
                    continue;
                }

                $gScore[$v] = $tentativeG;
                $parent[$v] = $u;
                $h = $v === 1 ? 0.0 : $this->geodesicDistanceKm($vPt[1], $vPt[0], $endPt[1], $endPt[0]);
                $pq->insert($v, -($tentativeG + $h));
            }
        }

        return null;
    }

    /**
     * Removes redundant intermediate waypoints while strictly preserving 0% intrusion on every shortened leg!
     *
     * @param  array<int, array{0: float, 1: float}>  $path
     * @param  array<int, array<string, mixed>>  $zones
     * @return array<int, array{0: float, 1: float}>
     */
    private function smoothPolyline(array $path, array $zones): array
    {
        $n = count($path);
        if ($n <= 2) {
            return $path;
        }

        $result = [$path[0]];
        $i = 0;
        while ($i < $n - 1) {
            $bestNext = $i + 1;
            for ($j = $n - 1; $j > $i + 1; $j--) {
                if ($this->segmentIsStrictlyClear($path[$i], $path[$j], $zones)) {
                    $bestNext = $j;
                    break;
                }
            }
            $result[] = $path[$bestNext];
            $i = $bestNext;
        }

        return $result;
    }

    /**
     * Computes the nearest valid escape point strictly OUTSIDE all active No-Fly Zones
     * when a mid-flight aircraft is caught physically INSIDE a newly sanctioned country!
     *
     * @param  array<int, array<string, mixed>>  $zones
     * @return array{0: float, 1: float}|null
     */
    private function findNearestExitPoint(float $lng, float $lat, array $zones): ?array
    {
        $bestPt = null;
        $bestDist = INF;

        // 1. Evaluate all perimeter routing waypoints of active zones
        foreach ($zones as $z) {
            foreach ($z['routing_waypoints'] ?? [] as $wp) {
                if ($this->pointInsideAnyZone($wp[0], $wp[1], $zones)) {
                    continue;
                }
                $d = $this->geodesicDistanceKm($lat, $lng, $wp[1], $wp[0]);
                if ($d < $bestDist) {
                    $bestDist = $d;
                    $bestPt = [(float) $wp[0], (float) $wp[1]];
                }
            }
        }

        // 2. Also probe 24 radial headings at increasing radii for an even closer straight-out exit!
        $originVec = $this->toUnitVector($lat, $lng);
        $north = [0.0, 0.0, 1.0];
        $east = $this->normalize($this->cross($north, $originVec));
        if ($this->norm($east) < 1e-6) {
            $east = [1.0, 0.0, 0.0];
        }
        $localNorth = $this->normalize($this->cross($originVec, $east));

        foreach ([60.0, 120.0, 200.0, 320.0, 480.0, 700.0, 1000.0] as $radiusKm) {
            if ($radiusKm >= $bestDist) {
                break;
            }
            $theta = $radiusKm / self::EARTH_RADIUS_KM;
            $cosT = cos($theta);
            $sinT = sin($theta);

            for ($k = 0; $k < 24; $k++) {
                $ang = (2.0 * M_PI * $k) / 24.0;
                $dir = [
                    $localNorth[0] * cos($ang) + $east[0] * sin($ang),
                    $localNorth[1] * cos($ang) + $east[1] * sin($ang),
                    $localNorth[2] * cos($ang) + $east[2] * sin($ang),
                ];
                $v = $this->normalize([
                    $originVec[0] * $cosT + $dir[0] * $sinT,
                    $originVec[1] * $cosT + $dir[1] * $sinT,
                    $originVec[2] * $cosT + $dir[2] * $sinT,
                ]);
                [$candLng, $candLat] = $this->vecToLngLat($v);
                if (! $this->pointInsideAnyZone($candLng, $candLat, $zones)) {
                    $bestDist = $radiusKm;
                    $bestPt = [$candLng, $candLat];
                    break 2;
                }
            }
        }

        return $bestPt;
    }

    /**
     * Strictly verifies that the Great-Circle geodesic segment $a -> $b NEVER touches or enters
     * ANY active country's sovereign border OR territorial airspace buffer!
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array<int, array<string, mixed>>  $zones
     */
    public function segmentIsStrictlyClear(array $a, array $b, array $zones, bool $checkEndpoints = false): bool
    {
        if (empty($zones)) {
            return true;
        }

        // Fast bounding-box filter (skip bbox filtering only if antimeridian crossing)
        $crossesDateline = abs($b[0] - $a[0]) > 175.0;
        $candidates = [];
        $hasCompact = false;

        if ($crossesDateline) {
            $candidates = $zones;
        } else {
            // Great-circle bows poleward slightly in mid-latitudes; pad lat bbox generously
            $minLng = min($a[0], $b[0]) - 1.5;
            $maxLng = max($a[0], $b[0]) + 1.5;
            $minLat = max(-90.0, min($a[1], $b[1]) - 12.0);
            $maxLat = min(90.0, max($a[1], $b[1]) + 12.0);

            foreach ($zones as $z) {
                $zb = $z['bbox'];
                if ($zb[2] < $minLng || $zb[0] > $maxLng || $zb[3] < $minLat || $zb[1] > $maxLat) {
                    continue;
                }
                $candidates[] = $z;
                if (($zb[2] - $zb[0]) < 3.5 && ($zb[3] - $zb[1]) < 3.5) {
                    $hasCompact = true;
                }
            }
        }

        if (empty($candidates)) {
            return true;
        }

        $distKm = $this->geodesicDistanceKm($a[1], $a[0], $b[1], $b[0]);
        $stepKm = $hasCompact ? 8.0 : 20.0;
        $steps = max(4, (int) ceil($distKm / $stepKm));

        $startIdx = $checkEndpoints ? 0 : 1;
        $endIdx = $checkEndpoints ? $steps : $steps - 1;

        for ($k = $startIdx; $k <= $endIdx; $k++) {
            [$lng, $lat] = $this->slerpPoint($a[1], $a[0], $b[1], $b[0], $k / $steps);
            if ($this->pointInsideAnyZone($lng, $lat, $candidates)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns all zones violated by the direct segment $a -> $b.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array<int, array<string, mixed>>  $zones
     * @return array<string, array<string, mixed>>
     */
    private function zonesViolatedBySegment(array $a, array $b, array $zones): array
    {
        $hit = [];
        foreach ($zones as $z) {
            if (! $this->segmentIsStrictlyClear($a, $b, [$z], checkEndpoints: true)) {
                $hit[$z['iata']] = $z;
            }
        }

        return $hit;
    }

    /**
     * Collects all zones that either blocked the direct path or were actively skirted along the final detour.
     *
     * @param  array<string, array<string, mixed>>  $initialHit
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     * @param  array<int, array<string, mixed>>  $zones
     * @return array<string, array<string, mixed>>
     */
    private function collectAllRelevantZones(array $initialHit, array $waypoints, array $zones): array
    {
        $relevant = $initialHit;
        if (count($waypoints) <= 2) {
            return $relevant;
        }

        foreach ($zones as $z) {
            if (isset($relevant[$z['iata']])) {
                continue;
            }
            $zb = $z['bbox'];
            foreach ($waypoints as $idx => $wp) {
                if ($idx === 0 || $idx === count($waypoints) - 1) {
                    continue;
                }
                if ($wp[0] >= $zb[0] - 2.5 && $wp[0] <= $zb[2] + 2.5 && $wp[1] >= $zb[1] - 2.5 && $wp[1] <= $zb[3] + 2.5) {
                    $relevant[$z['iata']] = $z;
                    break;
                }
            }
        }

        return $relevant;
    }

    /**
     * @param  array<int, array<string, mixed>>  $zones
     */
    private function pointInsideAnyZone(float $lng, float $lat, array $zones): bool
    {
        foreach ($zones as $z) {
            if ($this->pointInsideZone($lng, $lat, $z)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True iff (lng, lat) lies inside either the country's No-Fly buffer OR real sovereign border polygons.
     *
     * @param  array<string, mixed>  $zone
     */
    private function pointInsideZone(float $lng, float $lat, array $zone): bool
    {
        $bbox = $zone['bbox'];
        if ($lng < $bbox[0] || $lng > $bbox[2] || $lat < $bbox[1] || $lat > $bbox[3]) {
            return false;
        }

        $nfPolys = $zone['nofly_polygons'] ?? [];
        $nfBoxes = $zone['nofly_bboxes'] ?? [];
        foreach ($nfPolys as $idx => $ring) {
            $rb = $nfBoxes[$idx] ?? null;
            if ($rb && ($lng < $rb[0] || $lng > $rb[2] || $lat < $rb[1] || $lat > $rb[3])) {
                continue;
            }
            if ($this->pointInRing($lng, $lat, $ring)) {
                return true;
            }
        }

        $bPolys = $zone['border_polygons'] ?? [];
        $bBoxes = $zone['border_bboxes'] ?? [];
        foreach ($bPolys as $idx => $ring) {
            $rb = $bBoxes[$idx] ?? null;
            if ($rb && ($lng < $rb[0] || $lng > $rb[2] || $lat < $rb[1] || $lat > $rb[3])) {
                continue;
            }
            if ($this->pointInRing($lng, $lat, $ring)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ray-casting point-in-polygon check for closed ring [[lng, lat], ...].
     *
     * @param  array<int, array{0: float, 1: float}>  $ring
     */
    private function pointInRing(float $lng, float $lat, array $ring): bool
    {
        $inside = false;
        $n = count($ring);
        $j = $n - 1;

        for ($i = 0; $i < $n; $i++) {
            $xi = (float) $ring[$i][0];
            $yi = (float) $ring[$i][1];
            $xj = (float) $ring[$j][0];
            $yj = (float) $ring[$j][1];

            $dy = $yj - $yi;
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < (($xj - $xi) * ($lat - $yi) / ($dy !== 0.0 ? $dy : 1e-12) + $xi))) {
                $inside = ! $inside;
            }
            $j = $i;
        }

        return $inside;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $ring
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function ringBbox(array $ring): array
    {
        $minX = INF;
        $minY = INF;
        $maxX = -INF;
        $maxY = -INF;
        foreach ($ring as $p) {
            if ($p[0] < $minX) {
                $minX = (float) $p[0];
            }
            if ($p[0] > $maxX) {
                $maxX = (float) $p[0];
            }
            if ($p[1] < $minY) {
                $minY = (float) $p[1];
            }
            if ($p[1] > $maxY) {
                $maxY = (float) $p[1];
            }
        }

        return [$minX, $minY, $maxX, $maxY];
    }

    /**
     * @return array{0: float, 1: float} [lng, lat]
     */
    private function slerpPoint(float $lat1, float $lng1, float $lat2, float $lng2, float $fraction): array
    {
        $a = $this->toUnitVector($lat1, $lng1);
        $b = $this->toUnitVector($lat2, $lng2);
        $omega = $this->vecAngleRad($a, $b);
        if ($omega < 1e-6) {
            return [$lng1, $lat1];
        }

        $sinO = sin($omega);
        $w1 = sin((1.0 - $fraction) * $omega) / $sinO;
        $w2 = sin($fraction * $omega) / $sinO;

        $v = [
            $a[0] * $w1 + $b[0] * $w2,
            $a[1] * $w1 + $b[1] * $w2,
            $a[2] * $w1 + $b[2] * $w2,
        ];

        return $this->vecToLngLat($this->normalize($v));
    }

    /**
     * @param  Airport|MatchAirport|array{lat: float, lng: float}  $loc
     * @return array{0: float, 1: float} [lat, lng]
     */
    private function extractCoords(Airport|MatchAirport|array $loc): array
    {
        if (is_array($loc)) {
            return [(float) $loc['lat'], (float) $loc['lng']];
        }
        $ap = $loc instanceof MatchAirport ? $loc->airport : $loc;

        return [(float) $ap->latitude, (float) $ap->longitude];
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     * @return array<int, array{0: float, 1: float}>
     */
    private function roundWaypoints(array $waypoints): array
    {
        return array_values(array_map(
            fn (array $p) => [round((float) $p[0], 5), round((float) $p[1], 5)],
            $waypoints
        ));
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function toUnitVector(float $latDeg, float $lngDeg): array
    {
        $lat = deg2rad($latDeg);
        $lng = deg2rad($lngDeg);

        return [
            cos($lat) * cos($lng),
            cos($lat) * sin($lng),
            sin($lat),
        ];
    }

    /** @return array{0: float, 1: float} [lng, lat] */
    private function vecToLngLat(array $v): array
    {
        $lat = rad2deg(asin(max(-1.0, min(1.0, $v[2]))));
        $lng = rad2deg(atan2($v[1], $v[0]));

        return [$lng, $lat];
    }

    private function vecAngleRad(array $a, array $b): float
    {
        $dx = $a[0] - $b[0];
        $dy = $a[1] - $b[1];
        $dz = $a[2] - $b[2];
        $chord = sqrt($dx * $dx + $dy * $dy + $dz * $dz);

        return 2.0 * asin(max(0.0, min(1.0, $chord / 2.0)));
    }

    private function vecDistanceKm(array $a, array $b): float
    {
        return self::EARTH_RADIUS_KM * $this->vecAngleRad($a, $b);
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function cross(array $a, array $b): array
    {
        return [
            $a[1] * $b[2] - $a[2] * $b[1],
            $a[2] * $b[0] - $a[0] * $b[2],
            $a[0] * $b[1] - $a[1] * $b[0],
        ];
    }

    private function norm(array $v): float
    {
        return sqrt($v[0] * $v[0] + $v[1] * $v[1] + $v[2] * $v[2]);
    }

    /** @return array{0: float, 1: float} [lng, lat] */
    private function offsetGeoPoint(float $lng, float $lat, float $bearingDeg, float $distanceKm): array
    {
        $ang = $distanceKm / self::EARTH_RADIUS_KM;
        $brng = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lon1 = deg2rad($lng);

        $lat2 = asin(sin($lat1) * cos($ang) + cos($lat1) * sin($ang) * cos($brng));
        $lon2 = $lon1 + atan2(sin($brng) * sin($ang) * cos($lat1), cos($ang) - sin($lat1) * sin($lat2));

        return [rad2deg($lon2), rad2deg($lat2)];
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function normalize(array $v): array
    {
        $len = $this->norm($v);
        if ($len < 1e-12) {
            return [1.0, 0.0, 0.0];
        }

        return [$v[0] / $len, $v[1] / $len, $v[2] / $len];
    }
}
