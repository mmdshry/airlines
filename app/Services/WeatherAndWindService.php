<?php

namespace App\Services;

use App\Enums\SeasonEnum;
use App\Models\Airport;
use App\Models\DiversionAirport;
use App\Models\GameMatch;
use App\Models\MatchWeatherState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WeatherAndWindService
{
    /** @var array<string, MatchWeatherState> */
    private static array $stateCache = [];

    /** @var array<int, Collection<int, DiversionAirport>> */
    private static array $diversionAirportsByApp = [];

    private static ?int $hooksRegisteredAppId = null;

    /** @var array<int, array{name: string, lat: float, lng: float, dLat: float, dLng: float}> */
    private const STORM_CORRIDORS = [
        ['name' => 'سلول طوفانی آتلانتیک شمالی', 'lat' => 48.5, 'lng' => -32.0, 'dLat' => 0.12, 'dLng' => 0.45],
        ['name' => 'جبهه همرفتی مدیترانه شرقی', 'lat' => 35.2, 'lng' => 26.5, 'dLat' => 0.08, 'dLng' => 0.35],
        ['name' => 'توده تندری خلیج فارس و زاگرس', 'lat' => 28.4, 'lng' => 50.8, 'dLat' => -0.05, 'dLng' => 0.30],
        ['name' => 'سیستم موسمی اقیانوس هند', 'lat' => 16.5, 'lng' => 72.0, 'dLat' => 0.15, 'dLng' => 0.25],
        ['name' => 'توفان دریای چین جنوبی', 'lat' => 19.8, 'lng' => 115.5, 'dLat' => 0.14, 'dLng' => 0.32],
        ['name' => 'جبهه سرد اروپای مرکزی', 'lat' => 49.5, 'lng' => 12.0, 'dLat' => -0.06, 'dLng' => 0.42],
        ['name' => 'توده همرفتی شرق آمریکای شمالی', 'lat' => 38.0, 'lng' => -78.5, 'dLat' => 0.10, 'dLng' => 0.40],
        ['name' => 'طوفان اقیانوس آرام شمالی', 'lat' => 36.5, 'lng' => 154.0, 'dLat' => 0.12, 'dLng' => 0.48],
        ['name' => 'جبهه همرفتی آمریکای جنوبی', 'lat' => -18.5, 'lng' => -48.0, 'dLat' => -0.10, 'dLng' => 0.28],
        ['name' => 'طوفان دریای تاسمان', 'lat' => -31.0, 'lng' => 157.5, 'dLat' => -0.08, 'dLng' => 0.38],
    ];

    public function __construct(
        private readonly RunwayGeometryService $runways,
        private readonly GeoCalculator $geo,
    ) {
        $this->ensureModelHooks();
    }

    /**
     * Clears static per-request/per-tick weather state memoization cleanly (call on match reset/tests).
     */
    public static function clearCache(?int $matchId = null): void
    {
        if ($matchId === null) {
            self::$stateCache = [];
            self::$diversionAirportsByApp = [];

            return;
        }

        $needle = ":{$matchId}:";
        foreach (array_keys(self::$stateCache) as $k) {
            if (str_contains($k, $needle)) {
                unset(self::$stateCache[$k]);
            }
        }
    }

    private function ensureModelHooks(): void
    {
        $appId = spl_object_id(app());
        if (self::$hooksRegisteredAppId === $appId) {
            return;
        }

        // Fresh Laravel application container (e.g. new test case or worker boot) -> flush stale caches!
        self::$stateCache = [];
        self::$diversionAirportsByApp = [];
        self::$hooksRegisteredAppId = $appId;

        MatchWeatherState::saved(static function (MatchWeatherState $m): void {
            self::clearCache((int) $m->game_match_id);
        });
        MatchWeatherState::deleted(static function (MatchWeatherState $m): void {
            self::clearCache((int) $m->game_match_id);
        });
        GameMatch::created(static function (GameMatch $m): void {
            self::clearCache((int) $m->id);
        });
    }

    private function cacheKey(GameMatch $match): string
    {
        $appId = spl_object_id(app());
        $gameMin = (int) ($match->game_clock_minutes ?? 0);

        return "{$appId}:{$match->id}:{$gameMin}";
    }

    private function resolveWeatherState(GameMatch $match): ?MatchWeatherState
    {
        $this->ensureModelHooks();

        if ($match->relationLoaded('weatherState') && $match->weatherState instanceof MatchWeatherState) {
            $loaded = $match->weatherState;
            self::$stateCache[$this->cacheKey($match)] = $loaded;

            return $loaded;
        }

        $key = $this->cacheKey($match);
        if (isset(self::$stateCache[$key])) {
            return self::$stateCache[$key];
        }

        $state = $match->weatherState()->first();
        if ($state !== null) {
            self::$stateCache[$key] = $state;
            $match->setRelation('weatherState', $state);
        }

        return $state;
    }

    /**
     * @return Collection<int, DiversionAirport>
     */
    private function cachedDiversionAirports(): Collection
    {
        $this->ensureModelHooks();
        $appId = spl_object_id(app());
        if (! isset(self::$diversionAirportsByApp[$appId])) {
            self::$diversionAirportsByApp[$appId] = DiversionAirport::all();
        }

        return self::$diversionAirportsByApp[$appId];
    }

    /**
     * Ensures MatchWeatherState exists and deterministically ticks METARs for all 20 hubs
     * + 77 DiversionAirports (refreshed every 120 game minutes), upper-air Jetstream parameters,
     * and en-route convective storm cells.
     */
    public function ensureAndTickWeather(GameMatch $match, float $gameHoursDelta = 0.0): MatchWeatherState
    {
        $this->ensureModelHooks();

        $state = $this->resolveWeatherState($match) ?? MatchWeatherState::firstOrCreate(
            ['game_match_id' => $match->id],
            [
                'hub_metars_json' => [],
                'diversion_metars_json' => [],
                'enroute_storms_json' => [],
                'jetstream_json' => [],
                'last_updated_at' => now(),
            ]
        );

        $gameMin = (int) ($match->game_clock_minutes ?? 0);
        $season = $match->current_season ?? SeasonEnum::SPRING;
        $hubMetars = is_array($state->hub_metars_json) ? $state->hub_metars_json : [];
        $divMetars = is_array($state->diversion_metars_json) ? $state->diversion_metars_json : [];
        $jetstream = is_array($state->jetstream_json) ? $state->jetstream_json : [];
        $storms = is_array($state->enroute_storms_json) ? $state->enroute_storms_json : [];

        $bucket = (int) floor($gameMin / 30); // Smooth deterministic hub weather shift every 30 game minutes
        $divBucket = (int) floor($gameMin / 120); // Refresh 77 diversion METARs every 120 game minutes
        $needsFullInit = empty($hubMetars) || empty($divMetars) || empty($jetstream);
        $lastBucket = (int) ($jetstream['bucket'] ?? -1);
        $lastDivBucket = (int) ($jetstream['div_bucket'] ?? -1);
        $shouldRefreshHubMetars = $needsFullInit || ($bucket !== $lastBucket);
        $shouldRefreshDivMetars = empty($divMetars) || ($divBucket !== $lastDivBucket);

        $hubMetarsDirty = false;
        $divMetarsDirty = false;
        $jetstreamDirty = false;

        // 1. Update upper-air Jetstream state
        if ($needsFullInit || $shouldRefreshHubMetars || $shouldRefreshDivMetars) {
            $jetstream = $this->computeJetstreamState($match->id, $season, $gameMin, $bucket);
            $jetstream['div_bucket'] = $shouldRefreshDivMetars ? $divBucket : $lastDivBucket;
            $jetstreamDirty = true;
        }

        // 2. Load match hub airports (including active storm flags & runway_level)
        $matchAirports = $match->matchAirports()->with('airport')->get();
        $runwayUpdates = [];

        foreach ($matchAirports as $ma) {
            $ap = $ma->airport;
            if (! $ap) {
                continue;
            }
            $iata = strtoupper((string) $ap->iata_code);
            $forcedStorm = $ma->isUnderStorm();
            $existing = $hubMetars[$iata] ?? null;

            if ($shouldRefreshHubMetars || $existing === null || (bool) ($existing['is_storm'] ?? false) !== $forcedStorm) {
                $metar = $this->generateAirportMetar(
                    matchId: $match->id,
                    iata: $iata,
                    icao: strtoupper((string) $ap->icao_code),
                    lat: (float) $ap->latitude,
                    lng: (float) $ap->longitude,
                    elevationFt: (int) ($ap->elevation_ft ?? 0),
                    season: $season,
                    gameMin: $gameMin,
                    bucket: $bucket,
                    forcedStorm: $forcedStorm,
                    runwayLevel: (int) $ma->runway_level,
                    diversionAirport: null,
                );
                $hubMetars[$iata] = $metar;
                $hubMetarsDirty = true;

                if ($ma->active_runway_id !== $metar['active_runway_id']) {
                    $runwayUpdates[] = ['ma' => $ma, 'rwy' => $metar['active_runway_id']];
                }
            }
        }

        // Persist changed active_runway_id on match_airports
        foreach ($runwayUpdates as $upd) {
            $upd['ma']->update(['active_runway_id' => $upd['rwy']]);
        }

        // 3. Generate / evolve METARs for all 77 DiversionAirports lazily (every 120 game mins)
        if ($shouldRefreshDivMetars) {
            foreach ($this->cachedDiversionAirports() as $div) {
                $iata = strtoupper((string) $div->iata_code);
                $divMetars[$iata] = $this->generateAirportMetar(
                    matchId: $match->id,
                    iata: $iata,
                    icao: strtoupper((string) $div->icao_code),
                    lat: (float) $div->latitude,
                    lng: (float) $div->longitude,
                    elevationFt: (int) ($div->elevation_ft ?? 0),
                    season: $season,
                    gameMin: $gameMin,
                    bucket: $divBucket,
                    forcedStorm: false,
                    runwayLevel: 4,
                    diversionAirport: $div,
                );
            }
            $divMetarsDirty = true;
        }

        // 4. Evolve en-route storm cells (drift, expire, spawn) scaled by effectiveTimeScale
        $storms = $this->tickEnrouteStorms($match, $storms, $gameHoursDelta, $season, $gameMin);

        $updatePayload = [
            'enroute_storms_json' => $storms,
            'last_updated_at' => now(),
        ];
        if ($hubMetarsDirty) {
            $updatePayload['hub_metars_json'] = $hubMetars;
        }
        if ($divMetarsDirty) {
            $updatePayload['diversion_metars_json'] = $divMetars;
        }
        if ($jetstreamDirty) {
            $updatePayload['jetstream_json'] = $jetstream;
        }

        $state->update($updatePayload);

        // Memoize updated state under current (match_id, game_clock_minutes) so steps 2..15 run 0 extra SELECTs!
        self::$stateCache[$this->cacheKey($match)] = $state;
        $match->setRelation('weatherState', $state);

        return $state;
    }

    /**
     * @return array<string, mixed>
     */
    public function getHubMetar(GameMatch $match, string $iata): array
    {
        $code = strtoupper($iata);
        $state = $this->resolveWeatherState($match);
        if (! $state || empty($state->hub_metars_json)) {
            $state = $this->ensureAndTickWeather($match, 0.0);
        }

        $metar = $state->hub_metars_json[$code] ?? null;
        if (is_array($metar)) {
            return $metar;
        }

        $ap = Airport::where('iata_code', $code)->first();
        $season = $match->current_season ?? SeasonEnum::SPRING;
        $gameMin = (int) ($match->game_clock_minutes ?? 0);

        return $this->generateAirportMetar(
            matchId: $match->id,
            iata: $code,
            icao: strtoupper((string) ($ap?->icao_code ?? $code)),
            lat: (float) ($ap?->latitude ?? 35.0),
            lng: (float) ($ap?->longitude ?? 51.0),
            elevationFt: (int) ($ap?->elevation_ft ?? 0),
            season: $season,
            gameMin: $gameMin,
            bucket: (int) floor($gameMin / 30),
            forcedStorm: false,
            runwayLevel: 4,
            diversionAirport: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getDiversionMetar(GameMatch $match, DiversionAirport $airport): array
    {
        $code = strtoupper((string) $airport->iata_code);
        $state = $this->resolveWeatherState($match);
        if (! $state || empty($state->diversion_metars_json)) {
            $state = $this->ensureAndTickWeather($match, 0.0);
        }

        $metar = $state->diversion_metars_json[$code] ?? null;
        if (is_array($metar)) {
            return $metar;
        }

        $season = $match->current_season ?? SeasonEnum::SPRING;
        $gameMin = (int) ($match->game_clock_minutes ?? 0);

        return $this->generateAirportMetar(
            matchId: $match->id,
            iata: $code,
            icao: strtoupper((string) $airport->icao_code),
            lat: (float) $airport->latitude,
            lng: (float) $airport->longitude,
            elevationFt: (int) ($airport->elevation_ft ?? 0),
            season: $season,
            gameMin: $gameMin,
            bucket: (int) floor($gameMin / 120),
            forcedStorm: false,
            runwayLevel: 4,
            diversionAirport: $airport,
        );
    }

    /**
     * Upper-air & surface wind vector at (lat, lng, altFt).
     * Returns meteorological wind direction FROM (dir_deg) and speed (speed_kts).
     * Models realistic mid-latitude west-to-east Jetstream (35-105 kts at cruise FL300-FL400)
     * and tropical easterly trade winds.
     *
     * @return array{speed_kts: float, dir_deg: float}
     */
    public function windVectorAt(GameMatch $match, float $lat, float $lng, int $altFt): array
    {
        $state = $this->resolveWeatherState($match);
        $jet = is_array($state?->jetstream_json) && ! empty($state->jetstream_json)
            ? $state->jetstream_json
            : $this->computeJetstreamState(
                $match->id,
                $match->current_season ?? SeasonEnum::SPRING,
                (int) ($match->game_clock_minutes ?? 0),
                (int) floor(((int) ($match->game_clock_minutes ?? 0)) / 30)
            );

        $phase = (float) ($jet['rossby_phase'] ?? 0.0);
        $nhCoreLat = (float) ($jet['nh_core_lat'] ?? 43.0) + 4.5 * sin(deg2rad($lng * 3.0) + $phase);
        $shCoreLat = (float) ($jet['sh_core_lat'] ?? -42.0) + 4.0 * sin(deg2rad($lng * 3.0) - $phase);
        $nhPeak = (float) ($jet['nh_peak_kts'] ?? 82.0);
        $shPeak = (float) ($jet['sh_peak_kts'] ?? 78.0);
        $coreAltFt = (float) ($jet['core_alt_ft'] ?? 36000.0);

        // Vertical profile: mild near surface, strong Gaussian core around FL340-FL380, calmer in stratosphere (FL550-FL600)
        $altClamped = max(0.0, (float) $altFt);
        if ($altClamped <= 10000.0) {
            $altFactor = 0.16 + 0.24 * ($altClamped / 10000.0);
        } elseif ($altClamped <= 45000.0) {
            $altFactor = 0.40 + 0.60 * exp(-((($altClamped - $coreAltFt) / 11500.0) ** 2));
        } else {
            // Stratosphere (Concorde FL550-FL600): steady lighter upper winds
            $altFactor = max(0.32, 0.65 - (($altClamped - 45000.0) / 45000.0));
        }

        $absLat = abs($lat);
        if ($absLat < 22.0) {
            // Tropical Easterly Trade Winds (blowing FROM east ~75..105 deg)
            $tradePeak = 18.0 + 10.0 * cos(deg2rad($lat * 4.0));
            $speed = max(6.0, $tradePeak * (0.45 + 0.65 * min(1.0, $altClamped / 28000.0)));
            $dir = fmod(88.0 + 16.0 * sin(deg2rad($lng * 2.0) + $phase) + 360.0, 360.0);
        } elseif ($absLat <= 68.0) {
            // Mid-latitude West-to-East Jetstream (blowing FROM west ~252..288 deg)
            $coreLat = $lat >= 0.0 ? $nhCoreLat : $shCoreLat;
            $peak = $lat >= 0.0 ? $nhPeak : $shPeak;
            $latEnvelope = exp(-((($lat - $coreLat) / 13.5) ** 2));
            // Longitude Rossby jet streak modulation
            $streak = 0.85 + 0.20 * cos(deg2rad($lng * 2.5) + $phase);
            $rawSpeed = max(14.0, ($peak * $latEnvelope * $streak * $altFactor) + (16.0 * $altFactor));
            $speed = min(105.0, $rawSpeed);
            // Slight meridional meander from Rossby wave slope
            $waveSlope = 14.0 * cos(deg2rad($lng * 3.0) + $phase);
            $dir = fmod(270.0 + $waveSlope + 360.0, 360.0);
        } else {
            // Polar easterlies / circumpolar flow
            $speed = max(10.0, (22.0 + 12.0 * abs(sin(deg2rad($lng * 2.0) + $phase))) * max(0.45, $altFactor));
            $dir = fmod(65.0 + 25.0 * cos(deg2rad($lng * 2.0) - $phase) + 360.0, 360.0);
        }

        return [
            'speed_kts' => round($speed, 1),
            'dir_deg' => round($dir, 1),
        ];
    }

    /**
     * Average route wind component along Great Circle at cruiseAltFt.
     * Positive = tailwind (faster ground speed, less fuel), Negative = headwind (slower, more fuel).
     */
    public function routeWindComponentKts(
        GameMatch $match,
        float $fromLat,
        float $fromLng,
        float $toLat,
        float $toLng,
        int $cruiseAltFt,
    ): float {
        $samples = [0.1, 0.3, 0.5, 0.7, 0.9];
        $sum = 0.0;

        foreach ($samples as $f) {
            [$lngA, $latA] = $this->slerp($fromLat, $fromLng, $toLat, $toLng, $f);
            [$lngB, $latB] = $this->slerp($fromLat, $fromLng, $toLat, $toLng, min(1.0, $f + 0.02));
            $trackDeg = $this->geo->bearingFromCoords($latA, $lngA, $latB, $lngB);

            $wind = $this->windVectorAt($match, $latA, $lngA, $cruiseAltFt);
            // Meteorological dir_deg is FROM; wind blows TOWARD dir_deg + 180
            $windToDeg = fmod($wind['dir_deg'] + 180.0, 360.0);
            $component = $wind['speed_kts'] * cos(deg2rad($windToDeg - $trackDeg));
            $sum += $component;
        }

        return round($sum / count($samples), 1);
    }

    /**
     * Checks whether any geodesic leg of $waypoints ([[lng, lat], ...]) intersects an active en-route storm cell.
     *
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     * @return array{id: string, name: string, lat: float, lng: float, radius_km: float, severity: string, top_alt_ft: int, expires_at: string, ends_at: string}|null
     */
    public function checkStormIntersection(GameMatch $match, array $waypoints): ?array
    {
        if (count($waypoints) < 2) {
            return null;
        }

        $state = $this->resolveWeatherState($match);
        if (! $state) {
            return null;
        }

        $storms = $state->activeStorms();
        if (empty($storms)) {
            return null;
        }

        $n = count($waypoints);
        for ($i = 0; $i < $n - 1; $i++) {
            $a = $waypoints[$i];
            $b = $waypoints[$i + 1];
            $legKm = $this->geo->haversineKm((float) $a[1], (float) $a[0], (float) $b[1], (float) $b[0]);
            $steps = max(3, (int) ceil($legKm / 25.0));

            for ($k = 0; $k <= $steps; $k++) {
                [$lng, $lat] = $this->slerp((float) $a[1], (float) $a[0], (float) $b[1], (float) $b[0], $k / $steps);
                foreach ($storms as $cell) {
                    $distKm = $this->geo->haversineKm($lat, $lng, (float) $cell['lat'], (float) $cell['lng']);
                    if ($distKm <= (float) ($cell['radius_km'] ?? 180.0)) {
                        return $cell;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Shifts en-route storm expiration timestamps forward when a match resumes from pause.
     */
    public function shiftWeatherTimersForPause(GameMatch $match, int $pausedSeconds): void
    {
        if ($pausedSeconds <= 0) {
            return;
        }

        $state = $match->weatherState()->first();
        if (! $state || ! is_array($state->enroute_storms_json) || empty($state->enroute_storms_json)) {
            return;
        }

        $shifted = [];
        foreach ($state->enroute_storms_json as $cell) {
            if (! is_array($cell)) {
                continue;
            }
            $expStr = (string) ($cell['expires_at'] ?? $cell['ends_at'] ?? '');
            if ($expStr !== '') {
                $newExp = Carbon::parse($expStr)
                    ->timezone((string) config('app.timezone', 'Asia/Tehran'))
                    ->addSeconds($pausedSeconds)
                    ->toIso8601String();
                $cell['expires_at'] = $newExp;
                $cell['ends_at'] = $newExp;
            }
            $shifted[] = $cell;
        }

        $state->update([
            'enroute_storms_json' => $shifted,
            'last_updated_at' => now(),
        ]);

        self::$stateCache[$this->cacheKey($match)] = $state;
        $match->setRelation('weatherState', $state);
    }

    /**
     * @return array<string, mixed>
     */
    private function computeJetstreamState(int $matchId, SeasonEnum $season, int $gameMin, int $bucket): array
    {
        $seed = $this->deterministicFloat($matchId, 'JET', $bucket);
        $phase = fmod(($gameMin / 360.0) + ($matchId * 0.73), 2.0 * M_PI);

        [$nhLat, $nhPeak, $shLat, $shPeak] = match ($season) {
            SeasonEnum::WINTER => [37.5, 92.0 + ($seed * 13.0), -47.0, 68.0 + ($seed * 12.0)],
            SeasonEnum::SUMMER => [49.0, 62.0 + ($seed * 14.0), -36.5, 90.0 + ($seed * 14.0)],
            SeasonEnum::AUTUMN => [43.5, 78.0 + ($seed * 16.0), -41.5, 80.0 + ($seed * 14.0)],
            SeasonEnum::SPRING => [42.0, 76.0 + ($seed * 15.0), -43.0, 78.0 + ($seed * 14.0)],
        };

        return [
            'bucket' => $bucket,
            'season' => $season->value,
            'nh_core_lat' => round($nhLat, 2),
            'sh_core_lat' => round($shLat, 2),
            'nh_peak_kts' => round(min(105.0, $nhPeak), 1),
            'sh_peak_kts' => round(min(105.0, $shPeak), 1),
            'core_alt_ft' => 36000,
            'rossby_phase' => round($phase, 4),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generateAirportMetar(
        int $matchId,
        string $iata,
        string $icao,
        float $lat,
        float $lng,
        int $elevationFt,
        SeasonEnum $season,
        int $gameMin,
        int $bucket,
        bool $forcedStorm,
        int $runwayLevel,
        ?DiversionAirport $diversionAirport,
    ): array {
        $r1 = $this->deterministicFloat($matchId, $iata.':wx', $bucket);
        $r2 = $this->deterministicFloat($matchId, $iata.':wd', $bucket);
        $r3 = $this->deterministicFloat($matchId, $iata.':ws', $bucket);
        $r4 = $this->deterministicFloat($matchId, $iata.':tp', $bucket);

        // Hemisphere-adjusted local season
        $localSeason = $lat < 0.0 ? match ($season) {
            SeasonEnum::WINTER => SeasonEnum::SUMMER,
            SeasonEnum::SUMMER => SeasonEnum::WINTER,
            SeasonEnum::SPRING => SeasonEnum::AUTUMN,
            SeasonEnum::AUTUMN => SeasonEnum::SPRING,
        } : $season;

        // Baseline realistic temperature (latitude + season + elevation lapse rate ~2°C/1000ft)
        $absLat = abs($lat);
        $baseSeaLevelTemp = 31.0 - ($absLat * 0.56);
        $seasonDelta = match ($localSeason) {
            SeasonEnum::SUMMER => 8.0,
            SeasonEnum::WINTER => -10.0,
            SeasonEnum::SPRING => 1.0,
            SeasonEnum::AUTUMN => -1.0,
        };
        $tempC = (int) round($baseSeaLevelTemp + $seasonDelta - ($elevationFt / 1000.0) * 1.98 + (($r4 - 0.5) * 6.0));

        // Phenomenon probabilities depend on season & latitude
        $stormProb = $localSeason === SeasonEnum::WINTER ? 0.08 : ($localSeason === SeasonEnum::AUTUMN ? 0.06 : 0.04);
        $fogProb = $localSeason === SeasonEnum::WINTER ? 0.14 : 0.07;
        $precipProb = $localSeason === SeasonEnum::WINTER ? 0.28 : 0.18;

        if ($forcedStorm) {
            $phenomenon = 'TSRA';
        } elseif ($r1 < $stormProb) {
            $phenomenon = 'TSRA';
        } elseif ($r1 < ($stormProb + $fogProb)) {
            $phenomenon = 'FG';
        } elseif ($r1 < ($stormProb + $fogProb + $precipProb)) {
            $phenomenon = $tempC <= 1 ? 'SN' : 'RA';
        } else {
            $phenomenon = 'CAVOK';
        }

        $isStorm = $forcedStorm || $phenomenon === 'TSRA';

        // Prevailing synoptic wind direction + deterministic variation
        $baseWindDir = $absLat < 23.0 ? 85.0 : 265.0;
        $windDirDeg = (int) (round((fmod($baseWindDir + (($r2 - 0.5) * 170.0) + 360.0, 360.0)) / 10.0) * 10) % 360;

        [$windKts, $gustKts, $visM, $ceilingFt, $surface, $qnh] = match ($phenomenon) {
            'TSRA' => [
                (int) round(20 + $r3 * 16),
                (int) round(32 + $r3 * 20),
                (int) round(1200 + $r4 * 1600),
                (int) round(700 + $r4 * 600),
                'WET',
                (int) round(992 + $r4 * 12),
            ],
            'SN' => [
                (int) round(11 + $r3 * 12),
                $r3 > 0.65 ? (int) round(24 + $r3 * 10) : 0,
                (int) round(900 + $r4 * 1800),
                (int) round(600 + $r4 * 700),
                'CONTAMINATED',
                (int) round(998 + $r4 * 14),
            ],
            'FG' => [
                (int) round(2 + $r3 * 5),
                0,
                (int) round(250 + $r4 * 550),
                (int) round(150 + $r4 * 250),
                'WET',
                (int) round(1014 + $r4 * 14),
            ],
            'RA' => [
                (int) round(10 + $r3 * 11),
                $r3 > 0.7 ? (int) round(22 + $r3 * 9) : 0,
                (int) round(3500 + $r4 * 3500),
                (int) round(1600 + $r4 * 1400),
                'WET',
                (int) round(1004 + $r4 * 10),
            ],
            default => [
                (int) round(4 + $r3 * 10),
                0,
                9999,
                9999,
                'DRY',
                (int) round(1011 + $r4 * 18),
            ],
        };

        $prelimMetar = [
            'wind_dir_deg' => $windDirDeg,
            'wind_kts' => $windKts,
            'runway_level' => $runwayLevel,
        ];

        $activeRwy = $diversionAirport !== null
            ? $this->runways->buildDiversionRunwaySpec($diversionAirport, $prelimMetar)
            : $this->runways->selectActiveRunway($iata, $prelimMetar);

        $dewPoint = $phenomenon === 'FG' ? $tempC : ($phenomenon === 'CAVOK' ? $tempC - 11 : $tempC - 2);
        $windStr = sprintf('%03d%02d%sKT', $windDirDeg, $windKts, $gustKts > 0 ? sprintf('G%02d', $gustKts) : '');
        $tempStr = ($tempC < 0 ? 'M' : '').sprintf('%02d', abs($tempC))
            .'/'.($dewPoint < 0 ? 'M' : '').sprintf('%02d', abs($dewPoint));
        $dayHour = sprintf('%02d%02d%02dZ', max(1, (int) floor($gameMin / 1440) + 1) % 28 + 1, (int) floor(($gameMin % 1440) / 60), $gameMin % 60);
        $rawMetar = sprintf('%s %s %s %04d %s %s Q%04d', $icao, $dayHour, $windStr, $visM, $phenomenon, $tempStr, $qnh);

        return [
            'iata' => $iata,
            'icao' => $icao,
            'wind_dir_deg' => $windDirDeg,
            'wind_kts' => $windKts,
            'gust_kts' => $gustKts,
            'visibility_m' => $visM,
            'ceiling_ft' => $ceilingFt,
            'surface' => $surface,
            'qnh_hpa' => $qnh,
            'temp_c' => $tempC,
            'phenomenon' => $phenomenon,
            'is_storm' => $isStorm,
            'active_runway_id' => (string) $activeRwy['runway_id'],
            'headwind_kts' => (float) $activeRwy['headwind_kts'],
            'crosswind_kts' => (float) $activeRwy['crosswind_kts'],
            'raw_metar' => $rawMetar,
            'updated_game_min' => $gameMin,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $existingStorms
     * @return array<int, array<string, mixed>>
     */
    private function tickEnrouteStorms(
        GameMatch $match,
        array $existingStorms,
        float $gameHoursDelta,
        SeasonEnum $season,
        int $gameMin,
    ): array {
        $now = now();
        $nowTs = $now->timestamp;
        $active = [];

        foreach ($existingStorms as $cell) {
            if (! is_array($cell) || ! isset($cell['lat'], $cell['lng'])) {
                continue;
            }
            $exp = isset($cell['expires_at'])
                ? strtotime((string) $cell['expires_at'])
                : (isset($cell['ends_at']) ? strtotime((string) $cell['ends_at']) : null);
            if ($exp !== null && $exp <= $nowTs) {
                continue;
            }

            if ($gameHoursDelta > 0.0) {
                $cell['lat'] = round(max(-62.0, min(68.0, (float) $cell['lat'] + ((float) ($cell['drift_lat_per_gh'] ?? 0.08)) * $gameHoursDelta)), 4);
                $lng = (float) $cell['lng'] + ((float) ($cell['drift_lng_per_gh'] ?? 0.35)) * $gameHoursDelta;
                if ($lng > 180.0) {
                    $lng -= 360.0;
                } elseif ($lng < -180.0) {
                    $lng += 360.0;
                }
                $cell['lng'] = round($lng, 4);
            }

            $active[] = $cell;
        }

        $targetCount = match ($season) {
            SeasonEnum::WINTER => 5,
            SeasonEnum::AUTUMN => 4,
            default => 3,
        };

        $effectiveScale = max(1.0, $match->effectiveTimeScale());
        $corridorCount = count(self::STORM_CORRIDORS);
        $seq = 0;

        while (count($active) < $targetCount && $seq < 12) {
            $seq++;
            $idx = (int) floor($this->deterministicFloat($match->id, 'STM:'.$seq, (int) floor($gameMin / 15) + $seq) * $corridorCount) % $corridorCount;
            $base = self::STORM_CORRIDORS[$idx];

            // Avoid overlapping an already-active storm cell
            $tooClose = false;
            foreach ($active as $existing) {
                if ($this->geo->haversineKm($base['lat'], $base['lng'], (float) $existing['lat'], (float) $existing['lng']) < 900.0) {
                    $tooClose = true;
                    break;
                }
            }
            if ($tooClose) {
                continue;
            }

            $jitter1 = ($this->deterministicFloat($match->id, 'SJ1:'.$seq, $gameMin + $idx) - 0.5) * 6.0;
            $jitter2 = ($this->deterministicFloat($match->id, 'SJ2:'.$seq, $gameMin + $idx) - 0.5) * 8.0;
            $sevRoll = $this->deterministicFloat($match->id, 'SSV:'.$seq, $gameMin + $idx);

            // Real duration: 240..480 game minutes scaled by match speed_multiplier
            $durGameSec = (240 + (int) round($sevRoll * 240)) * 60;
            $durRealSec = max(90, min(1800, (int) round($durGameSec / $effectiveScale)));
            $expiresIso = $now->copy()->addSeconds($durRealSec)->toIso8601String();

            $severity = $sevRoll > 0.58 ? 'severe' : 'moderate';
            $radiusKm = $severity === 'severe'
                ? round(190.0 + ($sevRoll * 110.0), 1)
                : round(140.0 + ($sevRoll * 70.0), 1);

            $active[] = [
                'id' => sprintf('STM-%d-%d-%d', $match->id, $gameMin, $idx),
                'name' => $base['name'],
                'lat' => round(max(-60.0, min(65.0, $base['lat'] + $jitter1)), 4),
                'lng' => round(max(-175.0, min(175.0, $base['lng'] + $jitter2)), 4),
                'radius_km' => $radiusKm,
                'severity' => $severity,
                'top_alt_ft' => $severity === 'severe' ? 43000 : 37000,
                'drift_lat_per_gh' => $base['dLat'],
                'drift_lng_per_gh' => $base['dLng'],
                'created_at' => $now->toIso8601String(),
                'expires_at' => $expiresIso,
                'ends_at' => $expiresIso,
            ];
        }

        return array_values($active);
    }

    private function deterministicFloat(int $matchId, string $salt, int $step): float
    {
        $hash = crc32("{$matchId}|{$salt}|{$step}");
        $unsigned = $hash < 0 ? ($hash + 4294967296) : $hash;

        return ($unsigned % 100000) / 100000.0;
    }

    /**
     * @return array{0: float, 1: float} [lng, lat]
     */
    private function slerp(float $lat1, float $lng1, float $lat2, float $lng2, float $f): array
    {
        $phi1 = deg2rad($lat1);
        $lam1 = deg2rad($lng1);
        $phi2 = deg2rad($lat2);
        $lam2 = deg2rad($lng2);

        $a = [cos($phi1) * cos($lam1), cos($phi1) * sin($lam1), sin($phi1)];
        $b = [cos($phi2) * cos($lam2), cos($phi2) * sin($lam2), sin($phi2)];
        $dot = max(-1.0, min(1.0, $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2]));
        $omega = acos($dot);

        if ($omega < 1e-6) {
            return [$lng1, $lat1];
        }

        $sinO = sin($omega);
        $w1 = sin((1.0 - $f) * $omega) / $sinO;
        $w2 = sin($f * $omega) / $sinO;

        $x = $a[0] * $w1 + $b[0] * $w2;
        $y = $a[1] * $w1 + $b[1] * $w2;
        $z = $a[2] * $w1 + $b[2] * $w2;
        $len = sqrt($x * $x + $y * $y + $z * $z);

        return [
            rad2deg(atan2($y / $len, $x / $len)),
            rad2deg(asin(max(-1.0, min(1.0, $z / $len)))),
        ];
    }
}
