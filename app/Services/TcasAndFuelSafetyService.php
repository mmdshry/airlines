<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\MatchEventTypeEnum;
use App\Models\Airplane;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TcasAndFuelSafetyService
{
    private const KM_TO_NM = 0.539957;

    public function __construct(
        private readonly AirspaceRoutingService $airspace,
        private readonly TrajectoryEvaluator $evaluator,
        private readonly FinanceLedgerService $finance,
        private readonly AtcRadioService $atc,
        private readonly RunwayGeometryService $runways,
        private readonly GeoCalculator $geo,
        private readonly WeatherAndWindService $weather,
    ) {}

    /**
     * Computes real-world ICAO Annex 6 fuel plan:
     * Trip Fuel + 5% Contingency + Alternate Fuel (default 350 km) + Final Reserve (30m jet / 45m prop) + Taxi
     * plus optional extra captain reserve. Zero artificial 1.2 kg/km floor!
     *
     * @return array{
     *     trip_kg: int,
     *     contingency_kg: int,
     *     alternate_kg: int,
     *     final_reserve_kg: int,
     *     taxi_kg: int,
     *     extra_captain_kg: int,
     *     total_required_kg: int,
     *     max_fuel_kg: int
     * }
     */
    public function calculateIcaoFuelPlan(
        int $distanceKm,
        Airplane $airplane,
        float $windComponentKts = 0.0,
        int $payloadKg = 0,
        ?int $reservePct = null,
    ): array {
        $altKm = (float) config('game.fuel.alternate_default_km', 350);
        $icao = null;

        try {
            if (method_exists($this->geo, 'estimateIcaoFuelRequirementKg')) {
                $icao = $this->geo->estimateIcaoFuelRequirementKg($airplane, (float) $distanceKm, $altKm, $windComponentKts, $payloadKg);
            }
        } catch (\Throwable) {
            $icao = null;
        }

        if (! is_array($icao) || ! isset($icao['trip_kg'])) {
            $burnPerKm = max(0.15, (float) $airplane->fuel_burn_kg_per_km);
            $speedKts = max(120.0, ((float) $airplane->speed_kmh) * self::KM_TO_NM);
            $gsKts = max(90.0, $speedKts + $windComponentKts);
            $windRatio = max(0.75, min(1.45, $speedKts / $gsKts));

            $tripKg = (int) ceil(max(50.0, $distanceKm * $burnPerKm * $windRatio));
            $contPct = (float) config('game.fuel.contingency_pct', 5.0);
            $contingencyKg = (int) ceil($tripKg * ($contPct / 100.0));
            $alternateKg = (int) ceil(min($altKm, max(120.0, $distanceKm * 0.45)) * $burnPerKm);

            $isProp = $airplane->cruise_altitude_ft <= 26000 || $airplane->speed_kmh < 560;
            $finalMin = $isProp
                ? (int) config('game.fuel.final_reserve_minutes_prop', 45)
                : (int) config('game.fuel.final_reserve_minutes_jet', 30);
            $holdRatio = (float) config('game.fuel.holding_burn_ratio', 0.68);
            $burnPerMin = ($airplane->speed_kmh / 60.0) * $burnPerKm * $holdRatio;
            $finalReserveKg = (int) ceil(max(80.0, $burnPerMin * $finalMin));
            $taxiKg = (int) ceil(max(30.0, $burnPerMin * 8.0));

            $icao = [
                'trip_kg' => $tripKg,
                'contingency_kg' => $contingencyKg,
                'alternate_kg' => $alternateKg,
                'final_reserve_kg' => $finalReserveKg,
                'taxi_kg' => $taxiKg,
                'total_required_kg' => $tripKg + $contingencyKg + $alternateKg + $finalReserveKg + $taxiKg,
            ];
        }

        // Extra captain fuel buffer if player selects higher reserve preset (15% / 25% vs baseline 10%)
        $extraPct = $reservePct !== null ? max(0, $reservePct - 10) : 0;
        $extraCaptainKg = $extraPct > 0 ? (int) ceil(((int) $icao['trip_kg']) * ($extraPct / 100.0)) : 0;
        $rawTotal = (int) $icao['total_required_kg'] + $extraCaptainKg;
        $maxFuelKg = (int) ($airplane->max_fuel_kg ?: 0);
        $totalLoaded = $maxFuelKg > 0 ? min($maxFuelKg, $rawTotal) : $rawTotal;

        return [
            'trip_kg' => (int) $icao['trip_kg'],
            'contingency_kg' => (int) $icao['contingency_kg'],
            'alternate_kg' => (int) $icao['alternate_kg'],
            'final_reserve_kg' => (int) $icao['final_reserve_kg'],
            'taxi_kg' => (int) ($icao['taxi_kg'] ?? 0),
            'extra_captain_kg' => $extraCaptainKg,
            'total_required_kg' => $totalLoaded,
            'max_fuel_kg' => $maxFuelKg,
        ];
    }

    /**
     * Computes total fuel loaded (kg) before departure using real ICAO formula (Trip + 5% Cont + Alt + 30/45m Final).
     */
    public function calculateLoadedFuelKg(
        int $distanceKm,
        Airplane $airplane,
        int $reservePct = 15,
        float $windComponentKts = 0.0,
        int $payloadKg = 0,
    ): int {
        $allowed = array_unique(array_merge(
            config('game.fuel.allowed_reserve_pcts', [10, 15, 25]),
            [10, 15, 25, 35]
        ));
        if (! in_array($reservePct, $allowed, true)) {
            $reservePct = (int) config('game.fuel.default_reserve_pct', 15);
        }

        $plan = $this->calculateIcaoFuelPlan($distanceKm, $airplane, $windComponentKts, $payloadKg, $reservePct);

        return max(120, (int) $plan['total_required_kg']);
    }

    /**
     * Computes smooth live onboard fuel telemetry (remaining kg, %, endurance minutes, final reserve margin, MAYDAY flag).
     *
     * @return array{
     *     loaded_kg: int,
     *     burned_kg: int,
     *     remaining_kg: int,
     *     remaining_pct: float,
     *     burn_kg_per_min: float,
     *     endurance_game_minutes: int,
     *     reserve_pct: int,
     *     final_reserve_kg: int,
     *     fuel_needed_to_dest_kg: int,
     *     is_minimum_fuel: bool,
     *     is_low: bool,
     *     is_mayday: bool
     * }
     */
    public function computeLiveFuelState(Flight $flight, ?Carbon $at = null): array
    {
        $flight->loadMissing(['airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport']);
        $plane = $flight->airlineAirplane?->airplane;
        $burnPerKm = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: ($plane?->fuel_burn_kg_per_km ?? 3.0)));
        $reservePct = (int) ($flight->fuel_reserve_pct ?: config('game.fuel.default_reserve_pct', 15));

        $loadedKg = (int) $flight->fuel_loaded_kg;
        if ($loadedKg <= 0 && $plane) {
            $loadedKg = $this->calculateLoadedFuelKg(
                max(100, (int) ($flight->direct_distance_km ?: $flight->distance_km)),
                $plane,
                $reservePct,
                (float) $flight->wind_component_kts
            );
        }
        $loadedKg = max(200, $loadedKg);

        $now = $at ?? now();
        $condition = (float) ($flight->airlineAirplane?->condition ?? 100.0);
        $leakThreshold = (float) config('game.fuel.neglect_leak_condition_threshold', 25.0);

        // Realistic fuel burn multipliers: neglect leak, emergency degradation, wind, holding
        $burnMult = $condition < $leakThreshold ? 1.35 : 1.0;
        if ($flight->emergency_type === EmergencyTypeEnum::ENGINE_FAILURE) {
            $burnMult *= (float) config('game.emergency.engine_failure_fuel_factor', 1.24);
        } elseif ($flight->emergency_type === EmergencyTypeEnum::CABIN_DEPRESSURIZATION) {
            $burnMult *= (float) config('game.emergency.depressurization_fuel_factor', 1.35);
        }

        $speedKmh = max(180, (int) ($plane?->speed_kmh ?? 820));
        $speedKts = $speedKmh * self::KM_TO_NM;
        $windKts = (float) $flight->wind_component_kts;
        $gsKts = max(90.0, $speedKts + $windKts);
        $windBurnRatio = max(0.78, min(1.40, $speedKts / $gsKts));
        $effectiveBurnPerKm = $burnPerKm * $burnMult * $windBurnRatio;

        $livePos = $this->evaluateLiveState($flight, $now);
        $burnedKg = (int) $flight->fuel_extra_burned_kg;
        $remainingKm = (float) ($livePos['remaining_km'] ?? 0.0);

        if ($flight->status?->isActiveAirborne()) {
            $flownKm = (float) ($livePos['flown_km'] ?? 0.0);
            $burnedKg += (int) round($flownKm * $effectiveBurnPerKm);
        } elseif (in_array($flight->status, [
            FlightStatusEnum::OFFBOARDING,
            FlightStatusEnum::LANDED,
            FlightStatusEnum::EMERGENCY_LANDED,
            FlightStatusEnum::DIVERTED,
        ], true)) {
            $completedKm = max((float) ($livePos['flown_km'] ?? 0.0), (float) $flight->distance_km);
            $burnedKg += (int) round($completedKm * $effectiveBurnPerKm);
            $remainingKm = 0.0;
        } elseif ($flight->taxi_out_at && $now->gte($flight->taxi_out_at)) {
            $burnedKg += (int) round($burnPerKm * 8.0);
        }

        $remainingKg = max(0, $loadedKg - $burnedKg);
        $remainingPct = round(max(0.0, min(100.0, ($remainingKg / $loadedKg) * 100.0)), 1);

        $isProp = $plane && ($plane->cruise_altitude_ft <= 26000 || $plane->speed_kmh < 560);
        $finalMin = $isProp
            ? (int) config('game.fuel.final_reserve_minutes_prop', 45)
            : (int) config('game.fuel.final_reserve_minutes_jet', 30);
        $holdRatio = (float) config('game.fuel.holding_burn_ratio', 0.68);

        $burnKgPerMin = max(0.5, round(($speedKmh / 60.0) * $burnPerKm * $burnMult, 2));
        $holdingBurnKgPerMin = max(0.35, $burnKgPerMin * $holdRatio);
        $finalReserveKg = (int) ceil(max(60.0, $holdingBurnKgPerMin * $finalMin));
        $fuelNeededToDestKg = (int) ceil($remainingKm * $effectiveBurnPerKm);
        $predictedLandingFuelKg = $remainingKg - $fuelNeededToDestKg;
        $enduranceMins = (int) floor($remainingKg / $holdingBurnKgPerMin);

        $maydayThresholdPct = (float) config('game.fuel.mayday_threshold_pct', 8.0);
        $isAirborneNow = $flight->status?->isActiveAirborne() ?? false;

        $criticalHoldMins = $isProp ? 25 : 18;
        $isMayday = $remainingKg <= 0
            || ($isAirborneNow && $remainingKm > 15 && $predictedLandingFuelKg < $finalReserveKg)
            || ($isAirborneNow && $remainingKm > 20 && $enduranceMins <= $criticalHoldMins)
            || ($isAirborneNow && $remainingKm > 20 && $remainingPct <= $maydayThresholdPct && $predictedLandingFuelKg < (int) round($finalReserveKg * 1.15));

        $isMinFuel = $isMayday
            || ($isAirborneNow && $remainingKm > 25 && $predictedLandingFuelKg < (int) round($finalReserveKg * 1.35));

        return [
            'loaded_kg' => $loadedKg,
            'burned_kg' => min($loadedKg, $burnedKg),
            'remaining_kg' => $remainingKg,
            'remaining_pct' => $remainingPct,
            'burn_kg_per_min' => $burnKgPerMin,
            'endurance_game_minutes' => $enduranceMins,
            'reserve_pct' => $reservePct,
            'final_reserve_kg' => $finalReserveKg,
            'fuel_needed_to_dest_kg' => $fuelNeededToDestKg,
            'is_minimum_fuel' => $isMinFuel,
            'is_low' => $isMinFuel || $remainingPct <= 18.0,
            'is_mayday' => $isMayday,
        ];
    }

    /**
     * Monitors all airborne flights for proactive MINIMUM FUEL / MAYDAY FUEL diversion BEFORE 0 kg,
     * and handles Fuel Exhaustion Crash ONLY if tanks genuinely hit 0 kg!
     */
    public function processFuelMonitoring(GameMatch $match): void
    {
        $airborne = $match->flights()
            ->with([
                'airlineAirplane.airplane',
                'originAirport.airport',
                'destinationAirport.airport',
            ])
            ->whereIn('status', [
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
            ])
            ->get();

        foreach ($airborne as $flight) {
            if ($flight->fuel_loaded_kg <= 0) {
                continue;
            }

            $fuel = $this->computeLiveFuelState($flight);

            if ($fuel['remaining_kg'] <= 0) {
                $this->crashFlight(
                    $flight,
                    'fuel_exhaustion',
                    "اتمام کامل سوخت پرواز {$flight->flight_number} در آسمان (باک خالی شد)"
                );

                continue;
            }

            if ($fuel['is_mayday']) {
                if ($flight->squawk_code !== '7700') {
                    $flight->update(['squawk_code' => '7700']);
                }
                $this->atc->emitMaydayFuel($flight, $fuel['remaining_kg'], (int) round($fuel['remaining_pct']));
            }

            // Proactive pre-crash diversion trigger BEFORE tanks run dry!
            if ($fuel['is_minimum_fuel'] || $fuel['is_mayday']) {
                try {
                    app(EmergencyDiversionService::class)->triggerFuelEmergencyIfNeeded($flight, $fuel);
                } catch (\Throwable) {
                    // Fail-safe: never stall fuel monitoring tick
                }
            }
        }
    }

    /**
     * Real ICAO/FAA TCAS II Separation Monitor:
     * - Envelope: 5.0 NM / 1000 ft RA, 0.35 NM / 200 ft Mid-Air Collision.
     * - Smooth tcas_target_alt_ft ramp at ±2000 fpm (NO 90,000 fpm instant altitude teleport!).
     * - Automatic "Clear of Conflict" recovery at ±1000 fpm back to cleared_cruise_alt_ft once separation restores!
     */
    public function processTcasAndCollisions(GameMatch $match, float $deltaGameMinutes = 1.0): void
    {
        $airborne = $match->flights()
            ->with(['airlineAirplane.airplane'])
            ->whereIn('status', [
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
            ])
            ->get();

        if ($airborne->isEmpty()) {
            return;
        }

        $cfg = config('game.tcas', []);
        $raHorizNm = (float) ($cfg['ra_horizontal_nm'] ?? 5.0);
        $raVertFt = (int) ($cfg['ra_vertical_ft'] ?? 1000);
        $colHorizNm = (float) ($cfg['collision_horizontal_nm'] ?? 0.35);
        $colVertFt = (int) ($cfg['collision_vertical_ft'] ?? 200);
        $raFpm = (int) ($cfg['ra_climb_descent_fpm'] ?? 2000);
        $recoveryFpm = (int) ($cfg['clear_of_conflict_recovery_fpm'] ?? 1000);
        $deltaFt = (int) ($cfg['ra_altitude_delta_ft'] ?? 1000);
        $avionicsFailCond = (float) ($cfg['avionics_fail_condition'] ?? 30.0);
        $visualSecs = (int) ($cfg['alert_visual_seconds'] ?? 25);

        $now = now();
        $stepMins = max(0.15, min(2.0, $deltaGameMinutes));

        // Phase 1: Smooth altitude ramp toward tcas_target_alt_ft OR "Clear of Conflict" recovery!
        foreach ($airborne as $fl) {
            $baseAlt = (int) (($fl->cleared_cruise_alt_ft ?: $fl->assigned_cruise_alt_ft) ?: ($fl->airlineAirplane?->airplane?->cruise_altitude_ft ?? 35000));
            $currentOffset = (int) $fl->tcas_altitude_offset_ft;
            $currentAlt = $baseAlt + $currentOffset;

            if ($fl->tcas_target_alt_ft !== null && $fl->tcas_alert_until?->isFuture()) {
                // Active RA: ramp smoothly at ±raFpm (2000 fpm), capped per step
                $targetAlt = (int) $fl->tcas_target_alt_ft;
                $diff = $targetAlt - $currentAlt;
                if ($diff !== 0) {
                    $maxMove = max(100, min($deltaFt, (int) round($raFpm * $stepMins)));
                    $step = $diff > 0 ? min($diff, $maxMove) : max($diff, -$maxMove);
                    $newOffset = max(-3000, min(3000, $currentOffset + $step));
                    $fl->update([
                        'tcas_altitude_offset_ft' => $newOffset,
                        'live_vs_fpm' => $step > 0 ? $raFpm : -$raFpm,
                    ]);
                }
            } elseif ($currentOffset !== 0 || $fl->tcas_target_alt_ft !== null) {
                // Conflict expired: check if we are genuinely clear of the conflicting flight before recovering
                $stillConflicted = false;
                if ($fl->tcas_conflict_flight_id) {
                    $other = $airborne->firstWhere('id', $fl->tcas_conflict_flight_id);
                    if ($other) {
                        $pA = $this->evaluateLiveState($fl, $now);
                        $pB = $this->evaluateLiveState($other, $now);
                        $distNm = $this->airspace->geodesicDistanceKm($pA['lat'], $pA['lng'], $pB['lat'], $pB['lng']) * self::KM_TO_NM;
                        if ($distNm <= ($raHorizNm * 1.4)) {
                            $stillConflicted = true;
                        }
                    }
                }

                if ($stillConflicted) {
                    $fl->update(['tcas_alert_until' => $now->copy()->addSeconds(10)]);
                } elseif ($currentOffset !== 0) {
                    $maxRec = max(100, min(1000, (int) round($recoveryFpm * $stepMins)));
                    $step = $currentOffset > 0 ? -min($currentOffset, $maxRec) : min(abs($currentOffset), $maxRec);
                    $newOffset = $currentOffset + $step;
                    $updates = [
                        'tcas_altitude_offset_ft' => $newOffset,
                        'live_vs_fpm' => $newOffset === 0 ? 0 : ($step > 0 ? $recoveryFpm : -$recoveryFpm),
                    ];
                    if ($newOffset === 0) {
                        $updates['tcas_target_alt_ft'] = null;
                        $updates['tcas_conflict_flight_id'] = null;
                        $updates['tcas_alert_until'] = null;
                        $this->atc->emitTcasClearOfConflict($fl, (int) round($baseAlt / 100));
                    }
                    $fl->update($updates);
                } else {
                    $fl->update([
                        'tcas_target_alt_ft' => null,
                        'tcas_conflict_flight_id' => null,
                        'tcas_alert_until' => null,
                    ]);
                }
            }
        }

        if ($airborne->count() < 2) {
            return;
        }

        // Phase 2: Collect true 3D live positions via TrajectoryEvaluator
        $groundPhases = ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING'];
        $positions = [];

        foreach ($airborne as $fl) {
            $pos = $this->evaluateLiveState($fl, $now);
            $phase = strtoupper((string) ($pos['phase'] ?? ''));
            if (in_array($phase, $groundPhases, true)) {
                continue;
            }

            $baseAlt = (int) (($fl->cleared_cruise_alt_ft ?: $fl->assigned_cruise_alt_ft) ?: ($fl->airlineAirplane?->airplane?->cruise_altitude_ft ?? 35000));
            $altFt = isset($pos['alt_ft']) && (int) $pos['alt_ft'] > 0
                ? (int) $pos['alt_ft']
                : $this->estimateCurrentAltitudeFt((float) ($pos['progress'] ?? 0.5), $baseAlt + (int) $fl->tcas_altitude_offset_ft, $fl->status);

            // Below 1500 ft AGL is handled by Tower runway separation
            if ($altFt < 1500) {
                continue;
            }

            $positions[$fl->id] = [
                'flight' => $fl,
                'lat' => (float) $pos['lat'],
                'lng' => (float) $pos['lng'],
                'alt_ft' => $altFt,
                'base_alt_ft' => $baseAlt,
                'condition' => (float) ($fl->airlineAirplane?->condition ?? 100.0),
                'avionics_failed' => (float) ($fl->airlineAirplane?->condition ?? 100.0) < $avionicsFailCond
                    || $fl->emergency_type === EmergencyTypeEnum::AVIONICS_FAULT,
            ];
        }

        $entries = array_values($positions);
        $count = count($entries);
        $crashedIds = [];

        // Lazily compute overloaded Runway L1 hubs ONLY if a flight pair enters the strict collision envelope
        // (eliminates up to 20 COUNT(*) queries per tick on normal conflict-free ticks!)
        $overloadedL1Hubs = null;

        for ($i = 0; $i < $count; $i++) {
            $a = $entries[$i];
            if (isset($crashedIds[$a['flight']->id])) {
                continue;
            }

            for ($j = $i + 1; $j < $count; $j++) {
                $b = $entries[$j];
                if (isset($crashedIds[$b['flight']->id])) {
                    continue;
                }

                $horizKm = $this->airspace->geodesicDistanceKm($a['lat'], $a['lng'], $b['lat'], $b['lng']);
                $horizNm = $horizKm * self::KM_TO_NM;
                if ($horizNm > $raHorizNm) {
                    continue;
                }

                $vertFt = abs($a['alt_ft'] - $b['alt_ft']);
                if ($vertFt > $raVertFt) {
                    continue;
                }

                $avionicsFault = $a['avionics_failed'] || $b['avionics_failed'];
                $nearOverloadedL1 = false;
                if ($horizNm <= $colHorizNm && $vertFt <= $colVertFt && ! $avionicsFault) {
                    if ($overloadedL1Hubs === null) {
                        $busyByHub = [];
                        foreach ($airborne as $af) {
                            if (in_array($af->status, [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::RETURNING], true)) {
                                $busyByHub[(int) $af->origin_match_airport_id] = ($busyByHub[(int) $af->origin_match_airport_id] ?? 0) + 1;
                                if ((int) $af->destination_match_airport_id !== (int) $af->origin_match_airport_id) {
                                    $busyByHub[(int) $af->destination_match_airport_id] = ($busyByHub[(int) $af->destination_match_airport_id] ?? 0) + 1;
                                }
                            }
                        }
                        $overloadedL1Hubs = $match->matchAirports()
                            ->with('airport')
                            ->where('runway_level', 1)
                            ->get()
                            ->filter(fn ($ma) => ($busyByHub[(int) $ma->id] ?? 0) >= ($ma->max_slots + 3));
                    }

                    if ($overloadedL1Hubs->isNotEmpty()) {
                        foreach ($overloadedL1Hubs as $hub) {
                            $dHubNm = $this->airspace->geodesicDistanceKm($a['lat'], $a['lng'], (float) $hub->airport->latitude, (float) $hub->airport->longitude) * self::KM_TO_NM;
                            if ($dHubNm <= 15.0) {
                                $nearOverloadedL1 = true;
                                break;
                            }
                        }
                    }
                }

                // 1. Mid-Air Collision ONLY inside strict 0.35 NM / 200 ft envelope with failed TCAS or severe L1 overload
                if ($horizNm <= $colHorizNm && $vertFt <= $colVertFt && ($avionicsFault || $nearOverloadedL1)) {
                    $causeFa = $avionicsFault
                        ? 'برخورد هوایی دو هواپیما به دلیل خرابی اویونیک/ترانسپوندر TCAS'
                        : 'برخورد هوایی دو هواپیما در ترافیک اضطراری اشباع‌شده بالای فرودگاه سطح ۱';

                    $this->crashFlight($a['flight'], 'mid_air_collision', "{$causeFa} (برخورد با {$b['flight']->flight_number})");
                    $this->crashFlight($b['flight'], 'mid_air_collision', "{$causeFa} (برخورد با {$a['flight']->flight_number})");

                    $crashedIds[$a['flight']->id] = true;
                    $crashedIds[$b['flight']->id] = true;
                    break;
                }

                // 2. Healthy TCAS II Resolution Advisory -> Set tcas_target_alt_ft and begin smooth ±2000 fpm ramp!
                if (! $avionicsFault) {
                    $flA = $a['flight'];
                    $flB = $b['flight'];
                    if ($flA->tcas_alert_until?->isFuture() && $flB->tcas_alert_until?->isFuture()) {
                        continue;
                    }

                    $aClimbs = $a['alt_ft'] >= $b['alt_ft'];
                    $climb = $aClimbs ? $flA : $flB;
                    $descend = $aClimbs ? $flB : $flA;
                    $climbEntry = $aClimbs ? $a : $b;
                    $descEntry = $aClimbs ? $b : $a;

                    $until = $now->copy()->addSeconds($visualSecs);
                    $climbTargetAlt = min(45000, $climbEntry['base_alt_ft'] + $deltaFt);
                    $descTargetAlt = max(6000, $descEntry['base_alt_ft'] - $deltaFt);

                    // Initial smooth climb/descent increment capped at ±2000 fpm * stepMins (NEVER 90,000 fpm!)
                    $initialStep = max(150, min($deltaFt, (int) round($raFpm * $stepMins)));

                    $climb->update([
                        'tcas_target_alt_ft' => $climbTargetAlt,
                        'tcas_altitude_offset_ft' => min(3000, (int) $climb->tcas_altitude_offset_ft + $initialStep),
                        'live_vs_fpm' => $raFpm,
                        'tcas_alert_until' => $until,
                        'tcas_conflict_flight_id' => $descend->id,
                    ]);
                    $descend->update([
                        'tcas_target_alt_ft' => $descTargetAlt,
                        'tcas_altitude_offset_ft' => max(-3000, (int) $descend->tcas_altitude_offset_ft - $initialStep),
                        'live_vs_fpm' => -$raFpm,
                        'tcas_alert_until' => $until,
                        'tcas_conflict_flight_id' => $climb->id,
                    ]);

                    $entries[$i]['alt_ft'] += ($aClimbs ? $initialStep : -$initialStep);
                    $entries[$j]['alt_ft'] += ($aClimbs ? -$initialStep : $initialStep);

                    $this->atc->emitTcasResolution($climb->fresh(), $descend->fresh(), $deltaFt);

                    MatchEvent::create([
                        'game_match_id' => $match->id,
                        'airline_id' => null,
                        'flight_id' => $climb->id,
                        'type' => MatchEventTypeEnum::TCAS_ALERT,
                        'severity' => 'warning',
                        'title_fa' => "جداسازی TCAS II بین {$climb->flight_number} و {$descend->flight_number}",
                        'description_fa' => 'سیستم TCAS II با نرخ نرم ±'.number_format($raFpm).' فوت/دقیقه تا تفکیک ±'.number_format($deltaFt).' فوت از برخورد جلوگیری کرد.',
                    ]);
                }
            }
        }
    }

    /**
     * Settles a catastrophic aircraft crash with real Montreal Convention liability:
     * - $220,000+/passenger + $30/kg cargo + regulatory/environmental fine (>= $2.5M or 35% hull)
     * - Hull insurance deductible (30%) + negligence clawback -> GUARANTEED ZERO insurance profit!
     * - Destroys hull, stops schedule, fails freight order, cancels pending ATC requests, drops reputation -25.
     */
    public function crashFlight(Flight $flight, string $reasonCode, string $reasonFa): Flight
    {
        return DB::transaction(function () use ($flight, $reasonCode, $reasonFa): Flight {
            $locked = Flight::where('id', $flight->id)
                ->with(['gameMatch', 'airline', 'airlineAirplane.airplane', 'schedule', 'freightOrder'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === FlightStatusEnum::CRASHED || $locked->is_revenue_settled) {
                return $locked;
            }

            $match = $locked->gameMatch;
            $airline = $locked->airline;
            $aircraft = $locked->airlineAirplane;
            $pos = $this->evaluateLiveState($locked);

            $hullValue = max(500_000, $aircraft->depreciatedValue());
            $paxLiabilityPerPax = (int) config('game.fuel.crash_pax_liability_usd', 220_000);
            $cargoLiabilityPerKg = (int) config('game.fuel.crash_cargo_liability_per_kg', 30);
            $regFineRatio = (float) config('game.fuel.crash_regulatory_fine_ratio', 0.35);
            $regFineMin = (int) config('game.fuel.crash_regulatory_fine_min', 2_500_000);
            $hullInsRatio = (float) config('game.fuel.crash_hull_insurance_ratio', 0.85);
            $deductibleRatio = (float) config('game.fuel.crash_insurance_deductible_ratio', 0.30);
            $repHit = (float) config('game.fuel.crash_reputation_hit', 25.0);

            $paxLiability = $locked->totalPassengers() * $paxLiabilityPerPax;
            $cargoLiability = $locked->totalCargoKg() * $cargoLiabilityPerKg;
            $regulatoryFine = max($regFineMin, (int) round($hullValue * $regFineRatio));
            $totalLiability = $paxLiability + $cargoLiability + $regulatoryFine;

            // Hull insurance: 0 for market-leased hull, deductible + negligence clawback, strictly < totalLiability!
            $rawHullPayout = 0;
            if ($aircraft->purchase_value > 0) {
                $grossIns = (int) round($hullValue * $hullInsRatio);
                $deductible = (int) round($hullValue * $deductibleRatio);
                $negligenceFactor = in_array($reasonCode, ['fuel_exhaustion', 'mid_air_collision', 'onboard_fire_uncontained'], true)
                    ? 0.55
                    : 0.80;
                $rawHullPayout = max(0, (int) round(($grossIns - $deductible) * $negligenceFactor));
            }

            // Absolute economic invariant: crashing can NEVER yield positive net cash!
            $minNetCashLoss = max(1_000_000, (int) round($hullValue * 0.08));
            $insurancePayout = min($rawHullPayout, max(0, $totalLiability - $minNetCashLoss));

            if ($totalLiability > 0) {
                $this->finance->chargeOperational(
                    $airline,
                    $totalLiability,
                    'crash_liability',
                    "غرامت کنوانسیون مونترال و جریمه رگولاتوری سقوط پرواز {$locked->flight_number}",
                    [
                        'flight_id' => $locked->id,
                        'pax_liability' => $paxLiability,
                        'cargo_liability' => $cargoLiability,
                        'regulatory_fine' => $regulatoryFine,
                    ]
                );
            }

            if ($insurancePayout > 0) {
                $this->finance->deposit(
                    $airline,
                    $insurancePayout,
                    'crash_insurance_payout',
                    "پرداخت بیمه بدنه (پس از کسر فرانشیز) برای {$aircraft->callsign}",
                    ['flight_id' => $locked->id]
                );
            }

            $airline->update([
                'reputation' => max(5.0, round($airline->reputation - $repHit, 2)),
            ]);

            if ($locked->schedule) {
                $locked->schedule->update(['is_active' => false]);
            }

            if ($locked->freightOrder) {
                $locked->freightOrder->update(['status' => FreightOrderStatusEnum::FAILED]);
            }

            AtcRequest::where('flight_id', $locked->id)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->update([
                    'status' => AtcRequestStatusEnum::CANCELED,
                    'responded_at' => now(),
                ]);

            $aircraft->update([
                'status' => AirlineAirplaneStatusEnum::CRASHED,
                'condition' => 0.0,
            ]);

            $netProfit = $insurancePayout - $totalLiability - (int) $locked->fuel_cost;

            $locked->update([
                'status' => FlightStatusEnum::CRASHED,
                'flight_phase' => 'crashed',
                'squawk_code' => '7700',
                'gross_revenue' => 0,
                'passenger_revenue' => 0,
                'vip_revenue' => 0,
                'cargo_revenue' => 0,
                'net_profit' => $netProfit,
                'is_revenue_settled' => true,
                'crash_reason' => $reasonCode,
                'crash_reason_fa' => $reasonFa,
                'crash_lat' => (float) $pos['lat'],
                'crash_lng' => (float) $pos['lng'],
                'crashed_at' => now(),
            ]);

            $this->atc->emitCrashAlert($locked, $reasonFa);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => null,
                'flight_id' => $locked->id,
                'type' => MatchEventTypeEnum::CRASH,
                'severity' => 'danger',
                'title_fa' => "💥 سقوط فاجعه‌بار پرواز {$locked->flight_number} ({$airline->name})!",
                'description_fa' => "{$reasonFa}. بدنه {$aircraft->callsign} نابود شد، اعتبار -{$repHit} افت کرد، غرامت کنوانسیون مونترال و جریمه رگولاتوری $".number_format($totalLiability).' کسر و بیمه بدنه $'.number_format($insurancePayout).' لحاظ شد.',
            ]);

            $this->finance->recalculateMatchLeaderboard($match);

            return $locked->fresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateLiveState(Flight $flight, ?Carbon $at = null): array
    {
        try {
            return GameTickEngine::evaluateFlightCached($flight, $at);
        } catch (\Throwable) {
        }

        return $this->airspace->interpolateFlightPosition($flight, $at);
    }

    private function estimateCurrentAltitudeFt(float $progress, int $cruiseAltFt, FlightStatusEnum $status): int
    {
        if ($status === FlightStatusEnum::RETURNING || $status === FlightStatusEnum::DIVERTING) {
            if ($progress > 0.82) {
                return (int) round($cruiseAltFt * sin(((1.0 - $progress) / 0.18) * (M_PI / 2.0)));
            }

            return $cruiseAltFt;
        }
        if ($progress < 0.14) {
            return (int) round($cruiseAltFt * sin(($progress / 0.14) * (M_PI / 2.0)));
        }
        if ($progress > 0.86) {
            return (int) round($cruiseAltFt * sin(((1.0 - $progress) / 0.14) * (M_PI / 2.0)));
        }

        return $cruiseAltFt;
    }
}
