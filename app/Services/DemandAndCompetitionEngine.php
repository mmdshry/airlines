<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\SeasonEnum;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\RouteContract;
use App\Models\RouteDemandPool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DemandAndCompetitionEngine
{
    public const PAX_WEIGHT_KG = 95;

    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly AirspaceRoutingService $airspace,
    ) {}

    /**
     * Canonical Wave 2 demand pool replenishment entry point.
     * Calls regeneratePools with explicit game hours (or elapsed match clock when <= 0).
     */
    public function replenishDemandPools(GameMatch $match, float $gameHours = 1.0): void
    {
        $this->regeneratePools($match, $gameHours > 0.0 ? $gameHours : null);
    }

    /**
     * Regenerates all 5 aggregate demand pools (Economy, Business, VIP, General Cargo kg, Express Cargo kg)
     * using real-world city demand_weight gravity, hemisphere-aware seasonal cycles, realistic ~88% / 10.5% / 1.5%
     * passenger class mix, and strict terminal separation (passenger_terminal boosts ONLY pax; cargo_terminal ONLY cargo).
     */
    public function regeneratePools(GameMatch $match, ?float $forcedGameHours = null): void
    {
        $airports = $match->matchAirports()->with('airport')->get()->keyBy('id');
        if ($airports->isEmpty()) {
            return;
        }

        // Hoist all config lookups and precompute per-airport factors ONCE (20 hubs instead of 3,800 config() calls!)
        $seasonsCfg = config('game.seasons', []);
        $paxTermCfg = config('game.airport_modules.passenger_terminal', []);
        $cargoTermCfg = config('game.airport_modules.cargo_terminal', []);
        $now = now();
        $clockMin = (int) $match->game_clock_minutes;

        $airportFactors = [];
        foreach ($airports as $id => $ma) {
            /** @var MatchAirport $ma */
            $localSeason = $this->localSeasonForAirport($match->current_season, $ma);
            $sCfg = $seasonsCfg[$localSeason->value] ?? ['pax' => 1.0, 'vip' => 1.0, 'cargo' => 1.0];
            $pLvl = (int) $ma->passenger_terminal_level;
            $cLvl = (int) $ma->cargo_terminal_level;
            $hasEvBoost = $ma->event_boost_until !== null && $ma->event_boost_until->gt($now);

            $airportFactors[(int) $id] = [
                'w' => max(0.40, (float) ($ma->airport?->demand_weight ?? 1.0)),
                's_pax' => (float) ($sCfg['pax'] ?? 1.0),
                's_vip' => (float) ($sCfg['vip'] ?? 1.0),
                's_cargo' => (float) ($sCfg['cargo'] ?? 1.0),
                'pax_mod' => (float) ($paxTermCfg[$pLvl]['pax_multiplier'] ?? 1.0),
                'vip_mod' => (float) ($paxTermCfg[$pLvl]['vip_multiplier'] ?? 1.0),
                'cg_mod' => (float) ($cargoTermCfg[$cLvl]['cargo_multiplier'] ?? 1.0),
                'ex_mod' => (float) ($cargoTermCfg[$cLvl]['express_multiplier'] ?? 1.0),
                'ev_pax' => $hasEvBoost ? (float) $ma->event_pax_multiplier : 1.0,
                'ev_cargo' => $hasEvBoost ? (float) $ma->event_cargo_multiplier : 1.0,
            ];
        }

        // Fetch lightweight raw rows instead of hydrating 380 Eloquent models every tick!
        $pools = DB::table('route_demand_pools')
            ->where('game_match_id', $match->id)
            ->get([
                'id',
                'origin_match_airport_id',
                'destination_match_airport_id',
                'distance_km',
                'economy_pax',
                'business_pax',
                'vip_pax',
                'general_cargo_kg',
                'express_cargo_kg',
                'last_regenerated_game_min',
            ]);

        $dirtyUpdates = [];

        foreach ($pools as $pool) {
            $elapsedGameHours = $forcedGameHours !== null
                ? $forcedGameHours
                : (($clockMin - (int) $pool->last_regenerated_game_min) / 60.0);

            if ($forcedGameHours === null && $elapsedGameHours < 0.25) {
                continue;
            }
            if ($elapsedGameHours <= 0.0) {
                continue;
            }

            $oId = (int) $pool->origin_match_airport_id;
            $dId = (int) $pool->destination_match_airport_id;
            if (! isset($airportFactors[$oId], $airportFactors[$dId])) {
                continue;
            }
            $o = $airportFactors[$oId];
            $d = $airportFactors[$dId];

            // Real city gravity model: D ∝ sqrt(W_orig * W_dest) * f(distance)
            $cityWeight = sqrt($o['w'] * $d['w']);
            $distGravity = max(0.45, min(1.50, 4200.0 / max(1200, (int) $pool->distance_km)));
            $gravity = $distGravity * $cityWeight;

            // Hemisphere-aware seasonal multipliers (Southern hemisphere hubs SYD/GRU invert seasons)
            $seasonPax = ($o['s_pax'] + $d['s_pax']) * 0.5;
            $seasonVip = ($o['s_vip'] + $d['s_vip']) * 0.5;
            $seasonCargo = ($o['s_cargo'] + $d['s_cargo']) * 0.5;

            $evPax = $o['ev_pax'] * $d['ev_pax'];
            $evCargo = $o['ev_cargo'] * $d['ev_cargo'];

            // Strict terminal separation: passenger_terminal ONLY boosts pax/VIP; cargo_terminal ONLY boosts cargo
            $paxFactor = sqrt($o['pax_mod'] * $d['pax_mod']) * $seasonPax * $evPax;
            $vipFactor = sqrt($o['vip_mod'] * $d['vip_mod']) * $seasonVip * $evPax;
            $cargoFactor = sqrt($o['cg_mod'] * $d['cg_mod']) * $seasonCargo * $evCargo;
            $expressFactor = sqrt($o['ex_mod'] * $d['ex_mod']) * $seasonCargo * $evCargo;

            // Tuned competitive hourly regeneration (~48% leaner than oversaturated baseline)
            // Class mix: ~87.9% Economy (32.0), ~10.5% Business (3.8), ~1.6% VIP (0.58)
            $addEco = (int) round(32.0 * $gravity * $paxFactor * $elapsedGameHours);
            $addBiz = (int) round(3.8 * $gravity * $paxFactor * $elapsedGameHours);
            $rawVip = 0.58 * $gravity * $vipFactor * $elapsedGameHours;
            $addVip = (int) floor($rawVip);
            $vipFrac = $rawVip - $addVip;
            if ($vipFrac > 0.01) {
                $stride = max(1, (int) round(1.0 / $vipFrac));
                if ((($clockMin + (int) $pool->id) % $stride) === 0) {
                    $addVip++;
                }
            }

            $addGenKg = (int) round(7_500 * $gravity * $cargoFactor * $elapsedGameHours);
            $addExpKg = (int) round(2_100 * $gravity * $expressFactor * $elapsedGameHours);

            // Competitive pool caps (~5 game hours of demand so pricing & LCC vs Luxury create real LF tradeoffs)
            $capEco = max(40, (int) round(165 * $gravity * $paxFactor));
            $capBiz = max(8, (int) round(22 * $gravity * $paxFactor));
            $capVip = max(3, (int) round(5 * $gravity * $vipFactor));
            $capGenKg = max(12_000, (int) round(45_000 * $gravity * $cargoFactor));
            $capExpKg = max(3_500, (int) round(12_000 * $gravity * $expressFactor));

            $curEco = (int) $pool->economy_pax;
            $curBiz = (int) $pool->business_pax;
            $curVip = (int) $pool->vip_pax;
            $curGenKg = (int) $pool->general_cargo_kg;
            $curExpKg = (int) $pool->express_cargo_kg;

            $nextEco = min($capEco, $curEco + $addEco);
            $nextBiz = min($capBiz, $curBiz + $addBiz);
            $nextVip = min($capVip, $curVip + $addVip);
            $nextGenKg = min($capGenKg, $curGenKg + $addGenKg);
            $nextExpKg = min($capExpKg, $curExpKg + $addExpKg);

            // Skip pools already at cap / unchanged (eliminates hundreds of redundant UPDATEs!)
            if (
                $nextEco === $curEco
                && $nextBiz === $curBiz
                && $nextVip === $curVip
                && $nextGenKg === $curGenKg
                && $nextExpKg === $curExpKg
            ) {
                continue;
            }

            $dirtyUpdates[(int) $pool->id] = [
                'economy_pax' => $nextEco,
                'business_pax' => $nextBiz,
                'vip_pax' => $nextVip,
                'general_cargo_kg' => $nextGenKg,
                'express_cargo_kg' => $nextExpKg,
            ];
        }

        if ($dirtyUpdates !== []) {
            $this->batchUpdateDemandPools($dirtyUpdates, $clockMin);
        }
    }

    /**
     * Strict 2-mode allocation across all BOARDING scheduled flights:
     * - PASSENGER flights NEVER receive cargo (eco/biz/vip only, clamped by Payload-Range at 95 kg/pax).
     * - CARGO flights NEVER receive passengers (express/general cargo only, clamped by Payload-Range).
     * - 1-stop connecting Hub Transit also strictly separates PASSENGER and CARGO itineraries.
     */
    public function allocateBoardingFlights(GameMatch $match): void
    {
        $scheduledTypes = [
            FlightTypeEnum::SCHEDULED,
            FlightTypeEnum::SCHEDULED_PASSENGER,
            FlightTypeEnum::SCHEDULED_VIP,
            FlightTypeEnum::SCHEDULED_CARGO,
        ];

        $boarding = $match->flights()
            ->with([
                'airline',
                'airlineAirplane.airplane',
                'originAirport.airport',
                'destinationAirport.airport',
                'routeContract',
            ])
            ->where('status', FlightStatusEnum::BOARDING)
            ->whereIn('flight_type', $scheduledTypes)
            ->get();

        if ($boarding->isEmpty()) {
            return;
        }

        // Enforce strict 2-mode cleanliness on every boarding flight before allocation
        foreach ($boarding as $flight) {
            if ($flight->isCargo()) {
                $flight->booked_eco = 0;
                $flight->booked_biz = 0;
                $flight->booked_vip = 0;
            } else {
                $flight->booked_general_cargo_kg = 0;
                $flight->booked_express_cargo_kg = 0;
            }
        }

        // Frequency counts per airline+corridor over the last 6 real minutes
        $freqMap = $match->flights()
            ->where('departed_at', '>=', now()->subMinutes(6))
            ->whereNotIn('status', [FlightStatusEnum::CANCELED, FlightStatusEnum::INCIDENT, FlightStatusEnum::CRASHED])
            ->selectRaw('airline_id, origin_match_airport_id, destination_match_airport_id, COUNT(*) as cnt')
            ->groupBy('airline_id', 'origin_match_airport_id', 'destination_match_airport_id')
            ->get()
            ->keyBy(fn ($r) => "{$r->airline_id}:{$r->origin_match_airport_id}:{$r->destination_match_airport_id}");

        // Preload all match demand pools once (eliminates N+1 pool queries across transit + direct allocation)
        $poolsByCorridor = $match->demandPools()
            ->get()
            ->keyBy(fn (RouteDemandPool $p) => "{$p->origin_match_airport_id}:{$p->destination_match_airport_id}");

        // Step 1: 1-Stop Hub Transit (strictly pax-to-pax and cargo-to-cargo)
        $this->allocateOneStopTransit($match, $boarding, $scheduledTypes, $poolsByCorridor);

        // Step 2: Direct flights competition grouped by (origin, destination)
        $byCorridor = $boarding->groupBy(fn (Flight $f) => "{$f->origin_match_airport_id}:{$f->destination_match_airport_id}");

        foreach ($byCorridor as $corridorKey => $corridorFlights) {
            /** @var RouteDemandPool|null $pool */
            $pool = $poolsByCorridor->get($corridorKey);

            if (! $pool) {
                continue;
            }

            $ref = $this->resolveReferencePrices((int) $pool->distance_km);

            $paxFlights = $corridorFlights->filter(
                fn (Flight $f) => ! $f->isCargo() && ($f->airlineAirplane?->canCarryPassengers() ?? false)
            );
            $cargoFlights = $corridorFlights->filter(
                fn (Flight $f) => $f->isCargo() && ($f->airlineAirplane?->canCarryCargo() ?? false)
            );

            // Passenger flights: allocate highest yield first (VIP -> Business -> Economy) under Payload-Range clamp
            if ($paxFlights->isNotEmpty()) {
                $this->allocatePassengerSegment($paxFlights, $pool, 'vip', 'vip_pax', 'vip_price', 'vip_seats', 'booked_vip', $ref['vip'], $freqMap);
                $this->allocatePassengerSegment($paxFlights, $pool, 'business', 'business_pax', 'biz_price', 'biz_seats', 'booked_biz', $ref['business'], $freqMap);
                $this->allocatePassengerSegment($paxFlights, $pool, 'economy', 'economy_pax', 'eco_price', 'eco_seats', 'booked_eco', $ref['economy'], $freqMap);
            }

            // Cargo flights: allocate Express first, then General cargo under Payload-Range clamp
            if ($cargoFlights->isNotEmpty()) {
                $this->allocateCargoSegments($cargoFlights, $pool, $ref, $freqMap);
            }

            if ($pool->isDirty()) {
                $pool->last_regenerated_game_min = (int) $match->game_clock_minutes;
                $pool->save();
            }
        }

        // Save split revenues & enforce strict 2-mode zeroing on every boarding flight
        foreach ($boarding as $flight) {
            if ($flight->isCargo()) {
                $flight->booked_eco = 0;
                $flight->booked_biz = 0;
                $flight->booked_vip = 0;
                $flight->passenger_revenue = 0;
                $flight->vip_revenue = 0;
                $flight->cargo_revenue = (int) round(
                    ($flight->booked_general_cargo_kg * $flight->general_cargo_rate)
                    + ($flight->booked_express_cargo_kg * $flight->express_cargo_rate)
                );
                $flight->gross_revenue = $flight->cargo_revenue;
            } else {
                $flight->booked_general_cargo_kg = 0;
                $flight->booked_express_cargo_kg = 0;
                $flight->passenger_revenue = (int) round(
                    ($flight->booked_eco * $flight->eco_price)
                    + ($flight->booked_biz * $flight->biz_price)
                );
                $flight->vip_revenue = (int) round($flight->booked_vip * $flight->vip_price);
                $flight->cargo_revenue = 0;
                $flight->gross_revenue = $flight->passenger_revenue + $flight->vip_revenue;
            }

            $flight->save();
        }
    }

    /**
     * Real-world 2-mode schedule economics preview (used by FlightOperations UI & AI NPV evaluator).
     *
     * Canonical Wave 2 signature:
     *   previewScheduleEconomics(GameMatch $match, Airline $airline, AirlineAirplane $aircraft, MatchAirport $origin, MatchAirport $destination, array $pricing, ?RouteContract $contract = null): array
     *
     * Also transparently supports legacy positional signature:
     *   previewScheduleEconomics(GameMatch $match, MatchAirport $origin, MatchAirport $destination, Airline $airline, AirlineAirplane $aircraft, float $eco, float $biz, float $vip, float $gen, float $exp): array
     */
    public function previewScheduleEconomics(
        GameMatch $match,
        Airline|MatchAirport $airline,
        AirlineAirplane|MatchAirport $aircraft,
        MatchAirport|Airline $origin,
        MatchAirport|AirlineAirplane $destination,
        array|float $pricing = [],
        RouteContract|float|null $contract = null,
        float $vipPrice = 0.0,
        float $genCargoRate = 0.0,
        float $expCargoRate = 0.0,
    ): array {
        // Transparently detect legacy argument order vs canonical Wave 2 signature
        if ($airline instanceof MatchAirport) {
            $resolvedOrigin = $airline;
            $resolvedDest = $aircraft instanceof MatchAirport ? $aircraft : throw new \InvalidArgumentException('Invalid destination airport.');
            $resolvedAirline = $origin instanceof Airline ? $origin : throw new \InvalidArgumentException('Invalid airline.');
            $resolvedAircraft = $destination instanceof AirlineAirplane ? $destination : throw new \InvalidArgumentException('Invalid aircraft.');
            $resolvedContract = null;
            $ecoPriceVal = is_float($pricing) || is_int($pricing) ? (float) $pricing : 0.0;
            $bizPriceVal = is_float($contract) || is_int($contract) ? (float) $contract : 0.0;
            $vipPriceVal = $vipPrice;
            $genCargoVal = $genCargoRate;
            $expCargoVal = $expCargoRate;
        } else {
            $resolvedAirline = $airline;
            $resolvedAircraft = $aircraft instanceof AirlineAirplane ? $aircraft : throw new \InvalidArgumentException('Invalid aircraft.');
            $resolvedOrigin = $origin instanceof MatchAirport ? $origin : throw new \InvalidArgumentException('Invalid origin airport.');
            $resolvedDest = $destination instanceof MatchAirport ? $destination : throw new \InvalidArgumentException('Invalid destination airport.');
            $resolvedContract = $contract instanceof RouteContract ? $contract : null;
            $p = is_array($pricing) ? $pricing : [];
            $ecoPriceVal = (float) ($p['eco_price'] ?? $p['eco'] ?? 0.0);
            $bizPriceVal = (float) ($p['biz_price'] ?? $p['biz'] ?? 0.0);
            $vipPriceVal = (float) ($p['vip_price'] ?? $p['vip'] ?? 0.0);
            $genCargoVal = (float) ($p['general_cargo_rate'] ?? $p['general_cargo_rate_per_kg'] ?? $p['gen_cargo_rate'] ?? $p['general_cargo'] ?? 0.0);
            $expCargoVal = (float) ($p['express_cargo_rate'] ?? $p['express_cargo_rate_per_kg'] ?? $p['exp_cargo_rate'] ?? $p['express_cargo'] ?? 0.0);
        }

        $resolvedAircraft->loadMissing(['airplane', 'activeLease']);
        $resolvedOrigin->loadMissing(['airport', 'ownerAirline']);
        $resolvedDest->loadMissing(['airport', 'ownerAirline']);
        $plane = $resolvedAircraft->airplane;

        $flightMode = $resolvedAircraft->effectiveFlightMode();
        $serviceTier = $resolvedAircraft->effectiveSubMode();
        $isCargo = $flightMode === FlightModeEnum::CARGO;

        $routePlan = $this->airspace->planRoute($match, $resolvedAirline, $resolvedOrigin, $resolvedDest, $plane);
        $directDist = (int) $routePlan['direct_distance_km'];
        $dist = (int) $routePlan['actual_distance_km'];
        $durationMins = (int) $routePlan['duration_game_minutes'];
        $durationHours = max(0.25, $durationMins / 60.0);
        $ref = $this->resolveReferencePrices($directDist);

        // Estimate ICAO loaded fuel to compute physical Payload-Range limit
        $fuelReq = $this->estimateFuelRequirement($plane, (float) $dist);
        $tripFuelKg = (int) $fuelReq['trip_kg'];
        $loadedFuelKg = (int) $fuelReq['total_required_kg'];
        $payloadCapKg = max(0, $plane->maxPayloadAtFuelKg($loadedFuelKg));
        $maxPaxByPayload = (int) floor($payloadCapKg / self::PAX_WEIGHT_KG);

        $estEco = 0;
        $estBiz = 0;
        $estVip = 0;
        $estGenKg = 0;
        $estExpKg = 0;
        $estLoadFactor = 0.0;

        if ($isCargo) {
            // Strict 2-mode: CARGO only prices gen/exp cargo and zero pax
            $ecoPriceVal = 0.0;
            $bizPriceVal = 0.0;
            $vipPriceVal = 0.0;

            $effectiveCargoCap = min($resolvedAircraft->effectiveCargoCapacityKg(), $payloadCapKg);
            if ($effectiveCargoCap > 0) {
                $estExpKg = $expCargoVal > 0
                    ? (int) round($effectiveCargoCap * 0.28 * $this->singleFlightLoadFactor($expCargoVal, $ref['express_cargo'], 'express_cargo', (float) $resolvedAirline->reputation))
                    : 0;
                $remCargo = max(0, $effectiveCargoCap - $estExpKg);
                $estGenKg = $remCargo > 0 && $genCargoVal > 0
                    ? (int) round($remCargo * $this->singleFlightLoadFactor($genCargoVal, $ref['general_cargo'], 'general_cargo', (float) $resolvedAirline->reputation))
                    : 0;
                $estLoadFactor = round(min(1.0, ($estExpKg + $estGenKg) / max(1, $resolvedAircraft->effectiveCargoCapacityKg())), 4);
            }
        } else {
            // Strict 2-mode: PASSENGER only prices eco/biz/vip and zero cargo
            $genCargoVal = 0.0;
            $expCargoVal = 0.0;

            $seatCapTotal = $resolvedAircraft->effectiveTotalSeats();
            $remPaxPayload = $maxPaxByPayload;

            if ($resolvedAircraft->vip_seats > 0 && $vipPriceVal > 0 && $remPaxPayload > 0) {
                $rawVip = (int) round($resolvedAircraft->vip_seats * $this->singleFlightLoadFactor($vipPriceVal, $ref['vip'], 'vip', (float) $resolvedAirline->reputation));
                $estVip = min($resolvedAircraft->vip_seats, $remPaxPayload, $rawVip);
                $remPaxPayload -= $estVip;
            }
            if ($resolvedAircraft->biz_seats > 0 && $bizPriceVal > 0 && $remPaxPayload > 0) {
                $rawBiz = (int) round($resolvedAircraft->biz_seats * $this->singleFlightLoadFactor($bizPriceVal, $ref['business'], 'business', (float) $resolvedAirline->reputation));
                $estBiz = min($resolvedAircraft->biz_seats, $remPaxPayload, $rawBiz);
                $remPaxPayload -= $estBiz;
            }
            if ($resolvedAircraft->eco_seats > 0 && $ecoPriceVal > 0 && $remPaxPayload > 0) {
                $rawEco = (int) round($resolvedAircraft->eco_seats * $this->singleFlightLoadFactor($ecoPriceVal, $ref['economy'], 'economy', (float) $resolvedAirline->reputation));
                $estEco = min($resolvedAircraft->eco_seats, $remPaxPayload, $rawEco);
            }

            $estLoadFactor = $seatCapTotal > 0
                ? round(min(1.0, ($estEco + $estBiz + $estVip) / $seatCapTotal), 4)
                : 0.0;
        }

        $estPaxRev = $isCargo ? 0 : (int) round(($estEco * $ecoPriceVal) + ($estBiz * $bizPriceVal));
        $estVipRev = $isCargo ? 0 : (int) round($estVip * $vipPriceVal);
        $estCargoRev = $isCargo ? (int) round(($estGenKg * $genCargoVal) + ($estExpKg * $expCargoVal)) : 0;
        $estGross = $estPaxRev + $estVipRev + $estCargoRev;

        // Build transient Flight to compute exact matching real-world cost breakdown via FinanceLedgerService
        $virtualFlight = new Flight([
            'game_match_id' => $match->id,
            'airline_id' => $resolvedAirline->id,
            'airline_airplane_id' => $resolvedAircraft->id,
            'origin_match_airport_id' => $resolvedOrigin->id,
            'destination_match_airport_id' => $resolvedDest->id,
            'flight_type' => $isCargo
                ? FlightTypeEnum::SCHEDULED_CARGO
                : ($serviceTier === FlightSubModeEnum::VIP ? FlightTypeEnum::SCHEDULED_VIP : FlightTypeEnum::SCHEDULED_PASSENGER),
            'flight_mode' => $flightMode,
            'service_tier' => $serviceTier,
            'booked_eco' => $estEco,
            'booked_biz' => $estBiz,
            'booked_vip' => $estVip,
            'booked_general_cargo_kg' => $estGenKg,
            'booked_express_cargo_kg' => $estExpKg,
        ]);
        $virtualFlight->setRelation('airline', $resolvedAirline);
        $virtualFlight->setRelation('airlineAirplane', $resolvedAircraft);

        $costs = $this->finance->calculateFlightCostBreakdown(
            flight: $virtualFlight,
            airplane: $plane,
            origin: $resolvedOrigin,
            destination: $resolvedDest,
            contract: $resolvedContract,
            durationHours: $durationHours,
            distanceKm: (float) $dist,
            fuelBurnKg: $tripFuelKg,
            fuelIndex: (float) $match->global_fuel_index,
        );

        $estTotalCost = (int) $costs['operator_total_cost'];
        $estNetProfit = $estGross - $estTotalCost;

        return [
            // Route & physics info
            'flight_mode' => $flightMode->value,
            'service_tier' => $serviceTier->value,
            'distance_km' => $dist,
            'direct_distance_km' => $directDist,
            'detour_distance_km' => $routePlan['detour_distance_km'],
            'detour_fuel_cost' => $routePlan['detour_fuel_cost'],
            'detour_minutes' => $routePlan['detour_minutes'],
            'is_detoured' => $routePlan['is_detoured'],
            'path_blocked' => $routePlan['path_blocked'],
            'avoided_countries' => $routePlan['avoided_countries'],
            'within_range' => $routePlan['within_range'],
            'range_km' => $routePlan['range_km'],
            'duration_game_minutes' => $durationMins,
            'reference_prices' => $ref,
            'payload_cap_kg' => $payloadCapKg,
            'max_pax_by_payload' => $maxPaxByPayload,
            'fuel_required_kg' => $loadedFuelKg,

            // Canonical Wave 2 demand & revenue estimates
            'est_eco' => $estEco,
            'est_biz' => $estBiz,
            'est_vip' => $estVip,
            'est_gen_kg' => $estGenKg,
            'est_exp_kg' => $estExpKg,
            'est_load_factor' => $estLoadFactor,
            'est_passenger_revenue' => $estPaxRev,
            'est_vip_revenue' => $estVipRev,
            'est_cargo_revenue' => $estCargoRev,
            'est_gross' => $estGross,

            // Canonical Wave 2 real-world itemized costs
            'est_fuel_cost' => $costs['fuel_cost'],
            'est_landing_fee' => $costs['mtow_landing_fee'],
            'est_pax_terminal_fee' => $costs['pax_terminal_fee'],
            'est_cargo_handling_fee' => $costs['cargo_handling_fee'],
            'est_overflight_nav_fee' => $costs['overflight_nav_fee'],
            'est_catering_cost' => $costs['catering_handling_cost'],
            'est_gate_parking_fee' => $costs['gate_parking_fee'],
            'est_crew_cost' => $costs['crew_cost'],
            'est_maintenance_reserve_cost' => $costs['maintenance_reserve_cost'],
            'est_insurance_cost' => $costs['insurance_cost'],
            'est_revenue_share' => 0,
            'est_wet_lease_lessor_covered_cost' => $costs['wet_lease_lessor_covered_cost'],
            'est_total_cost' => $estTotalCost,
            'est_net_profit' => $estNetProfit,

            // Backward-compatible legacy keys for Wave 1/2 Livewire views until Wave 3 UI upgrade
            'est_fuel' => $costs['fuel_cost'],
            'est_landing' => $costs['mtow_landing_fee'],
            'est_service_fee' => $costs['pax_terminal_fee'] + $costs['cargo_handling_fee'] + $costs['overflight_nav_fee'],
            'est_crew' => $costs['crew_cost'],
            'est_net' => $estNetProfit,
        ];
    }

    private function resolveReferencePrices(int $distanceKm): array
    {
        $raw = $this->geo->referencePrices($distanceKm);

        return [
            'economy' => (float) ($raw['economy'] ?? round(45.0 + (0.095 * $distanceKm), 2)),
            'business' => (float) ($raw['business'] ?? round(140.0 + (0.280 * $distanceKm), 2)),
            'vip' => (float) ($raw['vip'] ?? round(380.0 + (0.650 * $distanceKm), 2)),
            // Real-world airfreight reference benchmarks
            'general_cargo' => round(0.55 + (0.00028 * $distanceKm), 2),
            'express_cargo' => round(1.35 + (0.00062 * $distanceKm), 2),
        ];
    }

    private function estimateFuelRequirement(Airplane $plane, float $distanceKm): array
    {
        if (method_exists($this->geo, 'estimateIcaoFuelRequirementKg')) {
            $res = $this->geo->estimateIcaoFuelRequirementKg($plane, $distanceKm);
            if (isset($res['trip_kg'], $res['total_required_kg'])) {
                return $res;
            }
        }

        $burnPerKm = max(0.30, (float) $plane->fuel_burn_kg_per_km);
        $tripKg = (int) ceil($distanceKm * $burnPerKm);
        $contingencyPct = (float) config('game.fuel.contingency_pct', 5.0);
        $contingencyKg = (int) ceil($tripKg * ($contingencyPct / 100.0));
        $alternateKm = (float) config('game.fuel.alternate_default_km', 350);
        $alternateKg = (int) ceil($alternateKm * $burnPerKm);
        $reserveMins = $plane->speed_kmh < 550
            ? (int) config('game.fuel.final_reserve_minutes_prop', 45)
            : (int) config('game.fuel.final_reserve_minutes_jet', 30);
        $holdingRatio = (float) config('game.fuel.holding_burn_ratio', 0.68);
        $finalReserveKg = (int) ceil(($reserveMins / 60.0) * max(250, (int) $plane->speed_kmh) * $burnPerKm * $holdingRatio);
        $taxiKg = (int) ceil(max(120, $plane->mtow_tons * 4.0));
        $totalKg = min(max(1, (int) $plane->max_fuel_kg), $tripKg + $contingencyKg + $alternateKg + $finalReserveKg + $taxiKg);

        return [
            'trip_kg' => $tripKg,
            'contingency_kg' => $contingencyKg,
            'alternate_kg' => $alternateKg,
            'final_reserve_kg' => $finalReserveKg,
            'taxi_kg' => $taxiKg,
            'total_required_kg' => $totalKg,
        ];
    }

    private function maxPayloadKgForFlight(Flight $flight): int
    {
        $plane = $flight->airlineAirplane?->airplane;
        if (! $plane) {
            return 0;
        }

        $loadedFuelKg = (int) ($flight->fuel_loaded_kg ?? 0);
        if ($loadedFuelKg <= 0) {
            $loadedFuelKg = (int) $this->estimateFuelRequirement($plane, (float) max(100, $flight->distance_km))['total_required_kg'];
        }

        return max(0, $plane->maxPayloadAtFuelKg($loadedFuelKg));
    }

    private function remainingPaxPayloadSlots(Flight $flight): int
    {
        $maxPax = (int) floor($this->maxPayloadKgForFlight($flight) / self::PAX_WEIGHT_KG);

        return max(0, $maxPax - $flight->totalPassengers());
    }

    private function remainingCargoPayloadKg(Flight $flight): int
    {
        $aircraftCap = (int) ($flight->airlineAirplane?->effectiveCargoCapacityKg() ?? 0);
        $structuralCap = min($aircraftCap, $this->maxPayloadKgForFlight($flight));

        return max(0, $structuralCap - $flight->totalCargoKg());
    }

    private function localSeasonForAirport(SeasonEnum $northernSeason, MatchAirport $airport): SeasonEnum
    {
        if (! ($airport->airport?->isSouthernHemisphere() ?? false)) {
            return $northernSeason;
        }

        return match ($northernSeason) {
            SeasonEnum::SPRING => SeasonEnum::AUTUMN,
            SeasonEnum::SUMMER => SeasonEnum::WINTER,
            SeasonEnum::AUTUMN => SeasonEnum::SPRING,
            SeasonEnum::WINTER => SeasonEnum::SUMMER,
        };
    }

    private function singleFlightLoadFactor(float $price, float $refPrice, string $segment, float $reputation): float
    {
        $cfg = config("game.competition.segments.{$segment}");
        if ($price <= 0 || $price > $refPrice * (float) $cfg['max_price_ratio']) {
            return 0.0;
        }
        $priceScore = min(1.35, ($refPrice / $price) ** (float) $cfg['beta']);
        $repScore = max(0.1, min(1.0, $reputation / 100.0));
        $raw = (0.65 * $priceScore) + (0.35 * $repScore);

        return max(0.08, min(0.96, $raw * 0.78));
    }

    private function allocatePassengerSegment(
        Collection $flights,
        RouteDemandPool $pool,
        string $segmentKey,
        string $poolField,
        string $priceField,
        string $seatCapField,
        string $bookedField,
        float $refPrice,
        Collection $freqMap,
    ): void {
        $availableDemand = (int) $pool->{$poolField};
        if ($availableDemand <= 0) {
            return;
        }

        $cfg = config("game.competition.segments.{$segmentKey}");
        $lambda = (float) config('game.competition.softmax_lambda', 3.2);
        $walkAway = exp($lambda * (float) config('game.competition.walk_away_utility', 0.42));

        $eligible = [];
        foreach ($flights as $flight) {
            /** @var Flight $flight */
            if ($flight->isCargo()) {
                continue;
            }
            $seatCap = (int) ($flight->airlineAirplane->{$seatCapField} ?? 0);
            $remainingSeats = max(0, $seatCap - (int) $flight->{$bookedField});
            $remainingByPayload = $this->remainingPaxPayloadSlots($flight);
            $remainingCap = min($remainingSeats, $remainingByPayload);
            $price = (float) $flight->{$priceField};

            if ($remainingCap <= 0 || $price <= 0 || $price > $refPrice * (float) $cfg['max_price_ratio']) {
                continue;
            }

            $u = $this->computeUtility($flight, $segmentKey, $price, $refPrice, $freqMap);
            $eligible[$flight->id] = [
                'flight' => $flight,
                'cap' => $remainingCap,
                'exp_u' => exp($lambda * $u),
            ];
        }

        if (empty($eligible)) {
            return;
        }

        $totalBooked = 0;
        $poolLeft = $availableDemand;
        for ($pass = 0; $pass < 3 && $poolLeft > 0 && ! empty($eligible); $pass++) {
            $sumExp = $walkAway;
            foreach ($eligible as $e) {
                $sumExp += $e['exp_u'];
            }

            $nextEligible = [];
            $allocatedThisPass = 0;
            $spilloverThisPass = 0;
            foreach ($eligible as $id => $e) {
                $share = $e['exp_u'] / $sumExp;
                $want = (int) floor($poolLeft * $share);
                if ($want === 0 && $share > 0.08 && $poolLeft > 0) {
                    $want = 1;
                }
                $assigned = min($want, $e['cap'], $poolLeft - $allocatedThisPass);
                if ($assigned > 0) {
                    $e['flight']->{$bookedField} += $assigned;
                    $e['cap'] -= $assigned;
                    $allocatedThisPass += $assigned;
                    $totalBooked += $assigned;
                }
                if ($want > $assigned) {
                    $spilloverThisPass += ($want - $assigned);
                }
                if ($e['cap'] > 0) {
                    $nextEligible[$id] = $e;
                }
            }

            // Only excess demand spilled over from capacity-capped flights re-enters the next pass;
            // passengers who chose walk-away remain unbooked so overpriced flights drop Load Factor realistically!
            $poolLeft = min($availableDemand - $totalBooked, $spilloverThisPass);
            $eligible = $nextEligible;
            if ($allocatedThisPass === 0 || $poolLeft <= 0) {
                break;
            }
        }

        $pool->{$poolField} = max(0, $availableDemand - $totalBooked);
    }

    private function allocateCargoSegments(Collection $flights, RouteDemandPool $pool, array $ref, Collection $freqMap): void
    {
        // High-margin Express / Perishable Cargo allocates FIRST into dedicated freighters
        $this->allocateSingleCargoType($flights, $pool, 'express_cargo', 'express_cargo_kg', 'express_cargo_rate', 'booked_express_cargo_kg', $ref['express_cargo'], $freqMap);
        // General / Bulk Tonnage fills remaining freighter payload capacity
        $this->allocateSingleCargoType($flights, $pool, 'general_cargo', 'general_cargo_kg', 'general_cargo_rate', 'booked_general_cargo_kg', $ref['general_cargo'], $freqMap);
    }

    private function allocateSingleCargoType(
        Collection $flights,
        RouteDemandPool $pool,
        string $segmentKey,
        string $poolField,
        string $rateField,
        string $bookedField,
        float $refRate,
        Collection $freqMap,
    ): void {
        $availableKg = (int) $pool->{$poolField};
        if ($availableKg <= 0) {
            return;
        }

        $cfg = config("game.competition.segments.{$segmentKey}");
        $lambda = (float) config('game.competition.softmax_lambda', 3.2);
        $walkAway = exp($lambda * (float) config('game.competition.walk_away_utility', 0.42));

        $eligible = [];
        foreach ($flights as $flight) {
            /** @var Flight $flight */
            if (! $flight->isCargo()) {
                continue;
            }
            $remainingKg = $this->remainingCargoPayloadKg($flight);
            $rate = (float) $flight->{$rateField};

            if ($remainingKg < 100 || $rate <= 0 || $rate > $refRate * (float) $cfg['max_price_ratio']) {
                continue;
            }

            $u = $this->computeUtility($flight, $segmentKey, $rate, $refRate, $freqMap);
            $eligible[$flight->id] = [
                'flight' => $flight,
                'cap' => $remainingKg,
                'exp_u' => exp($lambda * $u),
            ];
        }

        if (empty($eligible)) {
            return;
        }

        $totalLoaded = 0;
        $kgLeft = $availableKg;
        for ($pass = 0; $pass < 3 && $kgLeft >= 100 && ! empty($eligible); $pass++) {
            $sumExp = $walkAway;
            foreach ($eligible as $e) {
                $sumExp += $e['exp_u'];
            }

            $nextEligible = [];
            $passLoaded = 0;
            $spilloverKg = 0;
            foreach ($eligible as $id => $e) {
                $share = $e['exp_u'] / $sumExp;
                $wantKg = (int) round(($kgLeft * $share) / 50) * 50;
                $assigned = min($wantKg, $e['cap'], $kgLeft - $passLoaded);
                if ($assigned > 0) {
                    $e['flight']->{$bookedField} += $assigned;
                    $e['cap'] -= $assigned;
                    $passLoaded += $assigned;
                    $totalLoaded += $assigned;
                }
                if ($wantKg > $assigned) {
                    $spilloverKg += ($wantKg - $assigned);
                }
                if ($e['cap'] >= 100) {
                    $nextEligible[$id] = $e;
                }
            }
            $kgLeft = min($availableKg - $totalLoaded, $spilloverKg);
            $eligible = $nextEligible;
            if ($passLoaded === 0 || $kgLeft < 100) {
                break;
            }
        }

        $pool->{$poolField} = max(0, $availableKg - $totalLoaded);
    }

    /**
     * Synthesizes 1-stop connecting itineraries (A -> Hub -> B) with strict 2-mode separation:
     * - PASSENGER legs connect ONLY to PASSENGER legs (boosted by passenger_terminal_level).
     * - CARGO legs connect ONLY to CARGO legs (boosted by cargo_terminal_level).
     * - Connecting wave window uses real game-time minutes (45..240 game mins) scaled by effectiveTimeScale().
     *
     * @param  Collection<string, RouteDemandPool>  $poolsByCorridor
     */
    private function allocateOneStopTransit(GameMatch $match, Collection $boarding, array $scheduledTypes, Collection $poolsByCorridor): void
    {
        $timeScale = max(0.0167, (float) $match->effectiveTimeScale());
        $now = now();
        // Convert realistic 45..240 game-minute connecting hub wave via effectiveTimeScale()
        // (lower grace = 45 game mins back for active boarding flights; upper cap = 240 game mins ahead)
        $minWindowRealSec = max(2, (int) round((45.0 * 60.0) / $timeScale));
        $maxWindowRealSec = max($minWindowRealSec + 10, (int) round((240.0 * 60.0) / $timeScale));

        $connectingOut = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.ownerAirline', 'destinationAirport'])
            ->whereIn('status', [FlightStatusEnum::SCHEDULED, FlightStatusEnum::BOARDING])
            ->whereIn('flight_type', $scheduledTypes)
            ->whereBetween('departed_at', [$now->copy()->subSeconds($minWindowRealSec), $now->copy()->addSeconds($maxWindowRealSec)])
            ->get()
            ->groupBy('origin_match_airport_id');

        foreach ($boarding as $leg1) {
            /** @var Flight $leg1 */
            $hub = $leg1->destinationAirport;
            if (! $hub) {
                continue;
            }

            /** @var Collection|null $outLegs */
            $outLegs = $connectingOut->get($hub->id);
            if (! $outLegs || $outLegs->isEmpty()) {
                continue;
            }

            $leg1IsCargo = $leg1->isCargo();

            // Strict terminal separation for connecting hub throughput
            $paxTransitMult = (float) config("game.airport_modules.passenger_terminal.{$hub->passenger_terminal_level}.pax_multiplier", 1.0);
            $cargoTransitMult = (float) config("game.airport_modules.cargo_terminal.{$hub->cargo_terminal_level}.cargo_multiplier", 1.0);

            foreach ($outLegs as $leg2) {
                /** @var Flight $leg2 */
                if ($leg2->destination_match_airport_id === $leg1->origin_match_airport_id) {
                    continue;
                }

                // Strict 2-mode check: never mix passenger and cargo connecting legs!
                if ($leg2->isCargo() !== $leg1IsCargo) {
                    continue;
                }

                $sameAirline = $leg1->airline_id === $leg2->airline_id;
                $codeshare = $leg1->airline->alliance_id !== null
                    && $leg1->airline->alliance_id === $leg2->airline->alliance_id;

                if (! $sameAirline && ! $codeshare) {
                    continue;
                }

                /** @var RouteDemandPool|null $pool */
                $pool = $poolsByCorridor->get("{$leg1->origin_match_airport_id}:{$leg2->destination_match_airport_id}");

                if (! $pool) {
                    continue;
                }

                if (! $leg1IsCargo) {
                    if ($pool->economy_pax < 5 || $leg1->eco_price <= 0 || $leg2->eco_price <= 0) {
                        continue;
                    }

                    $cap1 = min(
                        max(0, $leg1->airlineAirplane->eco_seats - $leg1->booked_eco),
                        $this->remainingPaxPayloadSlots($leg1)
                    );
                    $cap2 = min(
                        max(0, $leg2->airlineAirplane->eco_seats - $leg2->booked_eco),
                        $this->remainingPaxPayloadSlots($leg2)
                    );
                    $transitPax = min($cap1, $cap2, (int) round($pool->economy_pax * 0.14 * $paxTransitMult));

                    if ($transitPax > 0) {
                        $leg1->booked_eco += $transitPax;
                        $leg1->transit_pax += $transitPax;
                        $leg2->booked_eco += $transitPax;
                        $leg2->transit_pax += $transitPax;
                        $pool->economy_pax = max(0, (int) $pool->economy_pax - $transitPax);
                        $pool->last_regenerated_game_min = (int) $match->game_clock_minutes;
                        $pool->save();

                        $transitFee = (int) round($transitPax * ($hub->default_transit_fee_per_pax ?: config('game.neutral_airport.transit_fee_per_pax', 28)));
                        if ($hub->ownerAirline && $hub->owner_airline_id !== $leg1->airline_id && $transitFee > 0) {
                            $this->finance->transferOperational(
                                $leg1->airline,
                                $hub->ownerAirline,
                                $transitFee,
                                'transit_hub_fee',
                                "کارمزد ترانزیت {$transitPax} مسافر از هاب {$hub->airport->iata_code}"
                            );
                            $leg1->transit_fee_cost += $transitFee;
                        }
                        $leg2->save();
                        if ($inMemLeg2 = $boarding->firstWhere('id', $leg2->id)) {
                            $inMemLeg2->booked_eco = $leg2->booked_eco;
                            $inMemLeg2->transit_pax = $leg2->transit_pax;
                        }
                    }
                } else {
                    if ($pool->general_cargo_kg < 500 || $leg1->general_cargo_rate <= 0 || $leg2->general_cargo_rate <= 0) {
                        continue;
                    }

                    $cCap1 = $this->remainingCargoPayloadKg($leg1);
                    $cCap2 = $this->remainingCargoPayloadKg($leg2);
                    $transitKg = min($cCap1, $cCap2, (int) round($pool->general_cargo_kg * 0.12 * $cargoTransitMult));

                    if ($transitKg >= 200) {
                        $leg1->booked_general_cargo_kg += $transitKg;
                        $leg1->transit_cargo_kg += $transitKg;
                        $leg2->booked_general_cargo_kg += $transitKg;
                        $leg2->transit_cargo_kg += $transitKg;
                        $pool->general_cargo_kg = max(0, (int) $pool->general_cargo_kg - $transitKg);
                        $pool->last_regenerated_game_min = (int) $match->game_clock_minutes;
                        $pool->save();

                        $tons = $transitKg / 1000.0;
                        $cargoTransitFee = (int) round($tons * ($hub->cargo_handling_fee ?: config('game.neutral_airport.transit_fee_per_ton', 95)));
                        if ($hub->ownerAirline && $hub->owner_airline_id !== $leg1->airline_id && $cargoTransitFee > 0) {
                            $this->finance->transferOperational(
                                $leg1->airline,
                                $hub->ownerAirline,
                                $cargoTransitFee,
                                'transit_hub_fee',
                                sprintf('کارمزد ترانزیت %.1f تن بار از هاب %s', $tons, $hub->airport->iata_code)
                            );
                            $leg1->transit_fee_cost += $cargoTransitFee;
                        }
                        $leg2->save();
                        if ($inMemLeg2 = $boarding->firstWhere('id', $leg2->id)) {
                            $inMemLeg2->booked_general_cargo_kg = $leg2->booked_general_cargo_kg;
                            $inMemLeg2->transit_cargo_kg = $leg2->transit_cargo_kg;
                        }
                    }
                }
            }
        }
    }

    /**
     * Persists all changed RouteDemandPool rows in a single batched SQL CASE UPDATE statement
     * (eliminates 300-380 individual per-row UPDATE queries every tick!).
     *
     * @param  array<int, array{economy_pax: int, business_pax: int, vip_pax: int, general_cargo_kg: int, express_cargo_kg: int}>  $dirtyUpdates
     */
    private function batchUpdateDemandPools(array $dirtyUpdates, int $gameClockMinutes): void
    {
        $nowStr = now()->toDateTimeString();

        foreach (array_chunk($dirtyUpdates, 400, true) as $chunk) {
            $ecoCases = [];
            $bizCases = [];
            $vipCases = [];
            $genCases = [];
            $expCases = [];
            $ecoBindings = [];
            $bizBindings = [];
            $vipBindings = [];
            $genBindings = [];
            $expBindings = [];
            $ids = [];

            foreach ($chunk as $id => $vals) {
                $ecoCases[] = 'WHEN ? THEN ?';
                $ecoBindings[] = $id;
                $ecoBindings[] = $vals['economy_pax'];

                $bizCases[] = 'WHEN ? THEN ?';
                $bizBindings[] = $id;
                $bizBindings[] = $vals['business_pax'];

                $vipCases[] = 'WHEN ? THEN ?';
                $vipBindings[] = $id;
                $vipBindings[] = $vals['vip_pax'];

                $genCases[] = 'WHEN ? THEN ?';
                $genBindings[] = $id;
                $genBindings[] = $vals['general_cargo_kg'];

                $expCases[] = 'WHEN ? THEN ?';
                $expBindings[] = $id;
                $expBindings[] = $vals['express_cargo_kg'];

                $ids[] = $id;
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'UPDATE route_demand_pools SET '
                .'economy_pax = CASE id '.implode(' ', $ecoCases).' END, '
                .'business_pax = CASE id '.implode(' ', $bizCases).' END, '
                .'vip_pax = CASE id '.implode(' ', $vipCases).' END, '
                .'general_cargo_kg = CASE id '.implode(' ', $genCases).' END, '
                .'express_cargo_kg = CASE id '.implode(' ', $expCases).' END, '
                .'last_regenerated_game_min = ?, updated_at = ? '
                .'WHERE id IN ('.$placeholders.')';

            DB::update($sql, array_merge(
                $ecoBindings,
                $bizBindings,
                $vipBindings,
                $genBindings,
                $expBindings,
                [$gameClockMinutes, $nowStr],
                $ids
            ));
        }
    }

    /**
     * Multi-attribute utility function with strict terminal separation:
     * - Cargo segments use ONLY cargo_terminal (cold chain & mechanized handling).
     * - Passenger segments use ONLY passenger_terminal (lounges & pax terminal quality).
     */
    private function computeUtility(Flight $flight, string $segmentKey, float $price, float $refPrice, Collection $freqMap): float
    {
        $cfg = config("game.competition.segments.{$segmentKey}");
        $w = $cfg['weights'];
        $beta = (float) $cfg['beta'];

        $priceScore = min(1.45, ($refPrice / max(0.01, $price)) ** $beta);

        $plane = $flight->airlineAirplane->airplane;
        $layoutCfg = config("game.cabin_layouts.{$flight->airlineAirplane->cabin_layout->value}", ['comfort_delta' => 0]);
        $isCargoSeg = $segmentKey === 'express_cargo' || $segmentKey === 'general_cargo';

        if ($isCargoSeg) {
            $coldOrig = (float) config("game.airport_modules.cargo_terminal.{$flight->originAirport->cargo_terminal_level}.cold_score", 0.25);
            $coldDest = (float) config("game.airport_modules.cargo_terminal.{$flight->destinationAirport->cargo_terminal_level}.cold_score", 0.25);
            $qualityScore = ($coldOrig + $coldDest) / 2.0;

            // Airport score for cargo comes strictly from cargo_terminal levels (never passenger_terminal!)
            $cargoBonusOrig = max(0.0, ($flight->originAirport->cargo_terminal_level - 1) * 0.14);
            $cargoBonusDest = max(0.0, ($flight->destinationAirport->cargo_terminal_level - 1) * 0.14);
            $airportScore = min(1.0, 0.50 + $cargoBonusOrig + $cargoBonusDest);
        } else {
            $baseComfort = max(30, min(100, $plane->comfort_rating + (int) ($layoutCfg['comfort_delta'] ?? 0)));
            if (($plane->isPrivateJet() || $flight->airlineAirplane->cabin_layout->isVipOnly()) && $segmentKey === 'vip') {
                $baseComfort = min(100, $baseComfort + 15);
            }
            $qualityScore = $baseComfort / 100.0;

            // Airport score for passengers comes strictly from passenger_terminal levels (never cargo_terminal!)
            $apBonusOrig = (float) config("game.airport_modules.passenger_terminal.{$flight->originAirport->passenger_terminal_level}.score_bonus", 0.0);
            $apBonusDest = (float) config("game.airport_modules.passenger_terminal.{$flight->destinationAirport->passenger_terminal_level}.score_bonus", 0.0);
            $airportScore = min(1.0, 0.50 + $apBonusOrig + $apBonusDest);
        }

        // Condition penalty below 70% reduces perceived reliability/quality
        if ($flight->airlineAirplane->condition < 70) {
            $qualityScore *= max(0.55, $flight->airlineAirplane->condition / 70.0);
        }

        $repScore = max(0.1, min(1.0, $flight->airline->reputation / 100.0));
        $speedScore = min(1.45, $plane->speed_kmh / 950.0);

        $freqKey = "{$flight->airline_id}:{$flight->origin_match_airport_id}:{$flight->destination_match_airport_id}";
        $recentCount = (int) ($freqMap->get($freqKey)->cnt ?? 1);
        $freqScore = min(1.0, $recentCount / 4.0);

        return ($w['price'] * $priceScore)
            + ($w['quality'] * $qualityScore)
            + ($w['reputation'] * $repScore)
            + ($w['speed'] * $speedScore)
            + ($w['frequency'] * $freqScore)
            + ($w['airport'] * $airportScore);
    }
}
