<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\MatchStatusEnum;
use App\Events\FlightEmergencyDeclared;
use App\Models\Airline;
use App\Models\Airplane;
use App\Models\AtcRequest;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EmergencyDiversionService
{
    private const KM_TO_NM = 0.539957;

    /** @var array<int, Collection<int, DiversionAirport>> */
    private static array $diversionAirportsByApp = [];

    public function __construct(
        private readonly TcasAndFuelSafetyService $safety,
        private readonly AtcRadioService $atc,
        private readonly WeatherAndWindService $weather,
        private readonly TrajectoryEvaluator $evaluator,
        private readonly TrajectoryBuilderService $trajectoryBuilder,
        private readonly RunwayGeometryService $runways,
        private readonly AirspaceRoutingService $airspace,
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly ContractNegotiationService $contracts,
    ) {}

    /**
     * Per-tick mid-flight emergency evaluator:
     * 1. Enforces active emergency deadlines (onboard fire timer) & settles DIVERTING landings.
     * 2. Proactively triggers MINIMUM_FUEL / MAYDAY_FUEL diversions before tanks reach 0 kg.
     * 3. Rolls realistic mid-flight technical faults (heavily condition-driven <65%, tiny healthy base rate)
     *    and PASSENGER-ONLY medical emergencies.
     */
    public function evaluateAndTriggerMidFlightEmergencies(GameMatch $match, float $deltaGameMinutes = 1.0): void
    {
        $airborne = $match->flights()
            ->with([
                'airlineAirplane.airplane',
                'originAirport.airport',
                'destinationAirport.airport',
            ])
            ->where(function ($q): void {
                $q->whereIn('status', [
                    FlightStatusEnum::FLYING,
                    FlightStatusEnum::HOLDING,
                    FlightStatusEnum::RETURNING,
                    FlightStatusEnum::DIVERTING,
                ])->orWhere(function ($o): void {
                    $o->where('status', FlightStatusEnum::OFFBOARDING)
                        ->whereNotNull('diverted_from_match_airport_id');
                });
            })
            ->get();

        if ($airborne->isEmpty()) {
            return;
        }

        $now = now();
        $deltaHours = max(0.01, $deltaGameMinutes / 60.0);
        $baseProbPerFh = (float) config('game.emergency.base_fault_prob_per_flight_hour', 0.0008);
        $lowCondMult = (float) config('game.emergency.low_condition_fault_multiplier', 18.0);

        foreach ($airborne as $flight) {
            if ($flight->status === FlightStatusEnum::CRASHED || $flight->is_revenue_settled) {
                continue;
            }

            try {
                $isDivertingOrOffboardingDiv = $flight->status === FlightStatusEnum::DIVERTING
                    || ($flight->status === FlightStatusEnum::OFFBOARDING && $flight->diverted_from_match_airport_id !== null);

                // 1. Settle DIVERTING (or OFFBOARDING diverted) flights that have reached their alternate airport
                if ($isDivertingOrOffboardingDiv && $flight->landed_at && $flight->landed_at->lte($now)) {
                    $this->completeEmergencyLanding($flight);

                    continue;
                }

                if ($flight->status === FlightStatusEnum::OFFBOARDING) {
                    continue;
                }

                // 2. Enforce ONBOARD_FIRE deadline timer
                if (
                    $flight->emergency_type === EmergencyTypeEnum::ONBOARD_FIRE
                    && $flight->emergency_deadline_at !== null
                    && $flight->emergency_deadline_at->lte($now)
                ) {
                    $this->safety->crashFlight(
                        $flight,
                        'onboard_fire_uncontained',
                        "آتش‌سوزی کنترل‌نشده داخل هواپیما پیش از رسیدن پرواز {$flight->flight_number} به باند فرود اضطراری"
                    );

                    continue;
                }

                $live = $this->evaluateLiveState($flight, $now);
                $livePhase = strtoupper((string) ($live['phase'] ?? ''));
                $onGround = array_key_exists('on_ground', $live)
                    ? (bool) $live['on_ground']
                    : in_array($livePhase, ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING'], true);
                $progress = (float) ($live['progress'] ?? 0.0);

                // 3. Proactive fuel emergency check (strictly while airborne and prior to rollout/landing!)
                if ($flight->status !== FlightStatusEnum::DIVERTING && $flight->fuel_loaded_kg > 0 && ! $onGround && $progress < 0.94) {
                    $fuel = $this->safety->computeLiveFuelState($flight, $now);
                    if ($fuel['is_mayday'] || $fuel['is_minimum_fuel']) {
                        $this->triggerFuelEmergencyIfNeeded($flight, $fuel);

                        continue;
                    }
                }

                // 4. Random / condition-driven mid-flight technical fault or PASSENGER-ONLY medical emergency
                if ($flight->emergency_type !== null || $flight->status !== FlightStatusEnum::FLYING || $onGround) {
                    continue;
                }

                if ($progress < 0.14 || $progress > 0.84) {
                    continue;
                }

                $condition = (float) ($flight->airlineAirplane?->condition ?? 100.0);
                $condFactor = $condition < 65.0
                    ? 1.0 + (((65.0 - max(5.0, $condition)) / 35.0) * $lowCondMult)
                    : 1.0;

                $faultProb = min(0.18, $baseProbPerFh * $condFactor * $deltaHours);
                $triggeredType = null;

                if ($this->rollProbability($faultProb)) {
                    $triggeredType = $this->pickTechnicalFaultType($condition);
                } elseif ($flight->isPassenger() && $flight->totalPassengers() > 0) {
                    // Medical emergency is strictly PASSENGER-ONLY (never on CARGO or FERRY!)
                    $medProb = min(0.02, 0.00045 * $deltaHours);
                    if ($this->rollProbability($medProb)) {
                        $triggeredType = EmergencyTypeEnum::MEDICAL_EMERGENCY;
                    }
                }

                if ($triggeredType !== null) {
                    $this->autoInitiateBestDiversion($flight, $triggeredType, $live);
                }
            } catch (\Throwable $e) {
                Log::warning('Emergency tick evaluation skipped for flight', [
                    'match_id' => $match->id,
                    'flight_id' => $flight->id,
                    'status' => $flight->status?->value,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Proactively triggers MINIMUM_FUEL (PAN-PAN / Priority) or MAYDAY_FUEL (Squawk 7700 + Diversion)
     * well BEFORE fuel tanks reach 0 kg!
     *
     * @param  array<string, mixed>|null  $fuelState
     */
    public function triggerFuelEmergencyIfNeeded(Flight $flight, ?array $fuelState = null): ?AtcRequest
    {
        $flight->refresh();
        if (! $flight->status?->isActiveAirborne() || $flight->status === FlightStatusEnum::DIVERTING) {
            return null;
        }

        $live = $this->evaluateLiveState($flight, now());
        $livePhase = strtoupper((string) ($live['phase'] ?? ''));
        $onGround = array_key_exists('on_ground', $live)
            ? (bool) $live['on_ground']
            : in_array($livePhase, ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING'], true);
        if ($onGround || (float) ($live['progress'] ?? 0.0) >= 0.94) {
            return null;
        }

        $fuel = $fuelState ?? $this->safety->computeLiveFuelState($flight);
        if (! ($fuel['is_minimum_fuel'] ?? false) && ! ($fuel['is_mayday'] ?? false)) {
            return null;
        }

        $hasOpenEmergencyReq = AtcRequest::where('flight_id', $flight->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->whereIn('request_type', [AtcRequestTypeEnum::MAYDAY_DIVERSION, AtcRequestTypeEnum::PAN_PAN_DIVERSION])
            ->exists();

        if ($hasOpenEmergencyReq) {
            return null;
        }

        $isMayday = (bool) ($fuel['is_mayday'] ?? false);
        $targetEmergency = $isMayday ? EmergencyTypeEnum::MAYDAY_FUEL : EmergencyTypeEnum::MINIMUM_FUEL;

        // Avoid repeating same-level fuel declaration
        if ($flight->emergency_type === $targetEmergency) {
            return null;
        }
        if ($flight->emergency_type === EmergencyTypeEnum::MAYDAY_FUEL) {
            return null;
        }

        // If only MINIMUM_FUEL and destination is still comfortably reachable with reserve, ask for PRIORITY_APPROACH first
        if (! $isMayday && ($fuel['remaining_kg'] >= ($fuel['fuel_needed_to_dest_kg'] + (int) round($fuel['final_reserve_kg'] * 0.9)))) {
            $flight->update([
                'emergency_type' => EmergencyTypeEnum::MINIMUM_FUEL,
                'emergency_severity' => 'warning',
                'emergency_started_at' => $flight->emergency_started_at ?? now(),
            ]);

            return app(AtcRequestService::class)->createRequest(
                $flight,
                AtcRequestTypeEnum::PRIORITY_APPROACH,
                [
                    'reason' => 'MINIMUM FUEL — requesting priority approach & zero holding',
                    'reason_fa' => 'حداقل سوخت مجاز — درخواست اولویت تقرب بدون مدار انتظار',
                    'remaining_fuel_kg' => (int) $fuel['remaining_kg'],
                ],
                'pilot_auto'
            );
        }

        return $this->autoInitiateBestDiversion($flight, $targetEmergency);
    }

    /**
     * Scans ALL 20 MatchAirports + ALL 77 DiversionAirports from the flight's live [lat, lng],
     * ranking every candidate by fuel reachability, real runway length (m) with elevation/wet/fault factors,
     * METAR/ILS weather, NOTAM physical hazard vs ICAO MAYDAY override, and distance.
     *
     * @param  array<string, mixed>|null  $liveState
     * @param  array<int, string>  $excludeTargets  List of "hub:ID" or "diversion:ID" keys already denied
     * @return array<int, array<string, mixed>>
     */
    public function findRankedAlternateAirports(
        Flight $flight,
        ?array $liveState = null,
        ?EmergencyTypeEnum $emergencyType = null,
        array $excludeTargets = [],
        int $limit = 20,
    ): array {
        $flight->loadMissing(['gameMatch', 'airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport']);
        $match = $flight->gameMatch;
        $airline = $flight->airline;
        $plane = $flight->airlineAirplane->airplane;
        $live = $liveState ?? $this->evaluateLiveState($flight);
        $fuel = $this->safety->computeLiveFuelState($flight);
        $emg = $emergencyType ?? $flight->emergency_type;

        $liveLat = (float) ($live['lat'] ?? $flight->originAirport->airport->latitude);
        $liveLng = (float) ($live['lng'] ?? $flight->originAirport->airport->longitude);
        $liveAltFt = max(10000, (int) ($live['alt_ft'] ?? ($flight->cleared_cruise_alt_ft ?: 32000)));
        $remainingFuelKg = (int) $fuel['remaining_kg'];

        $faultRunwayMult = $emg?->runwayLengthMultiplier() ?? 1.0;
        $speedFactor = $emg === EmergencyTypeEnum::ENGINE_FAILURE
            ? (float) config('game.emergency.engine_failure_speed_factor', 0.78)
            : 1.0;
        $fuelMult = match ($emg) {
            EmergencyTypeEnum::ENGINE_FAILURE => (float) config('game.emergency.engine_failure_fuel_factor', 1.24),
            EmergencyTypeEnum::CABIN_DEPRESSURIZATION => (float) config('game.emergency.depressurization_fuel_factor', 1.35),
            default => 1.0,
        };
        $excursionMargin = (float) config('game.emergency.excursion_margin_ratio', 0.88);
        $fireMinutesLeft = ($emg === EmergencyTypeEnum::ONBOARD_FIRE && $flight->emergency_deadline_at)
            ? max(1.0, (now()->diffInSeconds($flight->emergency_deadline_at, false) * ($match->effectiveTimeScale() / 60.0)))
            : null;

        $excludeSet = array_flip($excludeTargets);

        // Load all 20 MatchAirports + active NOTAMs + sanctions once
        $hubs = $match->matchAirports()
            ->with(['airport', 'ownerAirline', 'notams' => fn ($q) => $q->where('is_active', true)->where('ends_at', '>', now())])
            ->get();

        $sanctionedAirlineIds = [];
        foreach ($hubs as $h) {
            if ($h->owner_airline_id && $h->owner_airline_id !== $airline->id) {
                if ($this->contracts->isSanctionedBetween($match, $airline->id, $h->owner_airline_id)) {
                    $sanctionedAirlineIds[$h->owner_airline_id] = true;
                }
            }
        }

        $candidates = [];

        // 1. Evaluate all 20 MatchAirports (hubs)
        foreach ($hubs as $hub) {
            $key = "hub:{$hub->id}";
            if (isset($excludeSet[$key]) || ! $hub->airport) {
                continue;
            }

            $ap = $hub->airport;
            $metar = $this->safeHubMetar($match, $ap->iata_code);
            $activeNotam = $hub->notams->first();
            $hasNotam = $activeNotam !== null;
            $notamPhysical = NotamService::isPhysicalHazardReason($activeNotam?->reason_code);
            $isSanctioned = $hub->owner_airline_id !== null && isset($sanctionedAirlineIds[$hub->owner_airline_id]);

            $candidates[] = $this->scoreAlternateCandidate(
                match: $match,
                airline: $airline,
                plane: $plane,
                emg: $emg,
                type: 'hub',
                id: (int) $hub->id,
                iata: (string) $ap->iata_code,
                icao: (string) ($ap->icao_code ?: $ap->iata_code),
                nameFa: (string) ($ap->name_fa ?: $ap->city_fa),
                cityFa: (string) $ap->city_fa,
                countryFa: (string) $ap->country_fa,
                lat: (float) $ap->latitude,
                lng: (float) $ap->longitude,
                elevationFt: (int) $ap->elevation_ft,
                runwayLengthM: $hub->runwayLengthM(),
                ilsCategory: $hub->ilsCategory(),
                minVisM: $hub->minVisibilityMeters(),
                metar: $metar,
                hasNotam: $hasNotam,
                notamIsPhysicalHazard: $notamPhysical,
                isSanctioned: $isSanctioned,
                ownerAirlineId: $hub->owner_airline_id ? (int) $hub->owner_airline_id : null,
                ownerAirlineName: $hub->ownerAirline?->name,
                isPlayerTower: $hub->ownerAirline !== null && ! $hub->ownerAirline->is_ai,
                isOwnHub: $hub->owner_airline_id === $airline->id,
                isAllianceHub: $airline->alliance_id !== null && $hub->ownerAirline?->alliance_id === $airline->alliance_id,
                hasMro: $hub->effectiveMroLevel() >= 2,
                isEtopsCritical: false,
                liveLat: $liveLat,
                liveLng: $liveLng,
                liveAltFt: $liveAltFt,
                remainingFuelKg: $remainingFuelKg,
                faultRunwayMult: $faultRunwayMult,
                speedFactor: $speedFactor,
                fuelMult: $fuelMult,
                excursionMargin: $excursionMargin,
                fireMinutesLeft: $fireMinutesLeft,
            );
        }

        // 2. Evaluate all 77 DiversionAirports
        foreach ($this->allDiversionAirports() as $div) {
            $key = "diversion:{$div->id}";
            if (isset($excludeSet[$key])) {
                continue;
            }

            $metar = $this->safeDiversionMetar($match, $div);

            $candidates[] = $this->scoreAlternateCandidate(
                match: $match,
                airline: $airline,
                plane: $plane,
                emg: $emg,
                type: 'diversion',
                id: (int) $div->id,
                iata: (string) $div->iata_code,
                icao: (string) $div->icao_code,
                nameFa: (string) $div->name_fa,
                cityFa: (string) $div->city_fa,
                countryFa: (string) $div->country_fa,
                lat: (float) $div->latitude,
                lng: (float) $div->longitude,
                elevationFt: (int) $div->elevation_ft,
                runwayLengthM: (int) $div->runway_length_m,
                ilsCategory: (string) $div->ils_category,
                minVisM: $div->minVisibilityMeters(),
                metar: $metar,
                hasNotam: false,
                notamIsPhysicalHazard: false,
                isSanctioned: false,
                ownerAirlineId: null,
                ownerAirlineName: null,
                isPlayerTower: false,
                isOwnHub: false,
                isAllianceHub: false,
                hasMro: false,
                isEtopsCritical: (bool) $div->is_etops_critical,
                liveLat: $liveLat,
                liveLng: $liveLng,
                liveAltFt: $liveAltFt,
                remainingFuelKg: $remainingFuelKg,
                faultRunwayMult: $faultRunwayMult,
                speedFactor: $speedFactor,
                fuelMult: $fuelMult,
                excursionMargin: $excursionMargin,
                fireMinutesLeft: $fireMinutesLeft,
            );
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $a['distance_km'] <=> $b['distance_km'];
        });

        return $limit > 0 ? array_slice($candidates, 0, $limit) : $candidates;
    }

    /**
     * Declares an emergency (PAN-PAN or MAYDAY Squawk 7700), broadcasts FlightEmergencyDeclared,
     * and files an interactive AtcRequest for diversion to the chosen hub or diversion airport.
     *
     * @param  array<int, string>  $rejectedTargets
     */
    public function initiateEmergencyDiversion(
        Flight $flight,
        string $targetType,
        int $targetId,
        EmergencyTypeEnum $emergencyType,
        string $initiator = 'auto_pilot',
        array $rejectedTargets = [],
    ): AtcRequest {
        $flight->loadMissing(['gameMatch', 'airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport']);

        $match = $flight->gameMatch;
        if (! $match || $match->status !== MatchStatusEnum::ACTIVE) {
            throw new RuntimeException('مسابقه در حال اجرا نیست و امکان اعلام اضطرار وجود ندارد.');
        }

        if ($match->is_paused) {
            throw new RuntimeException('مسابقه در حالت توقف (Pause) است؛ پس از ادامه بازی اقدام کنید.');
        }

        if (! $flight->status?->isActiveAirborne()) {
            throw new RuntimeException('اعلام اضطرار و تغییر مسیر فقط برای پروازهای در حال پرواز مجاز است.');
        }

        if ($emergencyType->passengerOnly() && ! $flight->isPassenger()) {
            throw new RuntimeException('اورژانس پزشکی مسافر فقط برای پروازهای مسافری قابل اعلام است.');
        }

        $now = now();
        $live = $this->evaluateLiveState($flight, $now);
        $livePhase = strtoupper((string) ($live['phase'] ?? ''));
        $onGround = array_key_exists('on_ground', $live)
            ? (bool) $live['on_ground']
            : in_array($livePhase, ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING'], true);

        if ($onGround) {
            throw new RuntimeException('هواپیما روی زمین یا در گیت قرار دارد و امکان اعلام تغییر مسیر اضطراری هوایی نیست.');
        }

        $alreadyDivertingSameTarget = $flight->status === FlightStatusEnum::DIVERTING
            && (
                ($targetType === 'hub' && (int) $flight->diverted_to_match_airport_id === $targetId)
                || ($targetType === 'diversion' && (int) $flight->diverted_to_diversion_airport_id === $targetId)
            );
        if ($alreadyDivertingSameTarget) {
            throw new RuntimeException('این پرواز هم‌اکنون در حال تغییر مسیر اضطراری به همین فرودگاه است.');
        }

        if ($flight->cooldownRemainingSeconds("emergency:{$targetType}:{$targetId}", $now) > 0) {
            throw new RuntimeException('درخواست اضطراری برای این فرودگاه قبلاً ثبت شده است؛ در صورت نیاز فرودگاه جایگزین دیگری انتخاب کنید.');
        }

        $reqType = $emergencyType->isMayday()
            ? AtcRequestTypeEnum::MAYDAY_DIVERSION
            : AtcRequestTypeEnum::PAN_PAN_DIVERSION;

        if ($initiator === 'player_command') {
            $hasOpenSame = AtcRequest::where('flight_id', $flight->id)
                ->where('request_type', $reqType)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->exists();
            if ($hasOpenSame) {
                throw new RuntimeException("درخواست {$reqType->labelFa()} هم‌اکنون در صف انتظار برج مراقبت است؛ لطفاً منتظر پاسخ بمانید.");
            }
        }

        $targetIata = '';
        $targetNameFa = '';
        $targetOwnerId = null;
        $freq = '121.500';
        $payload = [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'emergency_type' => $emergencyType->value,
            'emergency_label_fa' => $emergencyType->labelFa(),
            'icao_call' => $emergencyType->icaoCall(),
            'rejected_targets' => $rejectedTargets,
        ];

        if ($targetType === 'hub') {
            $hub = MatchAirport::where('game_match_id', $match->id)
                ->with(['airport', 'ownerAirline'])
                ->findOrFail($targetId);

            $activeNotam = $hub->activeNotam();
            if ($activeNotam && NotamService::isPhysicalHazardReason($activeNotam->reason_code)) {
                throw new RuntimeException("فرودگاه {$hub->airport->city_fa} ({$hub->airport->iata_code}) به دلیل خطر فیزیکی ({$activeNotam->reason_fa}) کاملاً غیرقابل فرود است.");
            }

            $targetIata = (string) $hub->airport->iata_code;
            $targetNameFa = (string) ($hub->airport->city_fa ?: $hub->airport->name_fa);
            $targetOwnerId = $hub->owner_airline_id ? (int) $hub->owner_airline_id : null;
            $rwy = $this->runways->forIata($targetIata);
            $freq = (string) ($rwy['frequencies']['tower'] ?? '121.500');
            $payload['target_match_airport_id'] = $hub->id;
            $payload['target_iata'] = $targetIata;
            $payload['target_name_fa'] = $targetNameFa;
        } elseif ($targetType === 'diversion') {
            $div = DiversionAirport::findOrFail($targetId);
            $targetIata = (string) $div->iata_code;
            $targetNameFa = (string) ($div->city_fa ?: $div->name_fa);
            $freq = (string) ($div->tower_freq ?: '121.500');
            $payload['target_diversion_airport_id'] = $div->id;
            $payload['target_iata'] = $targetIata;
            $payload['target_name_fa'] = $targetNameFa;
        } else {
            throw new RuntimeException('نوع فرودگاه جایگزین نامعتبر است (hub یا diversion).');
        }

        // Update flight emergency state & operational constraints immediately
        $updates = [
            'emergency_type' => $emergencyType,
            'emergency_severity' => $emergencyType->defaultSeverity(),
            'emergency_started_at' => $flight->emergency_started_at ?? now(),
            'diverted_from_match_airport_id' => $flight->diverted_from_match_airport_id ?? $flight->destination_match_airport_id,
        ];

        if ($emergencyType->isMayday()) {
            $updates['squawk_code'] = '7700';
        }

        if ($emergencyType === EmergencyTypeEnum::ONBOARD_FIRE && $flight->emergency_deadline_at === null) {
            $fireGameMins = (int) config('game.emergency.fire_deadline_game_minutes', 22);
            $fireRealSec = max(18, (int) round($fireGameMins * (60.0 / max(1.0, $match->effectiveTimeScale()))));
            $updates['emergency_deadline_at'] = now()->addSeconds($fireRealSec);
        }

        $emergencyTargetAlt = null;
        if ($emergencyType === EmergencyTypeEnum::CABIN_DEPRESSURIZATION) {
            $emergencyTargetAlt = (int) config('game.emergency.depressurization_target_alt_ft', 10000);
            $updates['cleared_cruise_alt_ft'] = $emergencyTargetAlt;
        } elseif ($emergencyType === EmergencyTypeEnum::ENGINE_FAILURE) {
            $maxEngineFl = (int) config('game.emergency.engine_failure_max_fl_ft', 26000);
            $curAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: 35000);
            $emergencyTargetAlt = min($curAlt, $maxEngineFl);
            $updates['cleared_cruise_alt_ft'] = $emergencyTargetAlt;
        }

        $flight->update($updates);
        $flight->refresh();

        // Immediately apply depressurization / engine-failure emergency descent into trajectory_json even while Tower approval is pending!
        if ($emergencyTargetAlt !== null && is_array($flight->trajectory_json) && ! empty($flight->trajectory_json['segments'])) {
            try {
                if (method_exists($this->trajectoryBuilder, 'applyStepClimbToTrajectory')) {
                    $descResult = $this->trajectoryBuilder->applyStepClimbToTrajectory(
                        $flight,
                        $emergencyTargetAlt,
                        $now,
                        max(0.0167, (float) $match->effectiveTimeScale())
                    );
                    $descTraj = is_array($descResult['trajectory'] ?? null)
                        ? $descResult['trajectory']
                        : (is_array($descResult) ? $descResult : null);
                    $descTimestamps = is_array($descResult['timestamps'] ?? null) ? $descResult['timestamps'] : [];

                    if (is_array($descTraj) && ! empty($descTraj['segments'])) {
                        $tz = config('app.timezone');
                        $flight->update([
                            'trajectory_json' => $descTraj,
                            'route_version' => isset($descResult['route_version'])
                                ? (int) $descResult['route_version']
                                : (isset($descTraj['route_version']) ? (int) $descTraj['route_version'] : (((int) $flight->route_version) + 1)),
                            'touchdown_at' => $descTimestamps['touchdown_at']
                                ?? (isset($descTraj['touchdown_ms']) ? Carbon::createFromTimestampMs((int) $descTraj['touchdown_ms'], $tz) : $flight->touchdown_at),
                            'arrived_gate_at' => $descTimestamps['arrived_gate_at']
                                ?? (isset($descTraj['arrived_gate_ms']) ? Carbon::createFromTimestampMs((int) $descTraj['arrived_gate_ms'], $tz) : $flight->arrived_gate_at),
                            'landed_at' => $descTimestamps['landed_at']
                                ?? (isset($descTraj['end_ms']) ? Carbon::createFromTimestampMs((int) $descTraj['end_ms'], $tz) : $flight->landed_at),
                        ]);
                        $flight->refresh();
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Emergency descent trajectory splice skipped for flight {$flight->id}: {$e->getMessage()}");
            }
        }

        $reqType = $emergencyType->isMayday()
            ? AtcRequestTypeEnum::MAYDAY_DIVERSION
            : AtcRequestTypeEnum::PAN_PAN_DIVERSION;

        // createRequest() emits the single authoritative pilot MAYDAY/PAN-PAN radio call (no duplicate emitEmergencyDeclaration!)
        $atcRequest = app(AtcRequestService::class)->createRequest(
            $flight,
            $reqType,
            $payload,
            $initiator
        );

        MatchEvent::create([
            'game_match_id' => $match->id,
            'airline_id' => null,
            'flight_id' => $flight->id,
            'match_airport_id' => $targetType === 'hub' ? $targetId : null,
            'type' => MatchEventTypeEnum::EMERGENCY_MAYDAY,
            'severity' => $emergencyType->isMayday() ? 'danger' : 'warning',
            'title_fa' => ($emergencyType->isMayday() ? '🆘 MAYDAY 7700' : '⚠ PAN-PAN')." — پرواز {$flight->flight_number} ({$emergencyType->labelFa()})",
            'description_fa' => "پرواز {$flight->flight_number} ({$flight->airline->name}) به‌علت {$emergencyType->labelFa()} درخواست فرود اضطراری در {$targetNameFa} ({$targetIata}) ارسال کرد.",
        ]);

        try {
            event(new FlightEmergencyDeclared(
                flight: $flight,
                emergencyType: $emergencyType,
                targetType: $targetType,
                targetIata: $targetIata,
                targetNameFa: $targetNameFa,
                targetOwnerAirlineId: $targetOwnerId,
                atcRequestId: $atcRequest->id,
                lat: isset($live['lat']) ? (float) $live['lat'] : null,
                lng: isset($live['lng']) ? (float) $live['lng'] : null,
            ));
        } catch (\Throwable $e) {
            Log::debug("FlightEmergencyDeclared broadcast skipped: {$e->getMessage()}");
        }

        return $atcRequest->fresh();
    }

    /**
     * Executes an approved emergency diversion: rebuilds trajectory smoothly from live (lat, lng, heading)
     * with ZERO flown-trail wipe, updates diversion targets, preserves fuel continuity!
     *
     * @param  array<string, mixed>  $context
     */
    public function executeApprovedDiversion(Flight $flight, string $targetType, int $targetId, array $context = []): Flight
    {
        return DB::transaction(function () use ($flight, $targetType, $targetId): Flight {
            $locked = Flight::where('id', $flight->id)
                ->with(['gameMatch', 'airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->status?->isActiveAirborne()) {
                return $locked;
            }

            $match = $locked->gameMatch;
            $plane = $locked->airlineAirplane->airplane;
            $live = $this->evaluateLiveState($locked);
            $liveLat = (float) ($live['lat'] ?? $locked->originAirport->airport->latitude);
            $liveLng = (float) ($live['lng'] ?? $locked->originAirport->airport->longitude);

            if ($targetType === 'hub') {
                $hub = MatchAirport::where('game_match_id', $match->id)->with('airport')->findOrFail($targetId);
                $destLat = (float) $hub->airport->latitude;
                $destLng = (float) $hub->airport->longitude;
                $destIata = (string) $hub->airport->iata_code;
                $destNameFa = (string) $hub->airport->city_fa;
                $destMetar = $this->safeHubMetar($match, $destIata);
                $reqLen = $plane->requiredLandingRunwayM((int) $hub->airport->elevation_ft, 1.0, $locked->emergency_type?->runwayLengthMultiplier() ?? 1.0);
                $destRunway = $this->safeSelectHubRunway($destIata, $destMetar, $reqLen);
                $divToHubId = $hub->id;
                $divToDivId = null;
            } else {
                $div = DiversionAirport::findOrFail($targetId);
                $destLat = (float) $div->latitude;
                $destLng = (float) $div->longitude;
                $destIata = (string) $div->iata_code;
                $destNameFa = (string) $div->city_fa;
                $destMetar = $this->safeDiversionMetar($match, $div);
                $destRunway = $this->safeDiversionRunwaySpec($div);
                $divToHubId = null;
                $divToDivId = $div->id;
            }

            $newWaypoints = [
                [round($liveLng, 5), round($liveLat, 5)],
                [round($destLng, 5), round($destLat, 5)],
            ];

            $distKm = max(25, (int) ceil($this->airspace->geodesicDistanceKm($liveLat, $liveLng, $destLat, $destLng)));
            $windKts = $this->safeRouteWind($match, $liveLat, $liveLng, $destLat, $destLng, min(28000, (int) ($live['alt_ft'] ?? 26000)));
            $speedMult = $locked->emergency_type === EmergencyTypeEnum::ENGINE_FAILURE
                ? (float) config('game.emergency.engine_failure_speed_factor', 0.78)
                : 1.0;

            $durGameMins = $this->estimateEmergencyDurationGameMinutes($distKm, $plane, $windKts, $speedMult);
            $effectiveScale = max(1.0, $match->effectiveTimeScale());
            $remRealSecs = max(10, (int) round($durGameMins * (60.0 / $effectiveScale)));

            $rebuilt = null;
            try {
                if (method_exists($this->trajectoryBuilder, 'rebuildMidFlightTrajectory')) {
                    $rebuilt = $this->trajectoryBuilder->rebuildMidFlightTrajectory(
                        $locked,
                        $live,
                        $newWaypoints,
                        $destRunway,
                        $destMetar,
                        $windKts,
                        $effectiveScale,
                        'emergency_diversion'
                    );
                }
            } catch (\Throwable $e) {
                Log::warning("Trajectory rebuild fallback on emergency diversion for flight {$locked->id}: {$e->getMessage()}");
            }

            // rebuildMidFlightTrajectory preserves cum_dist_start_km = $flownKmSoFar -> NEVER double-count fuel_extra_burned_kg!
            $hasRebuilt = is_array($rebuilt) && ! empty($rebuilt['segments']);
            $nextExtraBurnedKg = (int) $locked->fuel_extra_burned_kg;
            if (! $hasRebuilt) {
                $burnRate = max(0.15, (float) ($locked->fuel_burn_rate_kg_per_km ?: $plane->fuel_burn_kg_per_km));
                $nextExtraBurnedKg += (int) round(((float) ($live['flown_km'] ?? 0.0)) * $burnRate);
            }

            $now = now();
            $touchdownAt = isset($rebuilt['touchdown_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['touchdown_ms'], config('app.timezone'))
                : $now->copy()->addSeconds(max(6, $remRealSecs - 6));
            $arrivedGateAt = isset($rebuilt['arrived_gate_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['arrived_gate_ms'], config('app.timezone'))
                : $now->copy()->addSeconds(max(8, $remRealSecs - 2));
            $landedAt = isset($rebuilt['end_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['end_ms'], config('app.timezone'))
                : $now->copy()->addSeconds($remRealSecs);

            $flownHistory = is_array($rebuilt['flown_history'] ?? null)
                ? $rebuilt['flown_history']
                : (is_array($locked->flown_history_json) ? $locked->flown_history_json : $this->appendFlownPoint(null, [$liveLng, $liveLat]));

            $nextRouteVersion = isset($rebuilt['route_version'])
                ? (int) $rebuilt['route_version']
                : (((int) $locked->route_version) + 1);

            $locked->update([
                'status' => FlightStatusEnum::DIVERTING,
                'flight_phase' => 'diverting',
                'diverted_from_match_airport_id' => $locked->diverted_from_match_airport_id ?? $locked->destination_match_airport_id,
                'diverted_to_match_airport_id' => $divToHubId,
                'diverted_to_diversion_airport_id' => $divToDivId,
                'active_runway_arr' => (string) ($destRunway['runway_id'] ?? $locked->active_runway_arr),
                'wind_component_kts' => (int) round($windKts),
                'waypoints_json' => $newWaypoints,
                'trajectory_json' => $hasRebuilt ? $rebuilt : $locked->trajectory_json,
                'flown_history_json' => $flownHistory,
                'route_version' => $nextRouteVersion,
                'distance_km' => (int) round(((float) ($live['flown_km'] ?? 0)) + $distKm),
                'fuel_extra_burned_kg' => $nextExtraBurnedKg,
                'holding_until' => null,
                'holding_fix_json' => null,
                'departed_at' => $now,
                'airborne_at' => $now,
                'touchdown_at' => $touchdownAt,
                'arrived_gate_at' => $arrivedGateAt,
                'landed_at' => $landedAt,
            ]);

            GameTickEngine::invalidateFlightEvalCache($locked->id);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => $locked->airline_id,
                'flight_id' => $locked->id,
                'match_airport_id' => $divToHubId,
                'type' => MatchEventTypeEnum::EMERGENCY_DIVERSION,
                'severity' => 'warning',
                'title_fa' => "تغییر مسیر اضطراری پرواز {$locked->flight_number} به {$destNameFa} ({$destIata})",
                'description_fa' => "مجوز فرود اضطراری در {$destNameFa} ({$destIata}) صادر شد. هواپیما با چرخش نرم در مسیر تقرب اضطراری ({$distKm} کیلومتر) قرار گرفت.",
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Handles deliberate Tower Denial of a MAYDAY or PAN-PAN diversion request:
     * - Applies heavy ICAO humanitarian law penalty (-25 diplomacy, -15 reputation) to denying Tower airline
     *   if request was MAYDAY and target did NOT have a physical hazard (volcanic_weather).
     * - Immediately scans for and retargets pilot to the 2nd nearest suitable airport (or forced outcome if none left).
     */
    public function handleDeniedEmergencyDiversion(Flight $flight, AtcRequest $request, ?Airline $denyingAirline = null): void
    {
        $flight->loadMissing(['gameMatch', 'airline', 'airlineAirplane.airplane']);
        $match = $flight->gameMatch;
        $payload = is_array($request->payload_json) ? $request->payload_json : [];

        $targetType = (string) ($payload['target_type'] ?? ($request->target_diversion_airport_id ? 'diversion' : 'hub'));
        $targetId = (int) ($payload['target_id'] ?? ($request->target_diversion_airport_id ?: $request->target_match_airport_id));
        $targetIata = (string) ($payload['target_iata'] ?? $request->targetMatchAirport?->airport?->iata_code ?? '');

        $isPhysicalHazard = false;
        if ($targetType === 'hub' && $request->target_match_airport_id) {
            $hub = MatchAirport::with('notams')->find($request->target_match_airport_id);
            $isPhysicalHazard = $hub ? NotamService::isPhysicalHazardReason($hub->activeNotam()?->reason_code) : false;
        }

        // ICAO MAYDAY deliberate denial penalty!
        if ($request->request_type === AtcRequestTypeEnum::MAYDAY_DIVERSION && ! $isPhysicalHazard && $denyingAirline) {
            $dipHit = (float) config('game.atc_requests.mayday_denial_diplomatic_hit', 25);
            $repHit = (float) config('game.atc_requests.mayday_denial_reputation_hit', 15.0);

            $denyingAirline->refresh();
            $denyingAirline->update([
                'diplomatic_score' => max(0.0, round($denyingAirline->diplomatic_score - $dipHit, 2)),
                'reputation' => max(5.0, round($denyingAirline->reputation - $repHit, 2)),
            ]);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => null,
                'flight_id' => $flight->id,
                'match_airport_id' => $request->target_match_airport_id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'danger',
                'title_fa' => "⚖ نقض قوانین بشردوستانه ICAO توسط {$denyingAirline->name}!",
                'description_fa' => "برج مراقبت {$denyingAirline->name} ({$targetIata}) درخواست اضطراری MAYDAY پرواز {$flight->flight_number} را عمداً رد کرد! جریمه بین‌المللی: -{$dipHit} دیپلماسی و -{$repHit} اعتبار.",
            ]);
        }

        // Add rejected target and immediately retarget to 2nd nearest suitable airport!
        $rejected = is_array($payload['rejected_targets'] ?? null) ? $payload['rejected_targets'] : [];
        if ($targetId > 0) {
            $rejected[] = "{$targetType}:{$targetId}";
        }
        $rejected = array_values(array_unique($rejected));

        $emgType = $flight->emergency_type ?? EmergencyTypeEnum::MAYDAY_FUEL;
        $ranked = $this->findRankedAlternateAirports($flight, null, $emgType, $rejected, 10);

        $next = null;
        foreach ($ranked as $cand) {
            if ($cand['is_fuel_reachable'] && ! $cand['notam_is_physical_hazard'] && ($cand['is_runway_suitable'] || ($cand['is_runway_marginal'] ?? false))) {
                $next = $cand;
                break;
            }
        }
        if ($next === null) {
            foreach ($ranked as $cand) {
                if ($cand['is_fuel_reachable'] && ! $cand['notam_is_physical_hazard']) {
                    $next = $cand;
                    break;
                }
            }
        }

        if ($next !== null) {
            $this->initiateEmergencyDiversion(
                $flight,
                (string) $next['type'],
                (int) $next['id'],
                $emgType,
                'pilot_auto',
                $rejected
            );

            return;
        }

        // No reachable alternate left -> forced landing / ditching if critical
        $fuel = $this->safety->computeLiveFuelState($flight);
        if ($fuel['remaining_kg'] <= 350 || ($emgType === EmergencyTypeEnum::ONBOARD_FIRE && $flight->emergency_deadline_at?->isPast())) {
            $this->safety->crashFlight(
                $flight,
                'forced_ditching_no_alternate',
                "رد شدن تمام فرودگاه‌های قابل‌دسترس در وضعیت اضطراری پرواز {$flight->flight_number} — فرود اجباری ناموفق"
            );
        }
    }

    /**
     * Settles arrival of a DIVERTING flight at its alternate hub or DiversionAirport:
     * - Suitable runway -> EMERGENCY_LANDED (hull & lives saved!), aircraft physically grounded at alternate (DIVERTED_GROUNDED, ZERO teleport!)
     * - Marginal runway / severe storm crosswind -> survivable INCIDENT (hull damaged, lives saved, repair bill!)
     */
    public function completeEmergencyLanding(Flight $flight): Flight
    {
        return DB::transaction(function () use ($flight): Flight {
            $locked = Flight::where('id', $flight->id)
                ->with([
                    'gameMatch',
                    'airline',
                    'airlineAirplane.airplane',
                    'originAirport.airport',
                    'destinationAirport.airport',
                    'divertedToMatchAirport.airport',
                    'divertedToDiversionAirport',
                    'schedule',
                    'freightOrder',
                ])
                ->lockForUpdate()
                ->firstOrFail();

            $isDivertingOrOffboardingDiv = $locked->status === FlightStatusEnum::DIVERTING
                || ($locked->status === FlightStatusEnum::OFFBOARDING && $locked->diverted_from_match_airport_id !== null);

            if (! $isDivertingOrOffboardingDiv || $locked->is_revenue_settled) {
                return $locked;
            }

            $match = $locked->gameMatch;
            $airline = $locked->airline;
            $aircraft = $locked->airlineAirplane;
            $plane = $aircraft->airplane;

            $divAirport = $locked->divertedToDiversionAirport;
            $targetHub = $locked->divertedToMatchAirport;

            if ($divAirport) {
                $targetIata = (string) $divAirport->iata_code;
                $targetNameFa = (string) $divAirport->city_fa;
                $runwayLengthM = (int) $divAirport->runway_length_m;
                $elevationFt = (int) $divAirport->elevation_ft;
                $metar = $this->safeDiversionMetar($match, $divAirport);
                $freq = (string) ($divAirport->tower_freq ?: '118.100');
                $this->atc->emitApproachAndLandingClearance($locked, false, $divAirport);
                $this->atc->emitTaxiInClearance($locked, false, $divAirport);
            } elseif ($targetHub) {
                $targetIata = (string) $targetHub->airport->iata_code;
                $targetNameFa = (string) $targetHub->airport->city_fa;
                $runwayLengthM = $targetHub->runwayLengthM();
                $elevationFt = (int) $targetHub->airport->elevation_ft;
                $metar = $this->safeHubMetar($match, $targetIata);
                $rwy = $this->runways->forIata($targetIata) ?? [];
                $freq = (string) ($rwy['frequencies']['tower'] ?? '118.100');
                $hubAsDiversion = new DiversionAirport([
                    'iata_code' => $targetIata,
                    'icao_code' => (string) ($targetHub->airport->icao_code ?: $targetIata),
                    'name_fa' => (string) ($targetHub->airport->name_fa ?: $targetNameFa),
                    'city_fa' => $targetNameFa,
                    'country_fa' => (string) $targetHub->airport->country_fa,
                    'latitude' => (float) $targetHub->airport->latitude,
                    'longitude' => (float) $targetHub->airport->longitude,
                    'elevation_ft' => $elevationFt,
                    'runway_id' => (string) ($rwy['runway_id'] ?? '09'),
                    'runway_heading_deg' => (float) ($rwy['heading_deg'] ?? 90.0),
                    'runway_length_m' => $runwayLengthM,
                    'tower_freq' => $freq,
                    'ground_freq' => (string) ($rwy['frequencies']['ground'] ?? '121.700'),
                    'approach_freq' => (string) ($rwy['frequencies']['approach'] ?? '124.200'),
                ]);
                $this->atc->emitApproachAndLandingClearance($locked, false, $hubAsDiversion);
                $this->atc->emitTaxiInClearance($locked, false, $hubAsDiversion);
            } else {
                // Defensive fallback to origin
                $targetHub = $locked->originAirport;
                $targetIata = (string) $targetHub->airport->iata_code;
                $targetNameFa = (string) $targetHub->airport->city_fa;
                $runwayLengthM = $targetHub->runwayLengthM();
                $elevationFt = (int) $targetHub->airport->elevation_ft;
                $metar = $this->safeHubMetar($match, $targetIata);
                $freq = '118.100';
            }

            $surfaceMult = $this->surfaceMultiplier((string) ($metar['surface'] ?? 'DRY'));
            $faultMult = $locked->emergency_type?->runwayLengthMultiplier() ?? 1.0;
            $requiredM = $plane->requiredLandingRunwayM($elevationFt, $surfaceMult, $faultMult);
            $crosswind = abs((float) ($metar['crosswind_kts'] ?? 0.0));
            $isMarginalRunway = $runwayLengthM < $requiredM;
            $isExtremeStorm = $crosswind > 38.0 || (($metar['is_storm'] ?? false) && $runwayLengthM < (int) round($requiredM * 1.05));

            $isIncident = $isMarginalRunway || ($isExtremeStorm && random_int(1, 100) <= 45);

            // Real-world emergency diversion settlement costs (zero crash fatality liability!)
            $baseFee = (int) config('game.airport_fees.emergency_diversion_base_fee', 18_500);
            $paxCare = $locked->totalPassengers() * (int) config('game.airport_fees.emergency_pax_care_per_pax', 260);
            $cargoRehandle = (int) round(($locked->totalCargoKg() / 1000.0) * (int) config('game.airport_fees.emergency_cargo_rehandle_per_ton', 140));
            $landingFee = (int) round($plane->mtow_tons * (int) config('game.airport_fees.landing_fee_per_ton.default', 14));
            $hullValue = max(500_000, $aircraft->depreciatedValue());

            $fieldRepairCost = 0;
            $conditionDrop = 2.0;
            if ($isIncident) {
                $fieldRepairCost = (int) round($hullValue * 0.09);
                $conditionDrop = 32.0;
            } elseif (in_array($locked->emergency_type, [
                EmergencyTypeEnum::ENGINE_FAILURE,
                EmergencyTypeEnum::HYDRAULIC_FAULT,
                EmergencyTypeEnum::CABIN_DEPRESSURIZATION,
                EmergencyTypeEnum::AVIONICS_FAULT,
                EmergencyTypeEnum::ONBOARD_FIRE,
            ], true)) {
                $fieldRepairCost = (int) round($hullValue * 0.025);
                $conditionDrop = 10.0;
            }

            $totalDiversionCost = $baseFee + $paxCare + $cargoRehandle + $fieldRepairCost;
            $flightHours = max(0.4, ($locked->duration_game_minutes ?: 60) / 60.0);
            $crewCost = (int) round($flightHours * ($plane->crew_cost_per_hour ?: 1050));

            if ($totalDiversionCost > 0) {
                $this->finance->chargeOperational(
                    $airline,
                    $totalDiversionCost,
                    'emergency_diversion_cost',
                    "هزینه فرود اضطراری، اسکان مسافر و بازرسی فنی پرواز {$locked->flight_number} در {$targetIata}",
                    ['flight_id' => $locked->id, 'target_iata' => $targetIata, 'is_incident' => $isIncident]
                );
            }

            if ($landingFee > 0) {
                if ($targetHub?->ownerAirline && $targetHub->owner_airline_id !== $airline->id) {
                    $this->finance->transferOperational($airline, $targetHub->ownerAirline, $landingFee, 'airport_landing_fee', "عوارض فرود اضطراری {$locked->flight_number} در {$targetIata}");
                } else {
                    $this->finance->chargeOperational($airline, $landingFee, 'airport_landing_fee', "عوارض فرود اضطراری {$locked->flight_number} در {$targetIata}");
                }
            }

            if ($crewCost > 0) {
                $this->finance->chargeOperational($airline, $crewCost, 'crew_cost', "هزینه خدمه پرواز اضطراری {$locked->flight_number}");
            }

            // Pause schedule so aircraft never teleports back to its old route!
            if ($locked->schedule) {
                $locked->schedule->update(['is_active' => false]);
            }

            // Charter/Freight orders diverted do not earn full completion reward
            if ($locked->freightOrder) {
                $order = $locked->freightOrder;
                if ($order->deadline_at->isFuture()) {
                    $order->update([
                        'status' => FreightOrderStatusEnum::OPEN,
                        'claimed_by_airline_id' => null,
                        'assigned_flight_id' => null,
                    ]);
                } else {
                    $order->update(['status' => FreightOrderStatusEnum::FAILED]);
                }
            }

            // Cancel any lingering open ATC requests for this flight
            AtcRequest::where('flight_id', $locked->id)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->update([
                    'status' => AtcRequestStatusEnum::CANCELED,
                    'responded_at' => now(),
                ]);

            // Physical grounding: own home hub settles directly to IDLE (or Check A if damaged/incident);
            // external hubs & 77 diversion fields set DIVERTED_GROUNDED for physical Ferry recovery (ZERO TELEPORT!)
            $landedAtOwnHomeHub = $divAirport === null
                && $targetHub !== null
                && (int) $targetHub->owner_airline_id === (int) $airline->id;
            $newCondition = max(15.0, round($aircraft->condition - $conditionDrop, 2));

            $aircraftUpdate = [
                'status' => $landedAtOwnHomeHub
                    ? AirlineAirplaneStatusEnum::IDLE
                    : AirlineAirplaneStatusEnum::DIVERTED_GROUNDED,
                'condition' => $newCondition,
                'total_flight_hours' => round($aircraft->total_flight_hours + $flightHours, 2),
                'total_flight_cycles' => ((int) $aircraft->total_flight_cycles) + 1,
                'fh_since_check_a' => round(((float) $aircraft->fh_since_check_a) + $flightHours, 2),
                'fh_since_check_c' => round(((float) $aircraft->fh_since_check_c) + $flightHours, 2),
            ];

            if ($divAirport) {
                // current_match_airport_id is NOT NULL in schema -> preserve last hub while marking exact diversion location
                $aircraftUpdate['current_diversion_airport_id'] = $divAirport->id;
            } elseif ($targetHub) {
                $aircraftUpdate['current_match_airport_id'] = $targetHub->id;
                $aircraftUpdate['current_diversion_airport_id'] = null;
            }

            $aircraft->update($aircraftUpdate);

            $enteredHomeMaintenance = false;
            if ($landedAtOwnHomeHub && ($isIncident || $newCondition < 45.0)) {
                try {
                    app(FleetManagementService::class)->startMaintenance($airline->fresh(), $aircraft->fresh(), 'check_a');
                    $enteredHomeMaintenance = true;
                } catch (\Throwable) {
                    // Stay IDLE at home hub if airline lacks funds for automatic Check A right now
                }
            }

            $finalStatus = $isIncident ? FlightStatusEnum::INCIDENT : FlightStatusEnum::EMERGENCY_LANDED;
            $netProfit = -((int) $locked->fuel_cost + $landingFee + $crewCost + $totalDiversionCost);

            $locked->update([
                'status' => $finalStatus,
                'flight_phase' => 'offboarding',
                'gross_revenue' => 0,
                'passenger_revenue' => 0,
                'vip_revenue' => 0,
                'cargo_revenue' => 0,
                'landing_fee_cost' => $landingFee,
                'crew_cost' => $crewCost,
                'emergency_diversion_cost' => $totalDiversionCost,
                'net_profit' => $netProfit,
                'is_revenue_settled' => true,
            ]);

            if ($isIncident) {
                $airline->update(['reputation' => max(10.0, round($airline->reputation - 4.0, 2))]);
                $detailFa = "پرواز {$locked->flight_number} روی باند کوتاه/نامساعد {$targetNameFa} ({$targetIata}) دچار خروج کنترل‌شده از باند (Incident) شد — جان همه مسافران و خدمه حفظ شد، هزینه تعمیر $".number_format($fieldRepairCost).' ثبت گردید.';
                $this->atc->emitEmergencyLandingOutcome($locked, $targetIata, $targetNameFa, 'incident', $detailFa, $freq);

                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => null,
                    'flight_id' => $locked->id,
                    'match_airport_id' => $targetHub?->id,
                    'type' => MatchEventTypeEnum::INCIDENT,
                    'severity' => 'warning',
                    'title_fa' => "⚠ خروج کنترل‌شده از باند (Incident) — {$locked->flight_number} در {$targetIata}",
                    'description_fa' => $detailFa,
                ]);
            } else {
                // Safe emergency landing saves lives & hull! Slight positive safety professionalism credit (+0.5 rep)
                $airline->update(['reputation' => min(100.0, round($airline->reputation + 0.5, 2))]);
                $postLandingFa = $landedAtOwnHomeHub
                    ? ($enteredHomeMaintenance
                        ? "هواپیمای {$aircraft->callsign} در هاب خانگی {$targetIata} مستقیماً وارد سرویس فنی Check A شد."
                        : "هواپیمای {$aircraft->callsign} در هاب خانگی {$targetIata} به وضعیت آماده پرواز (Idle) بازگشت.")
                    : "هواپیمای {$aircraft->callsign} در {$targetIata} زمین‌گیر شد و آماده اعزام بازگشت (Ferry) است.";
                $detailFa = "فرود اضطراری موفق پرواز {$locked->flight_number} در {$targetNameFa} ({$targetIata})! بدنه و جان همه سرنشینان نجات یافت؛ {$postLandingFa}";
                $this->atc->emitEmergencyLandingOutcome($locked, $targetIata, $targetNameFa, 'emergency_landed', $detailFa, $freq);

                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => null,
                    'flight_id' => $locked->id,
                    'match_airport_id' => $targetHub?->id,
                    'type' => MatchEventTypeEnum::EMERGENCY_DIVERSION,
                    'severity' => 'success',
                    'title_fa' => "✅ فرود اضطراری موفق پرواز {$locked->flight_number} در {$targetNameFa} ({$targetIata})",
                    'description_fa' => $detailFa,
                ]);
            }

            $this->finance->recalculateMatchLeaderboard($match);

            return $locked->fresh();
        });
    }

    /**
     * Automatically selects the highest-ranked reachable alternate airport and initiates diversion.
     *
     * @param  array<string, mixed>|null  $liveState
     */
    private function autoInitiateBestDiversion(Flight $flight, EmergencyTypeEnum $emergencyType, ?array $liveState = null): ?AtcRequest
    {
        $ranked = $this->findRankedAlternateAirports($flight, $liveState, $emergencyType, [], 15);

        $best = null;
        foreach ($ranked as $cand) {
            if ($cand['is_fuel_reachable'] && $cand['is_runway_suitable'] && ! $cand['notam_is_physical_hazard']) {
                $best = $cand;
                break;
            }
        }
        if ($best === null) {
            foreach ($ranked as $cand) {
                if ($cand['is_fuel_reachable'] && ! $cand['notam_is_physical_hazard']) {
                    $best = $cand;
                    break;
                }
            }
        }

        if ($best === null) {
            // No reachable airport: still declare emergency on transponder & radar so user sees critical state!
            $flight->update([
                'emergency_type' => $emergencyType,
                'emergency_severity' => 'critical',
                'emergency_started_at' => $flight->emergency_started_at ?? now(),
                'squawk_code' => $emergencyType->isMayday() ? '7700' : $flight->squawk_code,
            ]);

            return null;
        }

        return $this->initiateEmergencyDiversion(
            $flight,
            (string) $best['type'],
            (int) $best['id'],
            $emergencyType,
            'pilot_auto'
        );
    }

    /**
     * @param  array<string, mixed>  $metar
     * @return array<string, mixed>
     */
    private function scoreAlternateCandidate(
        GameMatch $match,
        Airline $airline,
        Airplane $plane,
        ?EmergencyTypeEnum $emg,
        string $type,
        int $id,
        string $iata,
        string $icao,
        string $nameFa,
        string $cityFa,
        string $countryFa,
        float $lat,
        float $lng,
        int $elevationFt,
        int $runwayLengthM,
        string $ilsCategory,
        int $minVisM,
        array $metar,
        bool $hasNotam,
        bool $notamIsPhysicalHazard,
        bool $isSanctioned,
        ?int $ownerAirlineId,
        ?string $ownerAirlineName,
        bool $isPlayerTower,
        bool $isOwnHub,
        bool $isAllianceHub,
        bool $hasMro,
        bool $isEtopsCritical,
        float $liveLat,
        float $liveLng,
        int $liveAltFt,
        int $remainingFuelKg,
        float $faultRunwayMult,
        float $speedFactor,
        float $fuelMult,
        float $excursionMargin,
        ?float $fireMinutesLeft,
    ): array {
        $distKm = max(15, (int) ceil($this->airspace->geodesicDistanceKm($liveLat, $liveLng, $lat, $lng)));
        $windKts = $this->safeRouteWind($match, $liveLat, $liveLng, $lat, $lng, min(28000, $liveAltFt));
        $etaGameMins = $this->estimateEmergencyDurationGameMinutes($distKm, $plane, $windKts, $speedFactor);

        $baseBurnKg = $this->safeEstimateFuelBurn($plane, (float) $distKm, $windKts);
        $fuelNeededKg = (int) ceil($baseBurnKg * $fuelMult * 1.05);
        $fuelRemAtDestKg = $remainingFuelKg - $fuelNeededKg;
        $isFuelReachable = $fuelRemAtDestKg >= 0;

        $surfaceMult = $this->surfaceMultiplier((string) ($metar['surface'] ?? 'DRY'));
        $requiredRunwayM = $plane->requiredLandingRunwayM($elevationFt, $surfaceMult, $faultRunwayMult);
        $isRunwaySuitable = $runwayLengthM >= $requiredRunwayM;
        $isRunwayMarginal = ! $isRunwaySuitable && $runwayLengthM >= (int) round($requiredRunwayM * $excursionMargin);

        $visM = (int) ($metar['visibility_m'] ?? 10000);
        $crosswindKts = abs((float) ($metar['crosswind_kts'] ?? 0.0));
        $isIlsSuitable = $visM >= $minVisM && $crosswindKts <= 35.0;

        $isMayday = $emg === null || $emg->isMayday();
        $icaoMaydayOverride = $isMayday && ! $notamIsPhysicalHazard && ($isSanctioned || $hasNotam);

        $score = 0.0;
        if ($notamIsPhysicalHazard) {
            $score -= 100000.0;
        }
        $score += $isFuelReachable ? 5000.0 : -50000.0;
        if ($isRunwaySuitable) {
            $score += 3000.0;
        } elseif ($isRunwayMarginal) {
            $score += 800.0;
        } else {
            $score -= 20000.0;
        }
        $score += $isIlsSuitable ? 800.0 : -600.0;

        $urgencyDistWeight = in_array($emg, [EmergencyTypeEnum::ONBOARD_FIRE, EmergencyTypeEnum::MEDICAL_EMERGENCY, EmergencyTypeEnum::MAYDAY_FUEL], true)
            ? 2.8
            : 1.4;
        $score -= ($distKm * $urgencyDistWeight);

        if ($fireMinutesLeft !== null) {
            $score += ($etaGameMins <= $fireMinutesLeft) ? 2500.0 : -15000.0;
        }

        if ($isOwnHub) {
            $score += 450.0;
        } elseif ($isAllianceHub) {
            $score += 250.0;
        }
        if ($hasMro) {
            $score += 150.0;
        }
        if ($isSanctioned) {
            $score -= 350.0;
        }
        if ($hasNotam && ! $notamIsPhysicalHazard) {
            $score -= 400.0;
        }

        $suitabilityLabelFa = match (true) {
            $notamIsPhysicalHazard => 'بسته (خطر فیزیکی / خاکستر آتشفشانی)',
            ! $isFuelReachable => 'خارج از بُرد سوخت باقی‌مانده',
            ! $isRunwaySuitable && ! $isRunwayMarginal => 'باند بسیار کوتاه (خطرناک)',
            $isRunwaySuitable && $isIlsSuitable && $icaoMaydayOverride => 'مناسب با اولویت بشردوستانه ICAO MAYDAY',
            $isRunwaySuitable && $isIlsSuitable => 'ایده‌آل (باند، سوخت و ILS مناسب)',
            $isRunwaySuitable => 'قابل فرود (احتیاط جوی / دید محدود)',
            default => 'باند کوتاه — ریسک خروج از باند (Incident)',
        };

        return [
            'type' => $type,
            'id' => $id,
            'iata' => $iata,
            'icao' => $icao,
            'name_fa' => $nameFa,
            'city_fa' => $cityFa,
            'country_fa' => $countryFa,
            'lat' => $lat,
            'lng' => $lng,
            'distance_km' => $distKm,
            'eta_game_minutes' => $etaGameMins,
            'fuel_needed_kg' => $fuelNeededKg,
            'fuel_remaining_at_dest_kg' => $fuelRemAtDestKg,
            'is_fuel_reachable' => $isFuelReachable,
            'runway_length_m' => $runwayLengthM,
            'required_runway_m' => $requiredRunwayM,
            'is_runway_suitable' => $isRunwaySuitable,
            'is_runway_marginal' => $isRunwayMarginal,
            'metar' => $metar,
            'ils_category' => $ilsCategory,
            'is_ils_suitable' => $isIlsSuitable,
            'has_notam' => $hasNotam,
            'notam_is_physical_hazard' => $notamIsPhysicalHazard,
            'is_sanctioned' => $isSanctioned,
            'icao_mayday_override' => $icaoMaydayOverride,
            'owner_airline_id' => $ownerAirlineId,
            'owner_airline_name' => $ownerAirlineName,
            'is_player_tower' => $isPlayerTower,
            'is_etops_critical' => $isEtopsCritical,
            'score' => (int) round($score),
            'suitability_label_fa' => $suitabilityLabelFa,
        ];
    }

    private function pickTechnicalFaultType(float $condition): EmergencyTypeEnum
    {
        $roll = random_int(1, 100);
        if ($condition < 35.0 && $roll <= 18) {
            return EmergencyTypeEnum::ONBOARD_FIRE;
        }
        if ($roll <= 32) {
            return EmergencyTypeEnum::ENGINE_FAILURE;
        }
        if ($roll <= 57) {
            return EmergencyTypeEnum::HYDRAULIC_FAULT;
        }
        if ($roll <= 75) {
            return EmergencyTypeEnum::CABIN_DEPRESSURIZATION;
        }
        if ($roll <= 91) {
            return EmergencyTypeEnum::AVIONICS_FAULT;
        }

        return EmergencyTypeEnum::ONBOARD_FIRE;
    }

    private function rollProbability(float $prob): bool
    {
        if ($prob <= 0.0) {
            return false;
        }
        if ($prob >= 1.0) {
            return true;
        }

        return (random_int(1, 1_000_000) / 1_000_000.0) <= $prob;
    }

    /**
     * @return Collection<int, DiversionAirport>
     */
    private function allDiversionAirports(): Collection
    {
        $appId = spl_object_id(app());
        if (! isset(self::$diversionAirportsByApp[$appId])) {
            self::$diversionAirportsByApp = [$appId => DiversionAirport::all()];
        }

        return self::$diversionAirportsByApp[$appId];
    }

    private function surfaceMultiplier(string $surface): float
    {
        return match (strtoupper($surface)) {
            'CONTAMINATED' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
            'WET' => (float) config('game.emergency.wet_runway_factor', 1.15),
            default => 1.0,
        };
    }

    private function estimateEmergencyDurationGameMinutes(int $distKm, Airplane $plane, float $windKts, float $speedFactor): int
    {
        $tasKts = max(120.0, ((float) $plane->speed_kmh) * $speedFactor * self::KM_TO_NM);
        $gsKmh = max(160.0, ($tasKts + $windKts) / self::KM_TO_NM);

        return max(8, (int) ceil(($distKm / $gsKmh) * 60.0 + 7.0));
    }

    private function safeEstimateFuelBurn(Airplane $plane, float $distKm, float $windKts): int
    {
        try {
            if (method_exists($this->geo, 'estimateFuelBurnKg')) {
                return (int) $this->geo->estimateFuelBurnKg($plane, $distKm, $windKts);
            }
        } catch (\Throwable) {
        }

        $burnPerKm = max(0.15, (float) $plane->fuel_burn_kg_per_km);
        $tasKts = max(120.0, ((float) $plane->speed_kmh) * self::KM_TO_NM);
        $gsKts = max(90.0, $tasKts + $windKts);

        return (int) ceil($distKm * $burnPerKm * max(0.75, min(1.45, $tasKts / $gsKts)));
    }

    /**
     * @return array<string, mixed>
     */
    private function safeHubMetar(GameMatch $match, string $iata): array
    {
        try {
            if (method_exists($this->weather, 'getHubMetar')) {
                return $this->weather->getHubMetar($match, $iata);
            }
        } catch (\Throwable) {
        }

        return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'gust_kts' => 0, 'crosswind_kts' => 3, 'visibility_m' => 10000, 'surface' => 'DRY', 'qnh_hpa' => 1013, 'is_storm' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private function safeDiversionMetar(GameMatch $match, DiversionAirport $div): array
    {
        try {
            if (method_exists($this->weather, 'getDiversionMetar')) {
                return $this->weather->getDiversionMetar($match, $div);
            }
        } catch (\Throwable) {
        }

        return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'gust_kts' => 0, 'crosswind_kts' => 3, 'visibility_m' => 10000, 'surface' => 'DRY', 'qnh_hpa' => 1013, 'is_storm' => false];
    }

    private function safeRouteWind(GameMatch $match, float $lat1, float $lng1, float $lat2, float $lng2, int $altFt): float
    {
        try {
            if (method_exists($this->weather, 'routeWindComponentKts')) {
                return (float) $this->weather->routeWindComponentKts($match, $lat1, $lng1, $lat2, $lng2, $altFt);
            }
        } catch (\Throwable) {
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $metar
     * @return array<string, mixed>
     */
    private function safeSelectHubRunway(string $iata, array $metar, ?int $minLengthM = null): array
    {
        try {
            if (method_exists($this->runways, 'selectActiveRunway')) {
                return $this->runways->selectActiveRunway($iata, $metar, $minLengthM);
            }
        } catch (\Throwable) {
        }

        return $this->runways->forIata($iata) ?? ['runway_id' => '09', 'heading_deg' => 90, 'length_m' => 3500];
    }

    /**
     * @return array<string, mixed>
     */
    private function safeDiversionRunwaySpec(DiversionAirport $div): array
    {
        try {
            if (method_exists($this->runways, 'buildDiversionRunwaySpec')) {
                return $this->runways->buildDiversionRunwaySpec($div);
            }
        } catch (\Throwable) {
        }

        return [
            'runway_id' => $div->runway_id,
            'reciprocal_id' => $div->reciprocal_id,
            'heading_deg' => (float) $div->runway_heading_deg,
            'length_m' => (int) $div->runway_length_m,
            'threshold_a' => $div->threshold_start_json,
            'threshold_b' => $div->threshold_end_json,
            'elevation_ft' => (int) $div->elevation_ft,
        ];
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

    /**
     * @param  array<int, mixed>|null  $existing
     * @param  array{0: float, 1: float}  $pt
     * @return array<int, array{0: float, 1: float}>
     */
    private function appendFlownPoint(?array $existing, array $pt): array
    {
        $list = is_array($existing) ? $existing : [];
        $list[] = [round($pt[0], 5), round($pt[1], 5)];

        return $list;
    }
}
