<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Models\Airplane;
use App\Models\DiversionAirport;
use SplPriorityQueue;

class RunwayGeometryService
{
    private const EARTH_RADIUS_M = 6371000.0;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $cache = null;

    /** @var array<string, array{nodes: array<string, array<string, mixed>>, adj: array<string, array<int, array{to: string, length_m: float, max_speed_kts: float}>>}> */
    private static array $graphCache = [];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $path = database_path('data/airport_runways.json');
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        self::$cache = is_array($decoded) ? $decoded : [];

        return self::$cache;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forIata(string $iata): ?array
    {
        return $this->all()[strtoupper($iata)] ?? null;
    }

    /**
     * Selects the active operational runway and direction end aligned into the headwind.
     * Supports multi-runway hubs, minimum physical runway length requirement, and reciprocal ends.
     *
     * @param  array<string, mixed>  $metar
     * @return array<string, mixed>
     */
    public function selectActiveRunway(string $iata, array $metar = [], ?int $minLengthM = null): array
    {
        $code = strtoupper($iata);
        $spec = $this->forIata($code);

        $windDir = (float) ($metar['wind_dir_deg'] ?? 270.0);
        $windKts = max(0.0, (float) ($metar['wind_kts'] ?? 6.0));
        $availableRunwayLevel = isset($metar['runway_level']) ? (int) $metar['runway_level'] : 4;

        if (! $spec) {
            return [
                'iata' => $code,
                'icao' => $code,
                'elevation_ft' => 0,
                'runway_pair_id' => '09/27',
                'runway_id' => '27',
                'reciprocal_id' => '09',
                'heading_deg' => 270.0,
                'length_m' => 3600,
                'width_m' => 45,
                'is_primary' => true,
                'is_reversed' => false,
                'threshold_start' => [0.0, 0.0],
                'threshold_end' => [0.0, 0.0],
                'hold_short_node' => 'hs_r1_a',
                'threshold_node' => 'r1_thr_a',
                'opposite_hold_short_node' => 'hs_r1_b',
                'rapid_exits' => [],
                'headwind_kts' => round($windKts * cos(deg2rad($windDir - 270.0)), 1),
                'crosswind_kts' => round(abs($windKts * sin(deg2rad($windDir - 270.0))), 1),
                'is_diversion' => false,
            ];
        }

        $runways = $spec['runways'] ?? [];
        if (empty($runways)) {
            $runways = [[
                'id' => ($spec['runway_id'] ?? '09').'/'.($spec['reciprocal_id'] ?? '27'),
                'end_a' => $spec['runway_id'] ?? '09',
                'end_b' => $spec['reciprocal_id'] ?? '27',
                'heading_a' => (float) ($spec['heading_deg'] ?? 90),
                'heading_b' => fmod((float) ($spec['heading_deg'] ?? 90) + 180.0, 360.0),
                'length_m' => (int) ($spec['length_m'] ?? 3600),
                'width_m' => (int) ($spec['width_m'] ?? 45),
                'is_primary' => true,
                'min_runway_module_level' => 1,
                'threshold_a' => $spec['threshold_start'] ?? ($spec['center'] ?? [0.0, 0.0]),
                'threshold_b' => $spec['threshold_end'] ?? ($spec['center'] ?? [0.0, 0.0]),
                'rapid_exits' => [],
            ]];
        }

        // Filter runways unlocked by module level (always retain primary)
        $eligible = [];
        foreach ($runways as $idx => $rwy) {
            $reqLevel = (int) ($rwy['min_runway_module_level'] ?? 1);
            if ($reqLevel <= $availableRunwayLevel || ! empty($rwy['is_primary'])) {
                $eligible[] = ['index' => $idx + 1, 'rwy' => $rwy];
            }
        }
        if (empty($eligible)) {
            $eligible = [['index' => 1, 'rwy' => $runways[0]]];
        }

        // If minLengthM is required, prefer runways meeting physical length
        if ($minLengthM !== null && $minLengthM > 0) {
            $longEnough = array_values(array_filter(
                $eligible,
                static fn (array $item): bool => (int) ($item['rwy']['length_m'] ?? 0) >= $minLengthM
            ));
            if (! empty($longEnough)) {
                $eligible = $longEnough;
            } else {
                // Fall back to longest available runway
                usort($eligible, static fn (array $a, array $b): int => ((int) ($b['rwy']['length_m'] ?? 0)) <=> ((int) ($a['rwy']['length_m'] ?? 0)));
                $eligible = [$eligible[0]];
            }
        }

        $best = null;
        $bestScore = -INF;

        foreach ($eligible as $entry) {
            $rIdx = $entry['index'];
            $rwy = $entry['rwy'];
            $isPrimary = ! empty($rwy['is_primary']);
            $lengthM = (int) ($rwy['length_m'] ?? 3600);

            foreach ([false, true] as $reversed) {
                $endId = (string) ($reversed ? ($rwy['end_b'] ?? '27') : ($rwy['end_a'] ?? '09'));
                $recipId = (string) ($reversed ? ($rwy['end_a'] ?? '09') : ($rwy['end_b'] ?? '27'));
                $headingDeg = (float) ($reversed ? ($rwy['heading_b'] ?? 270) : ($rwy['heading_a'] ?? 90));
                $thrStart = $reversed ? ($rwy['threshold_b'] ?? [0.0, 0.0]) : ($rwy['threshold_a'] ?? [0.0, 0.0]);
                $thrEnd = $reversed ? ($rwy['threshold_a'] ?? [0.0, 0.0]) : ($rwy['threshold_b'] ?? [0.0, 0.0]);

                $alpha = deg2rad($windDir - $headingDeg);
                $headwind = $windKts * cos($alpha);
                $crosswind = abs($windKts * sin($alpha));

                // Score: maximize headwind, minimize crosswind, slight preference for primary runway & end_a on calm wind
                $score = ($headwind * 2.2) - ($crosswind * 0.65) + ($isPrimary ? 1.5 : 0.0) + ($reversed ? 0.0 : 0.25) + ($lengthM / 25000.0);

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $activeEnd = $reversed ? 'b' : 'a';
                    $orientedExits = [];
                    foreach ($rwy['rapid_exits'] ?? [] as $re) {
                        $forEnd = isset($re['for_end']) ? strtolower(trim((string) $re['for_end'])) : null;
                        if ($forEnd !== null && $forEnd !== '' && $forEnd !== $activeEnd) {
                            continue;
                        }
                        $fracA = (float) ($re['frac_from_a'] ?? 0.65);
                        $frac = $reversed ? max(0.05, min(0.95, 1.0 - $fracA)) : max(0.05, min(0.95, $fracA));
                        $orientedExits[] = [
                            'id' => (string) ($re['id'] ?? 'RE1'),
                            'frac' => round($frac, 4),
                            'for_end' => $forEnd ?: $activeEnd,
                            'coords' => $re['coords'] ?? $thrEnd,
                            'taxi_node' => (string) ($re['taxi_node'] ?? ($reversed ? "hs_r{$rIdx}_a" : "hs_r{$rIdx}_b")),
                        ];
                    }
                    usort($orientedExits, static fn (array $x, array $y): int => $x['frac'] <=> $y['frac']);

                    $best = [
                        'iata' => $code,
                        'icao' => (string) ($spec['icao'] ?? $code),
                        'elevation_ft' => (int) ($spec['elevation_ft'] ?? 0),
                        'runway_pair_id' => (string) ($rwy['id'] ?? "{$endId}/{$recipId}"),
                        'runway_id' => $endId,
                        'reciprocal_id' => $recipId,
                        'heading_deg' => $headingDeg,
                        'length_m' => $lengthM,
                        'width_m' => (int) ($rwy['width_m'] ?? 45),
                        'is_primary' => $isPrimary,
                        'is_reversed' => $reversed,
                        'threshold_start' => [(float) $thrStart[0], (float) $thrStart[1]],
                        'threshold_end' => [(float) $thrEnd[0], (float) $thrEnd[1]],
                        'hold_short_node' => $reversed ? "hs_r{$rIdx}_b" : "hs_r{$rIdx}_a",
                        'threshold_node' => $reversed ? "r{$rIdx}_thr_b" : "r{$rIdx}_thr_a",
                        'opposite_hold_short_node' => $reversed ? "hs_r{$rIdx}_a" : "hs_r{$rIdx}_b",
                        'rapid_exits' => $orientedExits,
                        'headwind_kts' => round($headwind, 1),
                        'crosswind_kts' => round($crosswind, 1),
                        'is_diversion' => false,
                    ];
                }
            }
        }

        return $best;
    }

    /**
     * Dijkstra shortest path along airport taxi_nodes / taxi_edges graph.
     *
     * @return array{
     *     found: bool,
     *     nodes: array<int, string>,
     *     coords: array<int, array{0: float, 1: float}>,
     *     total_m: float,
     *     avg_speed_kts: float,
     *     edge_speeds_kts: array<int, float>
     * }
     */
    public function findTaxiPath(string $iata, string $fromNodeId, string $toNodeId): array
    {
        $code = strtoupper($iata);
        $graph = $this->graphForIata($code);
        $nodes = $graph['nodes'];
        $adj = $graph['adj'];

        if (! isset($nodes[$fromNodeId]) || ! isset($nodes[$toNodeId])) {
            $coords = [];
            if (isset($nodes[$fromNodeId]['coords'])) {
                $coords[] = [(float) $nodes[$fromNodeId]['coords'][0], (float) $nodes[$fromNodeId]['coords'][1]];
            }
            if (isset($nodes[$toNodeId]['coords']) && $fromNodeId !== $toNodeId) {
                $coords[] = [(float) $nodes[$toNodeId]['coords'][0], (float) $nodes[$toNodeId]['coords'][1]];
            }
            $totalM = count($coords) >= 2
                ? $this->haversineM($coords[0][1], $coords[0][0], $coords[1][1], $coords[1][0])
                : 0.0;

            return [
                'found' => false,
                'nodes' => array_values(array_filter([$fromNodeId, $toNodeId])),
                'coords' => $coords,
                'total_m' => round($totalM, 1),
                'avg_speed_kts' => 16.0,
                'edge_speeds_kts' => count($coords) >= 2 ? [16.0] : [],
            ];
        }

        if ($fromNodeId === $toNodeId) {
            $c = $nodes[$fromNodeId]['coords'];

            return [
                'found' => true,
                'nodes' => [$fromNodeId],
                'coords' => [[(float) $c[0], (float) $c[1]]],
                'total_m' => 0.0,
                'avg_speed_kts' => 16.0,
                'edge_speeds_kts' => [],
            ];
        }

        $dist = [$fromNodeId => 0.0];
        $prev = [];
        $prevEdge = [];
        $visited = [];

        $pq = new SplPriorityQueue;
        $pq->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $pq->insert($fromNodeId, 0.0);

        while (! $pq->isEmpty()) {
            $u = (string) $pq->extract();
            if (isset($visited[$u])) {
                continue;
            }
            $visited[$u] = true;

            if ($u === $toNodeId) {
                break;
            }

            foreach ($adj[$u] ?? [] as $edge) {
                $v = $edge['to'];
                if (isset($visited[$v])) {
                    continue;
                }
                $alt = $dist[$u] + $edge['length_m'];
                if (! isset($dist[$v]) || $alt < $dist[$v]) {
                    $dist[$v] = $alt;
                    $prev[$v] = $u;
                    $prevEdge[$v] = $edge;
                    $pq->insert($v, -$alt);
                }
            }
        }

        if (! isset($dist[$toNodeId])) {
            $a = $nodes[$fromNodeId]['coords'];
            $b = $nodes[$toNodeId]['coords'];
            $fallbackM = $this->haversineM((float) $a[1], (float) $a[0], (float) $b[1], (float) $b[0]);

            return [
                'found' => false,
                'nodes' => [$fromNodeId, $toNodeId],
                'coords' => [[(float) $a[0], (float) $a[1]], [(float) $b[0], (float) $b[1]]],
                'total_m' => round($fallbackM, 1),
                'avg_speed_kts' => 16.0,
                'edge_speeds_kts' => [16.0],
            ];
        }

        $nodePath = [];
        $edgeSpeeds = [];
        $weightedSpeedSum = 0.0;
        $totalM = 0.0;
        $cur = $toNodeId;

        while (true) {
            $nodePath[] = $cur;
            if ($cur === $fromNodeId) {
                break;
            }
            $edge = $prevEdge[$cur];
            $edgeSpeeds[] = (float) $edge['max_speed_kts'];
            $weightedSpeedSum += ((float) $edge['length_m']) * ((float) $edge['max_speed_kts']);
            $totalM += (float) $edge['length_m'];
            $cur = $prev[$cur];
        }

        $nodePath = array_reverse($nodePath);
        $edgeSpeeds = array_reverse($edgeSpeeds);
        $coords = array_map(
            static fn (string $id): array => [(float) $nodes[$id]['coords'][0], (float) $nodes[$id]['coords'][1]],
            $nodePath
        );

        $avgSpeed = $totalM > 1.0 ? ($weightedSpeedSum / $totalM) : 16.0;

        return [
            'found' => true,
            'nodes' => $nodePath,
            'coords' => $coords,
            'total_m' => round($totalM, 1),
            'avg_speed_kts' => round($avgSpeed, 1),
            'edge_speeds_kts' => $edgeSpeeds,
        ];
    }

    /**
     * Assigns an available typed gate: P01..P12 for PASSENGER or C01..C04 for CARGO without stacking!
     *
     * @param  array<int, string>  $occupiedGateCodes
     * @return array{
     *     gate_code: string,
     *     type: string,
     *     coords: array{0: float, 1: float},
     *     pushback_node: string,
     *     pushback_coords: array{0: float, 1: float},
     *     gate_node: string,
     *     heading_deg: float,
     *     gate_index: int
     * }
     */
    public function pickAvailableGate(string $iata, FlightModeEnum $mode, array $occupiedGateCodes = []): array
    {
        $code = strtoupper($iata);
        $spec = $this->forIata($code);
        $gates = $spec['gates'] ?? [];
        $wantedType = $mode === FlightModeEnum::CARGO ? 'cargo' : 'pax';

        $occupiedSet = [];
        foreach ($occupiedGateCodes as $gc) {
            $occupiedSet[strtoupper((string) $gc)] = true;
        }

        $typed = [];
        foreach ($gates as $idx => $g) {
            $gType = strtolower((string) ($g['type'] ?? (str_starts_with(strtoupper((string) ($g['gate_code'] ?? '')), 'C') ? 'cargo' : 'pax')));
            if ($gType === $wantedType) {
                $typed[] = ['idx' => $idx, 'gate' => $g];
            }
        }

        if (empty($typed) && ! empty($gates)) {
            foreach ($gates as $idx => $g) {
                $typed[] = ['idx' => $idx, 'gate' => $g];
            }
        }

        if (empty($typed)) {
            $center = $spec['center'] ?? [0.0, 0.0];
            $fallbackCode = $wantedType === 'cargo' ? 'C01' : 'P01';

            return [
                'gate_code' => $fallbackCode,
                'type' => $wantedType,
                'coords' => [(float) $center[0], (float) $center[1]],
                'pushback_node' => 'pb_'.$fallbackCode,
                'pushback_coords' => [(float) $center[0], (float) $center[1]],
                'gate_node' => 'gate_'.$fallbackCode,
                'heading_deg' => (float) ($spec['heading_deg'] ?? 90.0),
                'gate_index' => 0,
            ];
        }

        $chosen = null;
        foreach ($typed as $item) {
            $gc = strtoupper((string) ($item['gate']['gate_code'] ?? ''));
            if ($gc !== '' && ! isset($occupiedSet[$gc])) {
                $chosen = $item;
                break;
            }
        }

        // If every gate of this type is occupied, rotate cleanly rather than always stacking on gate 0
        if ($chosen === null) {
            $chosen = $typed[count($occupiedSet) % count($typed)];
        }

        $gate = $chosen['gate'];
        $gateCode = (string) ($gate['gate_code'] ?? ($wantedType === 'cargo' ? 'C01' : 'P01'));
        $pbNode = (string) ($gate['pushback_node'] ?? ('pb_'.$gateCode));
        $gateNode = (string) ($gate['gate_node'] ?? ('gate_'.$gateCode));
        $coords = [(float) ($gate['coords'][0] ?? 0.0), (float) ($gate['coords'][1] ?? 0.0)];

        $graph = $this->graphForIata($code);
        $pbCoords = isset($graph['nodes'][$pbNode]['coords'])
            ? [(float) $graph['nodes'][$pbNode]['coords'][0], (float) $graph['nodes'][$pbNode]['coords'][1]]
            : $this->offsetCoordsM($coords[0], $coords[1], fmod((float) ($gate['heading_deg'] ?? 0.0) + 180.0, 360.0), 110.0);

        return [
            'gate_code' => $gateCode,
            'type' => $wantedType,
            'coords' => $coords,
            'pushback_node' => $pbNode,
            'pushback_coords' => $pbCoords,
            'gate_node' => $gateNode,
            'heading_deg' => (float) ($gate['heading_deg'] ?? 0.0),
            'gate_index' => (int) $chosen['idx'],
        ];
    }

    /**
     * Builds a normalized active runway + diversion ramp spec for any of the 77 DiversionAirports.
     *
     * @param  array<string, mixed>|null  $metar
     * @return array<string, mixed>
     */
    public function buildDiversionRunwaySpec(DiversionAirport $airport, ?array $metar = null): array
    {
        $headingA = (float) ($airport->runway_heading_deg ?: 90.0);
        $headingB = fmod($headingA + 180.0, 360.0);
        $lengthM = max(1200, (int) ($airport->runway_length_m ?: 3000));
        $widthM = max(30, (int) ($airport->runway_width_m ?: 45));

        $thrA = is_array($airport->threshold_start_json) && count($airport->threshold_start_json) >= 2
            ? [(float) $airport->threshold_start_json[0], (float) $airport->threshold_start_json[1]]
            : $this->offsetCoordsM((float) $airport->longitude, (float) $airport->latitude, $headingB, $lengthM / 2.0);

        $thrB = is_array($airport->threshold_end_json) && count($airport->threshold_end_json) >= 2
            ? [(float) $airport->threshold_end_json[0], (float) $airport->threshold_end_json[1]]
            : $this->offsetCoordsM((float) $airport->longitude, (float) $airport->latitude, $headingA, $lengthM / 2.0);

        $windDir = (float) ($metar['wind_dir_deg'] ?? $headingA);
        $windKts = max(0.0, (float) ($metar['wind_kts'] ?? 6.0));

        $hwA = $windKts * cos(deg2rad($windDir - $headingA));
        $hwB = $windKts * cos(deg2rad($windDir - $headingB));
        $reversed = $hwB > $hwA + 1.0;

        $activeHeading = $reversed ? $headingB : $headingA;
        $thrStart = $reversed ? $thrB : $thrA;
        $thrEnd = $reversed ? $thrA : $thrB;
        $runwayId = (string) ($reversed ? ($airport->reciprocal_id ?: '27') : ($airport->runway_id ?: '09'));
        $recipId = (string) ($reversed ? ($airport->runway_id ?: '09') : ($airport->reciprocal_id ?: '27'));
        $headwind = $reversed ? $hwB : $hwA;
        $crosswind = abs($windKts * sin(deg2rad($windDir - $activeHeading)));

        // Synthesize a clean rapid exit & remote diversion stand 220m perpendicular off the runway
        $sideHeading = fmod($activeHeading + 90.0, 360.0);
        $midExit = [
            $thrStart[0] + ($thrEnd[0] - $thrStart[0]) * 0.72,
            $thrStart[1] + ($thrEnd[1] - $thrStart[1]) * 0.72,
        ];
        $apronEntry = $this->offsetCoordsM($midExit[0], $midExit[1], $sideHeading, 150.0);
        $standCoords = $this->offsetCoordsM($apronEntry[0], $apronEntry[1], fmod($activeHeading + 180.0, 360.0), 160.0);

        return [
            'iata' => strtoupper((string) $airport->iata_code),
            'icao' => strtoupper((string) $airport->icao_code),
            'elevation_ft' => (int) ($airport->elevation_ft ?? 0),
            'runway_pair_id' => "{$airport->runway_id}/{$airport->reciprocal_id}",
            'runway_id' => $runwayId,
            'reciprocal_id' => $recipId,
            'heading_deg' => $activeHeading,
            'length_m' => $lengthM,
            'width_m' => $widthM,
            'is_primary' => true,
            'is_reversed' => $reversed,
            'threshold_start' => $thrStart,
            'threshold_end' => $thrEnd,
            'hold_short_node' => 'div_hs',
            'threshold_node' => 'div_thr',
            'opposite_hold_short_node' => 'div_hs_opp',
            'rapid_exits' => [
                [
                    'id' => 'DIV_RE1',
                    'frac' => 0.72,
                    'coords' => $midExit,
                    'taxi_node' => 'div_apron',
                    'apron_coords' => $apronEntry,
                ],
            ],
            'stand_coords' => $standCoords,
            'apron_coords' => $apronEntry,
            'headwind_kts' => round($headwind, 1),
            'crosswind_kts' => round($crosswind, 1),
            'is_diversion' => true,
            'diversion_airport_id' => $airport->id,
        ];
    }

    /**
     * Real-world semicircular RVSM & above-RVSM cruise altitude assignment.
     * Removes artificial FL410 cap:
     * - Unpressurized props (Cessna 208 9500 ft, DC-3 10000 ft) stay at realistic low altitudes.
     * - Business jets reach FL450 (45,000 ft).
     * - Concorde reaches FL550-FL600 (60,000 ft).
     * - Short hops cap cruise altitude physically to distance.
     */
    public function assignCruiseAltitude(Airplane $plane, float $bearingDeg, float $distanceKm, int $slotSeed = 0): int
    {
        $bearing = fmod(fmod($bearingDeg, 360.0) + 360.0, 360.0);
        $eastbound = $bearing < 180.0;
        $maxAlt = max(7500, (int) ($plane->cruise_altitude_ft ?: 36000));

        // Unpressurized / low-altitude aircraft (Cessna 208 Caravan 9500 ft, DC-3 10000 ft)
        if ($maxAlt <= 12500) {
            if ($distanceKm < 160.0) {
                return min($maxAlt, $eastbound ? 5500 : 6500);
            }

            return $maxAlt <= 9500
                ? ($eastbound ? 9500 : 8500)
                : min($maxAlt, $eastbound ? 9500 : 10000);
        }

        // Physical climb+descent feasibility cap for short routes (~180 ft per nm total distance)
        $distNm = max(30.0, $distanceKm * GeoCalculator::KM_TO_NM);
        $distanceCeilingFt = (int) round($distNm * 185.0);
        $effectiveMaxFt = min($maxAlt, max(10000, $distanceCeilingFt));

        // Supersonic cruise-climb band (Concorde: FL510..FL600)
        if ($maxAlt >= 52000 && $distanceKm >= 1800.0) {
            $superLevels = $eastbound
                ? [60000, 57000, 53000]
                : [59000, 55000, 51000];
            $validSuper = array_values(array_filter($superLevels, static fn (int $fl): bool => $fl <= $effectiveMaxFt));
            if (! empty($validSuper)) {
                return $validSuper[abs($slotSeed) % count($validSuper)];
            }
        }

        // Full ICAO semicircular table (RVSM FL290-FL410 + non-RVSM above FL410: East FL450/490, West FL430/470)
        $levels = $eastbound
            ? [11000, 13000, 15000, 17000, 19000, 21000, 23000, 25000, 27000, 29000, 31000, 33000, 35000, 37000, 39000, 41000, 45000, 49000, 53000, 57000, 60000]
            : [10000, 12000, 14000, 16000, 18000, 20000, 22000, 24000, 26000, 28000, 30000, 32000, 34000, 36000, 38000, 40000, 43000, 47000, 51000, 55000, 59000];

        $valid = array_values(array_filter($levels, static fn (int $fl): bool => $fl <= $effectiveMaxFt));
        if (empty($valid)) {
            return $effectiveMaxFt;
        }

        // Prefer the top optimal cruise flight levels (highest first for slotSeed=0, stepping down for traffic separation)
        $topBand = array_reverse(array_slice($valid, -3));
        if ($distanceKm >= 4500.0 && count($topBand) > 2) {
            $topBand = array_slice($topBand, 0, 2);
        }

        return $topBand[abs($slotSeed) % count($topBand)];
    }

    /**
     * Backward-compatible RVSM cruise altitude helper (updated without FL410 cap).
     */
    public function assignRvsmCruiseAltitude(float $bearingDeg, int $aircraftMaxAltFt, int $slotSeed = 0): int
    {
        $bearing = fmod(fmod($bearingDeg, 360.0) + 360.0, 360.0);
        $eastbound = $bearing < 180.0;
        $maxFl = max(9500, min(60000, $aircraftMaxAltFt));

        if ($maxFl <= 12500) {
            return $maxFl;
        }

        $levels = $eastbound
            ? [19000, 21000, 23000, 25000, 29000, 31000, 33000, 35000, 37000, 39000, 41000, 45000, 49000, 53000, 57000, 60000]
            : [20000, 22000, 24000, 26000, 30000, 32000, 34000, 36000, 38000, 40000, 43000, 47000, 51000, 55000, 59000];

        $valid = array_values(array_filter($levels, static fn (int $alt): bool => $alt <= $maxFl));
        if (empty($valid)) {
            return $maxFl;
        }

        $topBand = array_reverse(array_slice($valid, -4));

        return $topBand[abs($slotSeed) % count($topBand)];
    }

    /**
     * Generates a realistic 4-digit octal ATC transponder squawk code (avoiding 7500/7600/7700 emergency codes).
     */
    public function generateSquawk(): string
    {
        $d1 = random_int(1, 6);
        $d2 = random_int(0, 7);
        $d3 = random_int(0, 7);
        $d4 = random_int(0, 7);

        return "{$d1}{$d2}{$d3}{$d4}";
    }

    public function gateCode(string $iata, int $gateIndex): string
    {
        $rwy = $this->forIata($iata);
        $gates = $rwy['gates'] ?? [];
        if (empty($gates)) {
            return 'P01';
        }

        return (string) ($gates[abs($gateIndex) % count($gates)]['gate_code'] ?? 'P01');
    }

    /**
     * @return array{nodes: array<string, array<string, mixed>>, adj: array<string, array<int, array{to: string, length_m: float, max_speed_kts: float}>>}
     */
    private function graphForIata(string $iata): array
    {
        if (isset(self::$graphCache[$iata])) {
            return self::$graphCache[$iata];
        }

        $spec = $this->forIata($iata);
        $nodes = [];
        $adj = [];

        foreach ($spec['taxi_nodes'] ?? [] as $n) {
            if (! isset($n['id'], $n['coords'])) {
                continue;
            }
            $id = (string) $n['id'];
            $nodes[$id] = $n;
            $adj[$id] = [];
        }

        foreach ($spec['taxi_edges'] ?? [] as $e) {
            $u = (string) ($e['from'] ?? '');
            $v = (string) ($e['to'] ?? '');
            if ($u === '' || $v === '' || ! isset($nodes[$u], $nodes[$v])) {
                continue;
            }
            $lenM = (float) ($e['length_m'] ?? 0.0);
            if ($lenM <= 0.0) {
                $lenM = $this->haversineM(
                    (float) $nodes[$u]['coords'][1],
                    (float) $nodes[$u]['coords'][0],
                    (float) $nodes[$v]['coords'][1],
                    (float) $nodes[$v]['coords'][0]
                );
            }
            $spd = max(5.0, (float) ($e['max_speed_kts'] ?? 18.0));

            $adj[$u][] = ['to' => $v, 'length_m' => $lenM, 'max_speed_kts' => $spd];
            $adj[$v][] = ['to' => $u, 'length_m' => $lenM, 'max_speed_kts' => $spd];
        }

        self::$graphCache[$iata] = ['nodes' => $nodes, 'adj' => $adj];

        return self::$graphCache[$iata];
    }

    /**
     * @return array{0: float, 1: float} [lng, lat]
     */
    private function offsetCoordsM(float $lng, float $lat, float $bearingDeg, float $distanceM): array
    {
        $angDist = $distanceM / self::EARTH_RADIUS_M;
        $brng = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lon1 = deg2rad($lng);

        $lat2 = asin(sin($lat1) * cos($angDist) + cos($lat1) * sin($angDist) * cos($brng));
        $lon2 = $lon1 + atan2(sin($brng) * sin($angDist) * cos($lat1), cos($angDist) - sin($lat1) * sin($lat2));

        return [round(rad2deg($lon2), 6), round(rad2deg($lat2), 6)];
    }

    private function haversineM(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dLat = $p2 - $p1;
        $dLon = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2.0) ** 2 + cos($p1) * cos($p2) * (sin($dLon / 2.0) ** 2);

        return self::EARTH_RADIUS_M * 2.0 * atan2(sqrt($h), sqrt(max(0.0, 1.0 - $h)));
    }
}
