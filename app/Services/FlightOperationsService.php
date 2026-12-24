<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\FlightSchedule;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use App\Models\Notam;
use App\Models\RouteContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FlightOperationsService
{
    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly ContractNegotiationService $contracts,
        private readonly FleetManagementService $fleet,
        private readonly AirspaceRoutingService $airspace,
        private readonly RunwayGeometryService $runways,
        private readonly AtcRadioService $atc,
        private readonly TcasAndFuelSafetyService $safety,
        private readonly WeatherAndWindService $weather,
        private readonly TrajectoryBuilderService $trajectoryBuilder,
        private readonly TrajectoryEvaluator $evaluator,
    ) {}

    /**
     * Checks whether $airline holds a valid operating permit at $airport
     * (optionally validating strict 2-mode passenger_rights vs cargo_rights on contracts).
     *
     * @return array{allowed: bool, source: ?string, reason: ?string}
     */
    public function hasAirportOperatingPermit(
        GameMatch $match,
        Airline $airline,
        MatchAirport $airport,
        ?FlightModeEnum $mode = null,
    ): array {
        $airport->loadMissing(['airport', 'ownerAirline']);
        $iata = $airport->airport->iata_code;
        $city = $airport->airport->city_fa;

        // 1. Blanket NOTAM Airspace Closure blocks ALL civil flights (including issuer & allies!)
        $activeNotam = $airport->activeNotam();
        if ($activeNotam) {
            return [
                'allowed' => false,
                'source' => null,
                'reason' => "حریم هوایی {$city} ({$iata}) تحت نوتام {$activeNotam->notam_code} ({$activeNotam->reason_fa}) کاملاً بسته است.",
            ];
        }

        // 2. Targeted Sanction check
        if ($airport->owner_airline_id && $airport->owner_airline_id !== $airline->id) {
            if ($this->contracts->isSanctionedBetween($match, $airline->id, $airport->owner_airline_id)) {
                return [
                    'allowed' => false,
                    'source' => null,
                    'reason' => "به دلیل تحریم هوایی فعال، مجوز عملیات در فرودگاه {$city} ({$iata}) مسدود است.",
                ];
            }
        }

        if ($airport->owner_airline_id === $airline->id) {
            return ['allowed' => true, 'source' => 'home', 'reason' => null];
        }

        $contractsQuery = RouteContract::where('game_match_id', $match->id)
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->where(function ($q) use ($airport): void {
                $q->where('origin_match_airport_id', $airport->id)
                    ->orWhere('destination_match_airport_id', $airport->id);
            })
            ->where(function ($q) use ($airline): void {
                $q->where('proposer_airline_id', $airline->id)
                    ->orWhere(fn ($r) => $r->where('target_airline_id', $airline->id)->where('is_reciprocal', true));
            });

        if ($mode === FlightModeEnum::CARGO) {
            $contractsQuery->where('cargo_rights', true);
        } elseif ($mode === FlightModeEnum::PASSENGER) {
            $contractsQuery->where('passenger_rights', true);
        }

        if ($contractsQuery->exists()) {
            return ['allowed' => true, 'source' => 'contract', 'reason' => null];
        }

        if ($airline->alliance_id !== null && $airport->ownerAirline && $airport->ownerAirline->alliance_id === $airline->alliance_id) {
            return ['allowed' => true, 'source' => 'alliance', 'reason' => null];
        }

        $modeHint = match ($mode) {
            FlightModeEnum::CARGO => ' (حقوق پروازی باری CARGO)',
            FlightModeEnum::PASSENGER => ' (حقوق پروازی مسافری PASSENGER)',
            default => '',
        };

        return [
            'allowed' => false,
            'source' => null,
            'reason' => "ایرلاین شما در فرودگاه {$city} ({$iata}) قرارداد فعال{$modeHint} یا مجوز اتحاد ندارد.",
        ];
    }

    /**
     * Returns all MatchAirports in $match where $airline currently holds valid operating permission.
     *
     * @return Collection<int, MatchAirport>
     */
    public function permittedAirportsForAirline(GameMatch $match, Airline $airline, ?FlightModeEnum $mode = null): Collection
    {
        $airports = $match->matchAirports()->with(['airport', 'ownerAirline'])->get();

        return $airports->filter(
            fn (MatchAirport $ma) => $this->hasAirportOperatingPermit($match, $airline, $ma, $mode)['allowed']
        )->values();
    }

    /**
     * Validates real physical runway length in meters (with elevation density altitude + METAR wet/contaminated factor)
     * plus ILS visibility minimums.
     *
     * @param  array<string, mixed>|null  $metar
     * @return array{ok: bool, required_m: int, available_m: int, reason_fa: ?string}
     */
    public function validateRunwayLengthForAirport(
        Airplane $plane,
        MatchAirport $airport,
        bool $isTakeoff = true,
        ?array $metar = null,
    ): array {
        $airport->loadMissing('airport');
        $elevFt = (int) ($airport->airport?->elevation_ft ?? 0);
        $surfaceMult = $this->surfaceMultiplier((string) ($metar['surface'] ?? 'DRY'));
        $requiredM = $isTakeoff
            ? $plane->requiredTakeoffRunwayM($elevFt, $surfaceMult)
            : $plane->requiredLandingRunwayM($elevFt, $surfaceMult);
        $availableM = $airport->runwayLengthM();
        $iata = (string) ($airport->airport?->iata_code ?? '');

        if ($availableM < $requiredM) {
            $opFa = $isTakeoff ? 'تیک‌آف' : 'فرود';

            return [
                'ok' => false,
                'required_m' => $requiredM,
                'available_m' => $availableM,
                'reason_fa' => "طول باند فرودگاه {$iata} (".number_format($availableM)." متر) برای {$opFa} هواپیمای {$plane->name} (نیازمند ".number_format($requiredM).' متر با احتساب ارتفاع و سطح باند) کافی نیست.',
            ];
        }

        if ($metar !== null) {
            $visM = (int) ($metar['visibility_m'] ?? 10000);
            $minVisM = $airport->minVisibilityMeters();
            if ($visM < $minVisM) {
                $ilsLabel = str_replace('_', ' ', $airport->ilsCategory());

                return [
                    'ok' => false,
                    'required_m' => $requiredM,
                    'available_m' => $availableM,
                    'reason_fa' => "دید افقی فعلی فرودگاه {$iata} ({$visM} متر) کمتر از حداقل دید مجاز سیستم {$ilsLabel} ({$minVisM} متر) است.",
                ];
            }
        }

        return [
            'ok' => true,
            'required_m' => $requiredM,
            'available_m' => $availableM,
            'reason_fa' => null,
        ];
    }

    /**
     * Evaluates strict 2-mode eligibility of a Cargo Charter or VIP Charter order for $airline:
     * - Cargo orders strictly require canCarryCargo() (pure Cargo or P2F freighter, ZERO belly cargo!)
     * - VIP Charter orders strictly require canFlyVipCharter() (Private Jet or ALL_VIP ONLY!)
     * - Physical runway length checked in real meters (no legacy min_runway_level).
     *
     * @param  Collection<int, AirlineAirplane>  $idleAircraft
     * @return array<string, mixed>
     */
    public function evaluateFreightOrderEligibility(
        GameMatch $match,
        Airline $airline,
        FreightOrder $order,
        Collection $idleAircraft,
    ): array {
        $order->loadMissing(['originAirport.airport', 'originAirport.ownerAirline', 'destinationAirport.airport', 'destinationAirport.ownerAirline']);
        $requiredMode = $order->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;

        $origPermit = $this->hasAirportOperatingPermit($match, $airline, $order->originAirport, $requiredMode);
        $destPermit = $this->hasAirportOperatingPermit($match, $airline, $order->destinationAirport, $requiredMode);

        $samplePlane = $idleAircraft->first()?->airplane;
        $detourKm = 0;
        $avoided = [];
        if ($samplePlane) {
            $previewRoute = $this->airspace->planRoute($match, $airline, $order->originAirport, $order->destinationAirport, $samplePlane);
            $detourKm = $previewRoute['detour_distance_km'];
            $avoided = $previewRoute['avoided_countries'];
        }

        if (! $origPermit['allowed']) {
            $isNotam = str_contains((string) $origPermit['reason'], 'نوتام');
            $isSanction = str_contains((string) $origPermit['reason'], 'تحریم');

            return [
                'status' => $isNotam ? 'notam_closed' : ($isSanction ? 'sanctioned' : 'missing_origin_permit'),
                'status_label_fa' => $isNotam ? '⚠ بسته (NOTAM)' : ($isSanction ? 'مسدود (تحریم)' : 'فاقد قرارداد مبدأ'),
                'reason_fa' => $origPermit['reason'],
                'origin_permit' => $origPermit,
                'dest_permit' => $destPermit,
                'ready_aircraft_ids' => [],
                'ferry_aircraft_ids' => [],
                'detour_distance_km' => $detourKm,
                'avoided_countries' => $avoided,
            ];
        }

        if (! $destPermit['allowed']) {
            $isNotam = str_contains((string) $destPermit['reason'], 'نوتام');
            $isSanction = str_contains((string) $destPermit['reason'], 'تحریم');

            return [
                'status' => $isNotam ? 'notam_closed' : ($isSanction ? 'sanctioned' : 'missing_dest_permit'),
                'status_label_fa' => $isNotam ? '⚠ بسته (NOTAM)' : ($isSanction ? 'مسدود (تحریم)' : 'فاقد قرارداد مقصد'),
                'reason_fa' => $destPermit['reason'],
                'origin_permit' => $origPermit,
                'dest_permit' => $destPermit,
                'ready_aircraft_ids' => [],
                'ferry_aircraft_ids' => [],
                'detour_distance_km' => $detourKm,
                'avoided_countries' => $avoided,
            ];
        }

        $zones = $this->airspace->activeNoFlyZonesForAirline($match, $airline);
        $readyIds = [];
        $ferryIds = [];

        foreach ($idleAircraft as $ac) {
            $ac->loadMissing('airplane');
            $plane = $ac->airplane;

            if ($ac->isGroundedAtDiversion()) {
                continue;
            }

            // STRICT 2-MODE ENFORCEMENT
            if ($order->isVipCharter()) {
                if (! $ac->canFlyVipCharter() || (int) $ac->vip_seats < (int) $order->vip_pax_count) {
                    continue;
                }
            } else {
                if (! $ac->canCarryCargo() || $ac->effectiveCargoCapacityKg() < (int) $order->weight_kg) {
                    continue;
                }
            }

            // Real physical runway length check in meters
            if (! $this->validateRunwayLengthForAirport($plane, $order->originAirport, true)['ok']
                || ! $this->validateRunwayLengthForAirport($plane, $order->destinationAirport, false)['ok']) {
                continue;
            }

            $route = $this->airspace->planRoute($match, $airline, $order->originAirport, $order->destinationAirport, $plane, $zones);
            if ($route['path_blocked'] || ! $route['within_range']) {
                continue;
            }

            if ($ac->current_match_airport_id === $order->origin_match_airport_id) {
                $readyIds[] = $ac->id;
            } else {
                $ac->loadMissing('currentAirport.airport');
                if ($ac->currentAirport && ! $ac->currentAirport->isUnderNotam()) {
                    $ferryRoute = $this->airspace->planRoute($match, $airline, $ac->currentAirport, $order->originAirport, $plane, $zones);
                    if (! $ferryRoute['path_blocked'] && $ferryRoute['within_range']) {
                        $ferryIds[] = $ac->id;
                    }
                }
            }
        }

        if (! empty($readyIds)) {
            return [
                'status' => 'ready',
                'status_label_fa' => 'واجد شرایط (آماده اعزام)',
                'reason_fa' => null,
                'origin_permit' => $origPermit,
                'dest_permit' => $destPermit,
                'ready_aircraft_ids' => $readyIds,
                'ferry_aircraft_ids' => $ferryIds,
                'detour_distance_km' => $detourKm,
                'avoided_countries' => $avoided,
            ];
        }

        if (! empty($ferryIds)) {
            $origIata = $order->originAirport->airport->iata_code;

            return [
                'status' => 'needs_ferry',
                'status_label_fa' => "نیاز به انتقال به {$origIata}",
                'reason_fa' => "هواپیمای مناسبی دارید اما در فرودگاه {$origIata} حضور ندارد. ابتدا پرواز انتقال خالی (Ferry) اعزام کنید.",
                'origin_permit' => $origPermit,
                'dest_permit' => $destPermit,
                'ready_aircraft_ids' => [],
                'ferry_aircraft_ids' => $ferryIds,
                'detour_distance_km' => $detourKm,
                'avoided_countries' => $avoided,
            ];
        }

        $roleReqFa = $order->isVipCharter()
            ? 'جت خصوصی یا هواپیمای تمام‌VIP آزاد با ظرفیت صندلی VIP کافی'
            : 'هواپیمای باری اختصاصی (Cargo / P2F) آزاد با ظرفیت بار کافی';

        return [
            'status' => 'no_capable_aircraft',
            'status_label_fa' => 'ناوگان آزاد مناسب موجود نیست',
            'reason_fa' => "هیچ {$roleReqFa} با طول باند و بُرد کافی در دسترس نیست.",
            'origin_permit' => $origPermit,
            'dest_permit' => $destPermit,
            'ready_aircraft_ids' => [],
            'ferry_aircraft_ids' => [],
            'detour_distance_km' => $detourKm,
            'avoided_countries' => $avoided,
        ];
    }

    /**
     * Computes live operational gate/runway occupancy at a MatchAirport against its max_slots cap.
     *
     * @return array{occupied: int, max: int, available: int, ratio: float, status: string}
     */
    public function liveOperationalSlotStats(MatchAirport $airport): array
    {
        $graceSec = (int) config('game.airspace.slot_turnaround_grace_seconds', 60);
        $cutoff = now()->subSeconds($graceSec);

        $departing = Flight::where('game_match_id', $airport->game_match_id)
            ->where('origin_match_airport_id', $airport->id)
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
            ->count();

        $arriving = Flight::where('game_match_id', $airport->game_match_id)
            ->where('destination_match_airport_id', $airport->id)
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::OFFBOARDING])
            ->count();

        $returningHere = Flight::where('game_match_id', $airport->game_match_id)
            ->where('origin_match_airport_id', $airport->id)
            ->where('status', FlightStatusEnum::RETURNING)
            ->count();

        $recentTurnaround = Flight::where('game_match_id', $airport->game_match_id)
            ->where('destination_match_airport_id', $airport->id)
            ->where('status', FlightStatusEnum::LANDED)
            ->where('landed_at', '>=', $cutoff)
            ->count();

        $occupied = $departing + $arriving + $returningHere + $recentTurnaround;
        $max = max(1, (int) $airport->max_slots);
        $available = max(0, $max - $occupied);
        $ratio = round(min(1.5, $occupied / $max), 2);
        $status = $occupied >= $max ? 'full' : ($occupied >= max(1, $max - 1) ? 'busy' : 'ok');

        return [
            'occupied' => $occupied,
            'max' => $max,
            'available' => $available,
            'ratio' => $ratio,
            'status' => $status,
        ];
    }

    /**
     * Creates a recurring A<->B flight schedule with STRICT 2-mode separation (PASSENGER vs CARGO)
     * and real physical runway length (meters) validation.
     */
    public function createRecurringSchedule(
        Airline $airline,
        RouteContract $contract,
        AirlineAirplane $aircraft,
        float $ecoPrice,
        float $bizPrice,
        float $vipPrice,
        float $genCargoRate,
        float $expCargoRate,
        int $fuelReservePct = 15,
    ): FlightSchedule {
        $match = $airline->gameMatch;

        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('این هواپیما در اختیار ایرلاین شما نیست.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE || $aircraft->isGroundedAtDiversion()) {
            throw new RuntimeException('این هواپیما هم‌اکنون مشغول پرواز، سرویس، خط دیگری یا زمین‌گیر در فرودگاه جایگزین است.');
        }

        if (! $contract->canAirlineFly($airline)) {
            throw new RuntimeException('قرارداد این مسیر فعال نیست یا مجوز پرواز برای ایرلاین شما ندارد.');
        }

        $contract->loadMissing(['originAirport.airport', 'destinationAirport.airport', 'originAirport.ownerAirline', 'destinationAirport.ownerAirline']);
        $aircraft->loadMissing(['airplane', 'currentAirport.airport']);

        // STRICT 2-MODE LOCKING
        $mode = $aircraft->effectiveFlightMode();
        $tier = $aircraft->effectiveSubMode();

        if (! $contract->allowsFlightMode($mode)) {
            $modeFa = $mode->labelFa();
            throw new RuntimeException("این قرارداد حقوق پروازی برای حالت {$modeFa} ندارد! برای این هواپیما قرارداد با مجوز مناسب ببندید.");
        }

        if ($contract->proposer_airline_id === $airline->id) {
            $origin = $contract->originAirport;
            $destination = $contract->destinationAirport;
        } else {
            $origin = $contract->destinationAirport;
            $destination = $contract->originAirport;
        }

        $origPermit = $this->hasAirportOperatingPermit($match, $airline, $origin, $mode);
        if (! $origPermit['allowed']) {
            throw new RuntimeException($origPermit['reason'] ?? 'مجوز عملیات در فرودگاه مبدأ معتبر نیست.');
        }
        $destPermit = $this->hasAirportOperatingPermit($match, $airline, $destination, $mode);
        if (! $destPermit['allowed']) {
            throw new RuntimeException($destPermit['reason'] ?? 'مجوز عملیات در فرودگاه مقصد معتبر نیست.');
        }

        // STRICT ANTI-TELEPORTATION
        if ($aircraft->current_match_airport_id === $origin->id) {
            $initialLeg = 'outbound';
        } elseif ($aircraft->current_match_airport_id === $destination->id) {
            $initialLeg = 'inbound';
        } else {
            $currentIata = $aircraft->currentAirport?->airport?->iata_code ?? 'نامشخص';
            throw new RuntimeException(
                "تله‌پورت هواپیما مجاز نیست! هواپیمای {$aircraft->callsign} هم‌اکنون در فرودگاه {$currentIata} پارک شده است. "
                ."برای آغاز این خط، ابتدا یک پرواز انتقال خالی (Ferry Flight) به {$origin->airport->iata_code} یا {$destination->airport->iata_code} انجام دهید."
            );
        }

        // Real physical runway length check in meters (both directions!)
        $rwyCheckOrig = $this->validateRunwayLengthForAirport($aircraft->airplane, $origin, true);
        if (! $rwyCheckOrig['ok']) {
            throw new RuntimeException((string) $rwyCheckOrig['reason_fa']);
        }
        $rwyCheckDest = $this->validateRunwayLengthForAirport($aircraft->airplane, $destination, true);
        if (! $rwyCheckDest['ok']) {
            throw new RuntimeException((string) $rwyCheckDest['reason_fa']);
        }

        // Route distance & range check WITH strict 0%-intrusion real polygon routing!
        $routePlan = $this->airspace->planRoute($match, $airline, $origin, $destination, $aircraft->airplane);
        if ($routePlan['path_blocked']) {
            throw new RuntimeException('محاصره کامل هوایی! هیچ مسیر آزادی بدون ورود به خاک یا حریم هوایی کشورهای تحریم‌کننده یا تحت نوتام وجود ندارد.');
        }
        if (! $routePlan['within_range']) {
            if ($routePlan['is_detoured']) {
                $avoidedNames = collect($routePlan['avoided_countries'])->pluck('country_fa')->implode('، ');
                throw new RuntimeException(
                    "بُرد هواپیمای {$aircraft->airplane->name} ({$aircraft->airplane->range_km} کیلومتر) برای مسیر دور زدن ({$avoidedNames}) کافی نیست "
                    ."(مسافت مستقیم {$routePlan['direct_distance_km']} کیلومتر + {$routePlan['detour_distance_km']} کیلومتر دور زدن = {$routePlan['actual_distance_km']} کیلومتر)."
                );
            }
            throw new RuntimeException("بُرد هواپیمای {$aircraft->airplane->name} ({$aircraft->airplane->range_km} کیلومتر) برای این مسیر ({$routePlan['actual_distance_km']} کیلومتر) کافی نیست.");
        }

        // Zero out opposite-mode prices strictly!
        [$cleanEco, $cleanBiz, $cleanVip, $cleanGen, $cleanExp] = $this->sanitizeStrictModePrices(
            $mode,
            $tier,
            $ecoPrice,
            $bizPrice,
            $vipPrice,
            $genCargoRate,
            $expCargoRate
        );

        $allowedReserves = array_unique(array_merge(config('game.fuel.allowed_reserve_pcts', [10, 15, 25]), [10, 15, 25, 35]));
        $reserve = in_array($fuelReservePct, $allowedReserves, true)
            ? $fuelReservePct
            : (int) config('game.fuel.default_reserve_pct', 15);

        return DB::transaction(function () use (
            $match,
            $airline,
            $contract,
            $aircraft,
            $origin,
            $destination,
            $mode,
            $tier,
            $initialLeg,
            $cleanEco,
            $cleanBiz,
            $cleanVip,
            $cleanGen,
            $cleanExp,
            $reserve,
        ): FlightSchedule {
            $schedule = FlightSchedule::create([
                'game_match_id' => $match->id,
                'airline_id' => $airline->id,
                'route_contract_id' => $contract->id,
                'airline_airplane_id' => $aircraft->id,
                'flight_mode' => $mode,
                'service_tier' => $tier,
                'outbound_origin_id' => $origin->id,
                'outbound_destination_id' => $destination->id,
                'eco_price' => $cleanEco,
                'biz_price' => $cleanBiz,
                'vip_price' => $cleanVip,
                'general_cargo_rate_per_kg' => $cleanGen,
                'express_cargo_rate_per_kg' => $cleanExp,
                'fuel_reserve_pct' => $reserve,
                'is_active' => true,
                'next_leg' => $initialLeg,
                'next_departure_at' => now()->addSeconds(12),
            ]);

            $aircraft->update([
                'status' => AirlineAirplaneStatusEnum::SCHEDULED,
            ]);

            return $schedule;
        });
    }

    public function updateSchedulePricing(
        Airline $airline,
        FlightSchedule $schedule,
        float $ecoPrice,
        float $bizPrice,
        float $vipPrice,
        float $genCargoRate,
        float $expCargoRate,
        ?int $fuelReservePct = null,
    ): FlightSchedule {
        if ($schedule->airline_id !== $airline->id) {
            throw new RuntimeException('دسترسی غیرمجاز به خط پروازی.');
        }

        $schedule->loadMissing('airlineAirplane.airplane');
        $mode = $schedule->airlineAirplane?->effectiveFlightMode() ?? $schedule->flight_mode ?? FlightModeEnum::PASSENGER;
        $tier = $schedule->airlineAirplane?->effectiveSubMode() ?? $schedule->service_tier ?? FlightSubModeEnum::REGULAR;

        [$cleanEco, $cleanBiz, $cleanVip, $cleanGen, $cleanExp] = $this->sanitizeStrictModePrices(
            $mode,
            $tier,
            $ecoPrice,
            $bizPrice,
            $vipPrice,
            $genCargoRate,
            $expCargoRate
        );

        $payload = [
            'flight_mode' => $mode,
            'service_tier' => $tier,
            'eco_price' => $cleanEco,
            'biz_price' => $cleanBiz,
            'vip_price' => $cleanVip,
            'general_cargo_rate_per_kg' => $cleanGen,
            'express_cargo_rate_per_kg' => $cleanExp,
        ];

        $allowedReserves = array_unique(array_merge(config('game.fuel.allowed_reserve_pcts', [10, 15, 25]), [10, 15, 25, 35]));
        if ($fuelReservePct !== null && in_array($fuelReservePct, $allowedReserves, true)) {
            $payload['fuel_reserve_pct'] = $fuelReservePct;
        }

        $schedule->update($payload);

        return $schedule->fresh();
    }

    public function stopSchedule(Airline $airline, FlightSchedule $schedule): void
    {
        if ($schedule->airline_id !== $airline->id) {
            throw new RuntimeException('دسترسی غیرمجاز.');
        }

        DB::transaction(function () use ($schedule): void {
            $schedule->update(['is_active' => false]);
            $aircraft = $schedule->airlineAirplane;
            if ($aircraft && $aircraft->status === AirlineAirplaneStatusEnum::SCHEDULED) {
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);
            }
        });
    }

    /**
     * Dispatches a real physical Empty Positioning (Ferry) Flight from the aircraft's current hub
     * to any permitted destination hub — zero teleportation, real fuel burn, full trajectory.
     */
    public function dispatchFerryFlight(Airline $airline, AirlineAirplane $aircraft, MatchAirport $destination): Flight
    {
        $match = $airline->gameMatch;

        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('این هواپیما در اختیار ایرلاین شما نیست.');
        }

        if ($aircraft->isGroundedAtDiversion()) {
            return $this->dispatchFerryFromDiversion($airline, $aircraft, $destination);
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
            throw new RuntimeException('برای پرواز انتقال خالی (Ferry Flight)، هواپیما باید در وضعیت آزاد (Idle) باشد.');
        }

        if ($destination->game_match_id !== $match->id) {
            throw new RuntimeException('فرودگاه مقصد متعلق به این مسابقه نیست.');
        }

        $aircraft->loadMissing(['airplane', 'currentAirport.airport']);
        $origin = $aircraft->currentAirport;

        if (! $origin) {
            throw new RuntimeException('موقعیت فعلی هواپیما مشخص نیست.');
        }

        if ($origin->id === $destination->id) {
            throw new RuntimeException("هواپیمای {$aircraft->callsign} هم‌اکنون در فرودگاه {$destination->airport->iata_code} حضور دارد.");
        }

        $originNotam = $origin->activeNotam();
        if ($originNotam) {
            throw new RuntimeException("حریم هوایی فرودگاه مبدأ ({$origin->airport->iata_code}) تحت نوتام {$originNotam->notam_code} بسته است و اجازه تیک‌آف صادر نمی‌شود.");
        }

        $destination->loadMissing(['airport', 'ownerAirline']);

        $destPermit = $this->hasAirportOperatingPermit($match, $airline, $destination);
        if (! $destPermit['allowed']) {
            throw new RuntimeException($destPermit['reason'] ?? 'مجوز فرود در فرودگاه مقصد وجود ندارد.');
        }

        if ($origin->isUnderStorm() || $destination->isUnderStorm()) {
            throw new RuntimeException('به دلیل طوفان جوی در مبدأ یا مقصد، اعزام پرواز انتقال خالی موقتاً امکان‌پذیر نیست.');
        }

        $origMetar = $this->weather->getHubMetar($match, $origin->airport->iata_code);
        $destMetar = $this->weather->getHubMetar($match, $destination->airport->iata_code);

        $rwyCheckOrig = $this->validateRunwayLengthForAirport($aircraft->airplane, $origin, true, $origMetar);
        if (! $rwyCheckOrig['ok']) {
            throw new RuntimeException((string) $rwyCheckOrig['reason_fa']);
        }
        $rwyCheckDest = $this->validateRunwayLengthForAirport($aircraft->airplane, $destination, false, $destMetar);
        if (! $rwyCheckDest['ok']) {
            throw new RuntimeException((string) $rwyCheckDest['reason_fa']);
        }

        $routePlan = $this->airspace->planRoute($match, $airline, $origin, $destination, $aircraft->airplane);
        if ($routePlan['path_blocked']) {
            throw new RuntimeException("محاصره کامل هوایی! هیچ مسیر آزادی بدون ورود به حریم هوایی بسته به مقصد {$destination->airport->iata_code} وجود ندارد.");
        }
        if (! $routePlan['within_range']) {
            $extraTxt = $routePlan['is_detoured']
                ? " (شامل +{$routePlan['detour_distance_km']} کیلومتر دور زدن)"
                : '';
            throw new RuntimeException("بُرد هواپیمای {$aircraft->airplane->name} ({$aircraft->airplane->range_km} کیلومتر) برای انتقال خالی به {$destination->airport->iata_code} ({$routePlan['actual_distance_km']} کیلومتر{$extraTxt}) کافی نیست.");
        }

        return DB::transaction(function () use ($match, $airline, $aircraft, $origin, $destination, $routePlan, $origMetar, $destMetar): Flight {
            $lockedAircraft = AirlineAirplane::where('id', $aircraft->id)->lockForUpdate()->firstOrFail();
            if ($lockedAircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
                throw new RuntimeException('این هواپیما هم‌اکنون به مأموریت دیگری اختصاص یافته است.');
            }

            return $this->createFlightWithTrajectory(
                match: $match,
                airline: $airline,
                aircraft: $lockedAircraft,
                origin: $origin,
                destination: $destination,
                flightType: FlightTypeEnum::FERRY,
                mode: $lockedAircraft->effectiveFlightMode(),
                tier: $lockedAircraft->effectiveSubMode(),
                routePlan: $routePlan,
                origMetar: $origMetar,
                destMetar: $destMetar,
                reservePct: (int) config('game.fuel.default_reserve_pct', 15),
                extraAttributes: ['gross_revenue' => 0],
            );
        });
    }

    /**
     * Dispatches a real physical Ferry recovery flight from a DIVERTED_GROUNDED aircraft's alternate airport
     * (either one of the 77 DiversionAirports or an alternate MatchAirport hub) back to $targetHub — ZERO teleport!
     */
    public function dispatchFerryFromDiversion(
        Airline $airline,
        AirlineAirplane $aircraft,
        MatchAirport $targetHub,
    ): Flight {
        $match = $airline->gameMatch;

        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('این هواپیما در اختیار ایرلاین شما نیست.');
        }

        if (! $aircraft->isGroundedAtDiversion()) {
            throw new RuntimeException('این هواپیما در وضعیت زمین‌گیر پس از فرود اضطراری (Diverted Grounded) نیست.');
        }

        if ($targetHub->game_match_id !== $match->id) {
            throw new RuntimeException('فرودگاه مقصد متعلق به این مسابقه نیست.');
        }

        $aircraft->loadMissing(['airplane', 'currentAirport.airport', 'currentDiversionAirport']);
        $targetHub->loadMissing(['airport', 'ownerAirline']);

        $destPermit = $this->hasAirportOperatingPermit($match, $airline, $targetHub);
        if (! $destPermit['allowed']) {
            throw new RuntimeException($destPermit['reason'] ?? 'مجوز فرود در فرودگاه مقصد وجود ندارد.');
        }

        if ($targetHub->isUnderStorm()) {
            throw new RuntimeException('فرودگاه مقصد درگیر طوفان است؛ اندکی صبر کنید.');
        }

        $divAirport = $aircraft->currentDiversionAirport;
        $plane = $aircraft->airplane;
        $destMetar = $this->weather->getHubMetar($match, $targetHub->airport->iata_code);

        $rwyCheckDest = $this->validateRunwayLengthForAirport($plane, $targetHub, false, $destMetar);
        if (! $rwyCheckDest['ok']) {
            throw new RuntimeException((string) $rwyCheckDest['reason_fa']);
        }

        if ($divAirport) {
            $origMetar = $this->weather->getDiversionMetar($match, $divAirport);
            $origCoords = ['lat' => (float) $divAirport->latitude, 'lng' => (float) $divAirport->longitude];
            $origRunway = $this->runways->buildDiversionRunwaySpec($divAirport, $origMetar);
            $origMatchHub = $aircraft->currentAirport ?? $airline->homeAirport ?? $targetHub;
            $origIata = (string) $divAirport->iata_code;
            $origLat = (float) $divAirport->latitude;
            $origLng = (float) $divAirport->longitude;
        } else {
            // Grounded at an alternate MatchAirport hub
            $origMatchHub = $aircraft->currentAirport;
            if (! $origMatchHub) {
                throw new RuntimeException('موقعیت فرودگاه جایگزین هواپیما نامشخص است.');
            }
            if ($origMatchHub->id === $targetHub->id) {
                // Already physically at targetHub -> simply clear DIVERTED_GROUNDED back to IDLE!
                $aircraft->update([
                    'status' => AirlineAirplaneStatusEnum::IDLE,
                    'current_diversion_airport_id' => null,
                ]);
                throw new RuntimeException("هواپیمای {$aircraft->callsign} هم‌اکنون در {$targetHub->airport->iata_code} حضور دارد و به وضعیت آماده پرواز (Idle) بازگشت.");
            }
            $origMetar = $this->weather->getHubMetar($match, $origMatchHub->airport->iata_code);
            $origCoords = $origMatchHub;
            $origRunway = $this->runways->selectActiveRunway($origMatchHub->airport->iata_code, $origMetar);
            $origIata = (string) $origMatchHub->airport->iata_code;
            $origLat = (float) $origMatchHub->airport->latitude;
            $origLng = (float) $origMatchHub->airport->longitude;
        }

        $routePlan = $this->airspace->planRoute($match, $airline, $origCoords, $targetHub, $plane);
        if ($routePlan['path_blocked']) {
            throw new RuntimeException("محاصره کامل هوایی! مسیر آزادی از {$origIata} به {$targetHub->airport->iata_code} یافت نشد.");
        }
        if (! $routePlan['within_range']) {
            throw new RuntimeException("بُرد هواپیمای {$plane->name} ({$plane->range_km} کیلومتر) برای بازگشت از {$origIata} به {$targetHub->airport->iata_code} ({$routePlan['actual_distance_km']} کیلومتر) کافی نیست.");
        }

        return DB::transaction(function () use (
            $match,
            $airline,
            $aircraft,
            $origMatchHub,
            $targetHub,
            $divAirport,
            $routePlan,
            $origMetar,
            $destMetar,
            $origRunway,
            $origIata,
            $origLat,
            $origLng,
        ): Flight {
            $lockedAircraft = AirlineAirplane::where('id', $aircraft->id)->lockForUpdate()->firstOrFail();
            if (! $lockedAircraft->isGroundedAtDiversion()) {
                throw new RuntimeException('وضعیت این هواپیما تغییر کرده است.');
            }

            // Small remote refueling & dispatch turnaround charge at diversion field
            if ($divAirport) {
                $remoteHandling = 6_500;
                $this->finance->chargeOperational(
                    $airline,
                    $remoteHandling,
                    'emergency_diversion_cost',
                    "خدمات سوخت‌گیری و اعزام بازگشت (Ferry) {$lockedAircraft->callsign} از {$divAirport->iata_code}"
                );
            }

            $flight = $this->createFlightWithTrajectory(
                match: $match,
                airline: $airline,
                aircraft: $lockedAircraft,
                origin: $origMatchHub,
                destination: $targetHub,
                flightType: FlightTypeEnum::FERRY,
                mode: $lockedAircraft->effectiveFlightMode(),
                tier: $lockedAircraft->effectiveSubMode(),
                routePlan: $routePlan,
                origMetar: $origMetar,
                destMetar: $destMetar,
                reservePct: (int) config('game.fuel.default_reserve_pct', 15),
                extraAttributes: [
                    'gross_revenue' => 0,
                    'last_fir_iata' => $origIata,
                    'diverted_to_diversion_airport_id' => $divAirport?->id,
                ],
                customOriginRunway: $origRunway,
                customOriginCoords: [$origLat, $origLng],
                diversionOrigin: $divAirport,
            );

            $lockedAircraft->update([
                'current_diversion_airport_id' => null,
                'status' => AirlineAirplaneStatusEnum::FLYING,
            ]);

            return $flight;
        });
    }

    /**
     * Claim & immediately dispatch a Cargo Charter or VIP Private Charter order (strict 2-mode enforcement!).
     */
    public function claimAndDispatchFreightOrder(Airline $airline, FreightOrder $order, AirlineAirplane $aircraft): Flight
    {
        $match = $airline->gameMatch;

        if ($order->game_match_id !== $match->id || $order->status !== FreightOrderStatusEnum::OPEN) {
            throw new RuntimeException('این سفارش دیگر روی تابلو آزاد نیست.');
        }

        if ($order->deadline_at->isPast()) {
            $order->update(['status' => FreightOrderStatusEnum::EXPIRED]);
            throw new RuntimeException('مهلت این سفارش به پایان رسیده است.');
        }

        if ($aircraft->operator_airline_id !== $airline->id || $aircraft->status !== AirlineAirplaneStatusEnum::IDLE || $aircraft->isGroundedAtDiversion()) {
            throw new RuntimeException('هواپیمای انتخابی باید آزاد (Idle) و در اختیار ایرلاین شما باشد.');
        }

        $order->loadMissing(['originAirport.airport', 'originAirport.ownerAirline', 'destinationAirport.airport', 'destinationAirport.ownerAirline']);
        $aircraft->loadMissing(['airplane', 'currentAirport.airport']);

        // STRICT 2-MODE ENFORCEMENT
        if ($order->isVipCharter()) {
            if (! $aircraft->canFlyVipCharter()) {
                throw new RuntimeException('چارتِر اختصاصی VIP منحصراً با جت خصوصی (Private Jet) یا هواپیمای تمام‌VIP (All-VIP) قابل اجرا است!');
            }
            if ((int) $aircraft->vip_seats < (int) $order->vip_pax_count) {
                throw new RuntimeException("این چارتِر VIP نیاز به حداقل {$order->vip_pax_count} صندلی VIP دارد.");
            }
        } else {
            if (! $aircraft->canCarryCargo()) {
                throw new RuntimeException('سفارش‌های باری (CARGO) منحصراً با ناوگان باری اختصاصی یا تبدیل‌شده P2F قابل حمل هستند (حمل بار با هواپیمای مسافری ممنوع است).');
            }
            if ($aircraft->effectiveCargoCapacityKg() < (int) $order->weight_kg) {
                throw new RuntimeException('ظرفیت بار این هواپیما ('.number_format($aircraft->effectiveCargoCapacityKg()).' کیلو) کمتر از وزن محموله ('.number_format($order->weight_kg).' کیلو) است.');
            }
        }

        $requiredMode = $order->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
        $origPermit = $this->hasAirportOperatingPermit($match, $airline, $order->originAirport, $requiredMode);
        if (! $origPermit['allowed']) {
            throw new RuntimeException('عدم صلاحیت فرودگاه مبدأ: '.$origPermit['reason']);
        }

        $destPermit = $this->hasAirportOperatingPermit($match, $airline, $order->destinationAirport, $requiredMode);
        if (! $destPermit['allowed']) {
            throw new RuntimeException('عدم صلاحیت فرودگاه مقصد: '.$destPermit['reason']);
        }

        if ($aircraft->current_match_airport_id !== $order->origin_match_airport_id) {
            $curIata = $aircraft->currentAirport?->airport?->iata_code ?? 'نامشخص';
            $reqIata = $order->originAirport->airport->iata_code;
            throw new RuntimeException(
                "تله‌پورت هواپیما مجاز نیست! هواپیمای {$aircraft->callsign} هم‌اکنون در فرودگاه {$curIata} قرار دارد، "
                ."در حالی که مبدأ این سفارش {$reqIata} است. ابتدا با پرواز انتقال خالی (Ferry Flight) هواپیما را به {$reqIata} منتقل کنید."
            );
        }

        $origMetar = $this->weather->getHubMetar($match, $order->originAirport->airport->iata_code);
        $destMetar = $this->weather->getHubMetar($match, $order->destinationAirport->airport->iata_code);

        $rwyCheckOrig = $this->validateRunwayLengthForAirport($aircraft->airplane, $order->originAirport, true, $origMetar);
        if (! $rwyCheckOrig['ok']) {
            throw new RuntimeException((string) $rwyCheckOrig['reason_fa']);
        }
        $rwyCheckDest = $this->validateRunwayLengthForAirport($aircraft->airplane, $order->destinationAirport, false, $destMetar);
        if (! $rwyCheckDest['ok']) {
            throw new RuntimeException((string) $rwyCheckDest['reason_fa']);
        }

        $routePlan = $this->airspace->planRoute($match, $airline, $order->originAirport, $order->destinationAirport, $aircraft->airplane);
        if ($routePlan['path_blocked']) {
            throw new RuntimeException('محاصره کامل هوایی! به دلیل بسته بودن کامل حریم هوایی مسیر توسط کشورهای تحریم‌کننده یا تحت نوتام، اعزام این سفارش ممکن نیست.');
        }
        if (! $routePlan['within_range']) {
            if ($routePlan['is_detoured']) {
                $avoided = collect($routePlan['avoided_countries'])->pluck('country_fa')->implode('، ');
                throw new RuntimeException("به دلیل دور زدن حریم هوایی بسته ({$avoided}) مسافت مسیر به {$routePlan['actual_distance_km']} کیلومتر افزایش یافته و از بُرد هواپیما ({$aircraft->airplane->range_km} کیلومتر) بیشتر است.");
            }
            throw new RuntimeException('بُرد هواپیمای انتخابی برای این سفارش کافی نیست.');
        }

        return DB::transaction(function () use ($match, $airline, $order, $aircraft, $routePlan, $origMetar, $destMetar): Flight {
            $lockedOrder = FreightOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status !== FreightOrderStatusEnum::OPEN) {
                throw new RuntimeException('رقیب شما یک لحظه زودتر این سفارش را تصاحب کرد!');
            }

            $isVip = $lockedOrder->isVipCharter();
            $flightType = $isVip ? FlightTypeEnum::CHARTER_VIP : FlightTypeEnum::CHARTER_CARGO;
            $mode = $isVip ? FlightModeEnum::PASSENGER : FlightModeEnum::CARGO;
            $tier = $isVip ? FlightSubModeEnum::VIP : FlightSubModeEnum::CARGO;

            $payloadKg = $isVip
                ? ((int) $lockedOrder->vip_pax_count * 95)
                : (int) $lockedOrder->weight_kg;

            $flight = $this->createFlightWithTrajectory(
                match: $match,
                airline: $airline,
                aircraft: $aircraft,
                origin: $order->originAirport,
                destination: $order->destinationAirport,
                flightType: $flightType,
                mode: $mode,
                tier: $tier,
                routePlan: $routePlan,
                origMetar: $origMetar,
                destMetar: $destMetar,
                reservePct: (int) config('game.fuel.default_reserve_pct', 15),
                extraAttributes: [
                    'freight_order_id' => $lockedOrder->id,
                    'booked_vip' => $isVip ? (int) $lockedOrder->vip_pax_count : 0,
                    'booked_express_cargo_kg' => (! $isVip && $lockedOrder->order_type->value === 'express_cargo') ? (int) $lockedOrder->weight_kg : 0,
                    'booked_general_cargo_kg' => (! $isVip && $lockedOrder->order_type->value !== 'express_cargo') ? (int) $lockedOrder->weight_kg : 0,
                    'gross_revenue' => (int) $lockedOrder->base_reward,
                    'vip_revenue' => $isVip ? (int) $lockedOrder->base_reward : 0,
                    'cargo_revenue' => $isVip ? 0 : (int) $lockedOrder->base_reward,
                ],
                payloadKg: $payloadKg,
            );

            $lockedOrder->update([
                'claimed_by_airline_id' => $airline->id,
                'assigned_flight_id' => $flight->id,
                'status' => FreightOrderStatusEnum::IN_TRANSIT,
            ]);

            return $flight;
        });
    }

    /**
     * Spawns boarding legs for all active recurring schedules whose next_departure_at has arrived.
     * Builds full deterministic 4D TrajectoryBuilderService trajectories and respects strict 2-mode & real runway/ILS rules.
     */
    public function spawnScheduledFlights(GameMatch $match): void
    {
        $schedules = $match->flightSchedules()
            ->with(['airline', 'routeContract', 'airlineAirplane.airplane', 'outboundOrigin.airport', 'outboundDestination.airport'])
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->whereNull('next_departure_at')->orWhere('next_departure_at', '<=', now());
            })
            ->get();

        if ($schedules->isEmpty()) {
            return;
        }

        // Preload currently occupied gates across all hubs in 1 query (eliminates 2*N queries on busy spawn ticks!)
        $occupiedGatesByHub = [];
        $activeGateRows = Flight::where('game_match_id', $match->id)
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::OFFBOARDING])
            ->whereNotNull('assigned_gate_code')
            ->get(['origin_match_airport_id', 'destination_match_airport_id', 'assigned_gate_code']);

        foreach ($activeGateRows as $row) {
            $code = (string) $row->assigned_gate_code;
            $occupiedGatesByHub[(int) $row->origin_match_airport_id][] = $code;
            $occupiedGatesByHub[(int) $row->destination_match_airport_id][] = $code;
        }

        foreach ($schedules as $schedule) {
            $aircraft = $schedule->airlineAirplane;
            $contract = $schedule->routeContract;

            if (
                ! $aircraft
                || ! $contract
                || $contract->status !== RouteContractStatusEnum::ACTIVE
                || $aircraft->status === AirlineAirplaneStatusEnum::CRASHED
                || $aircraft->isGroundedAtDiversion()
            ) {
                $schedule->update(['is_active' => false]);
                if ($aircraft && $aircraft->status === AirlineAirplaneStatusEnum::SCHEDULED) {
                    $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);
                }

                continue;
            }

            if (! in_array($aircraft->status, [AirlineAirplaneStatusEnum::SCHEDULED, AirlineAirplaneStatusEnum::IDLE], true)) {
                continue;
            }

            // Auto-Maintenance check before takeoff (FH/FC Check A/C or condition threshold)
            if (
                ($aircraft->auto_maintenance_threshold > 0 && $aircraft->condition < $aircraft->auto_maintenance_threshold)
                || $aircraft->needsCheckC()
            ) {
                try {
                    $checkType = ($aircraft->condition < 50.0 || $aircraft->needsCheckC()) ? 'check_c' : 'check_a';
                    $this->fleet->startMaintenance($schedule->airline, $aircraft, $checkType);

                    continue;
                } catch (\Throwable) {
                }
            }

            $mode = $aircraft->effectiveFlightMode();
            $tier = $aircraft->effectiveSubMode();
            if (! $contract->allowsFlightMode($mode)) {
                $schedule->update(['is_active' => false]);
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);

                continue;
            }

            $isOutbound = $schedule->next_leg === 'outbound';
            $origin = $isOutbound ? $schedule->outboundOrigin : $schedule->outboundDestination;
            $destination = $isOutbound ? $schedule->outboundDestination : $schedule->outboundOrigin;

            if ($aircraft->current_match_airport_id !== $origin->id) {
                if ($aircraft->current_match_airport_id === $destination->id) {
                    $isOutbound = ! $isOutbound;
                    [$origin, $destination] = [$destination, $origin];
                } else {
                    $schedule->update(['is_active' => false]);
                    $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);

                    continue;
                }
            }

            if ($destination->owner_airline_id && $this->contracts->isSanctionedBetween($match, $schedule->airline_id, $destination->owner_airline_id)) {
                $schedule->update(['is_active' => false]);
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);

                continue;
            }

            // NOTAM, Storm, or Below-ILS Visibility -> Temporarily pause schedule (auto-resumes!)
            $origMetar = $this->weather->getHubMetar($match, $origin->airport->iata_code);
            $destMetar = $this->weather->getHubMetar($match, $destination->airport->iata_code);
            $origVisLow = (int) ($origMetar['visibility_m'] ?? 10000) < $origin->minVisibilityMeters();
            $destVisLow = (int) ($destMetar['visibility_m'] ?? 10000) < $destination->minVisibilityMeters();

            if ($origin->isUnderNotam() || $destination->isUnderNotam() || $origin->isUnderStorm() || $destination->isUnderStorm() || $origVisLow || $destVisLow) {
                $schedule->update(['next_departure_at' => now()->addSeconds(30)]);

                continue;
            }

            $routePlan = $this->airspace->planRoute($match, $schedule->airline, $origin, $destination, $aircraft->airplane);
            if ($routePlan['path_blocked'] || ! $routePlan['within_range']) {
                $activeNotams = $this->airspace->activeNotamZonesForMatch($match);
                if (! empty($activeNotams)) {
                    $schedule->update(['next_departure_at' => now()->addSeconds(45)]);

                    continue;
                }

                $schedule->update(['is_active' => false]);
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);

                $avoidedNames = collect($routePlan['avoided_countries'])->pluck('country_fa')->implode('، ');
                $isBlockade = $routePlan['path_blocked'];
                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => $schedule->airline_id,
                    'type' => MatchEventTypeEnum::AIRSPACE_RTB,
                    'severity' => 'warning',
                    'title_fa' => $isBlockade
                        ? "توقف خط {$origin->airport->iata_code}-{$destination->airport->iata_code} (محاصره کامل هوایی)"
                        : "توقف خط {$origin->airport->iata_code}-{$destination->airport->iata_code} (کمبود بُرد در دور زدن تحریم)",
                    'description_fa' => $isBlockade
                        ? "به‌دلیل محاصره کامل حریم هوایی ({$avoidedNames}) هیچ مسیر آزادی بدون ورود به حریم ممنوعه وجود ندارد؛ خط متوقف شد."
                        : "به‌دلیل دور زدن حریم هوایی {$avoidedNames} مسافت خط به {$routePlan['actual_distance_km']} کیلومتر رسید که از بُرد {$aircraft->airplane->name} بیشتر است؛ خط موقتاً متوقف شد.",
                ]);

                continue;
            }

            $flightType = match (true) {
                $mode === FlightModeEnum::CARGO => FlightTypeEnum::SCHEDULED_CARGO,
                $tier === FlightSubModeEnum::VIP => FlightTypeEnum::SCHEDULED_VIP,
                default => FlightTypeEnum::SCHEDULED_PASSENGER,
            };

            [$cleanEco, $cleanBiz, $cleanVip, $cleanGen, $cleanExp] = $this->sanitizeStrictModePrices(
                $mode,
                $tier,
                (float) $schedule->eco_price,
                (float) $schedule->biz_price,
                (float) $schedule->vip_price,
                (float) $schedule->general_cargo_rate_per_kg,
                (float) $schedule->express_cargo_rate_per_kg
            );

            $reservePct = (int) ($schedule->fuel_reserve_pct ?: config('game.fuel.default_reserve_pct', 15));

            $flight = $this->createFlightWithTrajectory(
                match: $match,
                airline: $schedule->airline,
                aircraft: $aircraft,
                origin: $origin,
                destination: $destination,
                flightType: $flightType,
                mode: $mode,
                tier: $tier,
                routePlan: $routePlan,
                origMetar: $origMetar,
                destMetar: $destMetar,
                reservePct: $reservePct,
                extraAttributes: [
                    'route_contract_id' => $schedule->route_contract_id,
                    'flight_schedule_id' => $schedule->id,
                    'eco_price' => $cleanEco,
                    'biz_price' => $cleanBiz,
                    'vip_price' => $cleanVip,
                    'general_cargo_rate' => $cleanGen,
                    'express_cargo_rate' => $cleanExp,
                ],
                preloadedOccupiedOrigGates: $occupiedGatesByHub[(int) $origin->id] ?? [],
                preloadedOccupiedDestGates: $occupiedGatesByHub[(int) $destination->id] ?? [],
            );

            if ($flight->assigned_gate_code) {
                $occupiedGatesByHub[(int) $origin->id][] = (string) $flight->assigned_gate_code;
            }

            $layoutCfg = config("game.cabin_layouts.{$aircraft->cabin_layout->value}", ['turnaround_multiplier' => 1.0]);
            $turnaroundGameMins = (int) round($aircraft->airplane->turnaround_minutes * (float) ($layoutCfg['turnaround_multiplier'] ?? 1.0));
            $turnaroundSec = max(8, $this->realSecondsForGameMinutes($match, $turnaroundGameMins));

            $schedule->update([
                'next_leg' => $isOutbound ? 'inbound' : 'outbound',
                'next_departure_at' => $flight->landed_at->copy()->addSeconds($turnaroundSec),
            ]);
        }
    }

    /**
     * Progresses granular ground/airborne phases using deterministic TrajectoryEvaluator,
     * syncs live telemetry (V/S, GS, IAS, Mach), and emits authentic FIR handoff & arrival ATC calls.
     */
    public function processGroundAndFirTransitions(GameMatch $match): void
    {
        $now = now();

        // 1. Technical & realistic operational/weather ground delay check BEFORE pushback (strictly during GATE_BOARDING) -> then Boarding -> Taxi-Out
        $dueTaxi = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'divertedToDiversionAirport'])
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
            ->where('flight_phase', 'onboarding')
            ->whereNotNull('taxi_out_at')
            ->where('taxi_out_at', '<=', $now)
            ->get();

        $busyOriginCounts = [];
        if ($dueTaxi->isNotEmpty() && (int) $match->game_clock_minutes > 0) {
            $originIds = $dueTaxi->pluck('origin_match_airport_id')->unique()->all();
            $busyOriginCounts = Flight::where('game_match_id', $match->id)
                ->whereIn('origin_match_airport_id', $originIds)
                ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
                ->selectRaw('origin_match_airport_id, COUNT(*) as cnt')
                ->groupBy('origin_match_airport_id')
                ->pluck('cnt', 'origin_match_airport_id')
                ->all();
        }

        foreach ($dueTaxi as $fl) {
            // Trigger condition-based technical delay OR mild operational/weather ground turnaround delay
            // ONLY while stationary at gate (NEVER after pushback/lineup!)
            if ($fl->status === FlightStatusEnum::BOARDING && $fl->airlineAirplane) {
                $condition = (float) $fl->airlineAirplane->condition;
                $delayGameMins = 0;
                $delayReason = '';
                $isNeglectDelay = false;

                if ($condition < 70.0) {
                    $delayProb = $condition < 50.0 ? 28 : 9;
                    if (random_int(1, 100) <= $delayProb) {
                        $delayGameMins = random_int(15, 45);
                        $delayReason = 'نقص فنی ناشی از افت سلامت هواپیما (نیاز به سرویس)';
                        $isNeglectDelay = true;
                    }
                } elseif ((int) $match->game_clock_minutes > 0 && (int) $fl->delay_minutes === 0 && $fl->flight_type !== FlightTypeEnum::FERRY && $fl->originAirport?->airport) {
                    $origMetar = $this->weather->getHubMetar($match, $fl->originAirport->airport->iata_code);
                    $phenom = strtoupper((string) ($origMetar['phenomenon'] ?? 'CAVOK'));
                    $poorMetar = $phenom !== 'CAVOK' || (int) ($origMetar['wind_kts'] ?? 0) >= 18 || (int) ($origMetar['visibility_m'] ?? 9999) < 5000;
                    $originBusy = ((int) ($busyOriginCounts[(int) $fl->origin_match_airport_id] ?? 0)) >= max(3, (int) ceil(max(1, (int) $fl->originAirport->max_slots) * 0.65));

                    if ($poorMetar && random_int(1, 1000) <= 35) {
                        $delayGameMins = random_int(10, 25);
                        $delayReason = 'تأخیر عملیاتی ناشی از شرایط جوی فرودگاه مبدأ (METAR)';
                    } elseif ($originBusy && random_int(1, 1000) <= 30) {
                        $delayGameMins = random_int(10, 22);
                        $delayReason = 'تأخیر ترافیک اپرون و صف تاکسی فرودگاه مبدأ';
                    }
                }

                if ($delayGameMins > 0) {
                    $timeScale = max(0.0167, (float) $match->effectiveTimeScale());
                    $delayRealSecs = max(10, (int) round(($delayGameMins * 60.0) / $timeScale));
                    $shiftedTraj = $this->trajectoryBuilder->shiftTrajectoryForPause($fl, $delayRealSecs);
                    if (empty($shiftedTraj['segments'])) {
                        $shiftedTraj = $this->shiftTrajectoryBySeconds($fl->trajectory_json, $delayRealSecs);
                    }

                    $fl->update([
                        'status' => FlightStatusEnum::DELAYED,
                        'flight_phase' => 'onboarding',
                        'delay_minutes' => ((int) $fl->delay_minutes) + $delayGameMins,
                        'delay_reason' => $delayReason,
                        'trajectory_json' => ! empty($shiftedTraj) ? $shiftedTraj : $fl->trajectory_json,
                        'taxi_out_at' => $fl->taxi_out_at?->copy()->addSeconds($delayRealSecs),
                        'departed_at' => $fl->departed_at?->copy()->addSeconds($delayRealSecs),
                        'airborne_at' => $fl->airborne_at?->copy()->addSeconds($delayRealSecs),
                        'touchdown_at' => $fl->touchdown_at?->copy()->addSeconds($delayRealSecs),
                        'arrived_gate_at' => $fl->arrived_gate_at?->copy()->addSeconds($delayRealSecs),
                        'landed_at' => $fl->landed_at?->copy()->addSeconds($delayRealSecs),
                    ]);
                    GameTickEngine::invalidateFlightEvalCache($fl->id);

                    if ($isNeglectDelay && $fl->airline) {
                        $fl->airline->update(['reputation' => max(10.0, round($fl->airline->reputation - 0.8, 2))]);
                    }

                    MatchEvent::create([
                        'game_match_id' => $match->id,
                        'airline_id' => $fl->airline_id,
                        'flight_id' => $fl->id,
                        'type' => MatchEventTypeEnum::TECHNICAL_DELAY,
                        'severity' => 'warning',
                        'title_fa' => $isNeglectDelay
                            ? "تأخیر فنی پرواز {$fl->flight_number}"
                            : "تأخیر عملیاتی پرواز {$fl->flight_number}",
                        'description_fa' => $isNeglectDelay
                            ? "پرواز {$fl->flight_number} پیش از پوش‌بک در گیت به دلیل سلامت پایین هواپیما ({$condition}%) با {$delayGameMins} دقیقه تأخیر مواجه شد."
                            : "پرواز {$fl->flight_number} پیش از پوش‌بک به علت {$delayReason} با {$delayGameMins} دقیقه تأخیر مواجه شد.",
                    ]);

                    continue;
                }
            }

            $fl->update(['flight_phase' => 'taxi_out']);
            $divOrigin = ($fl->flight_type === FlightTypeEnum::FERRY && $fl->divertedToDiversionAirport)
                ? $fl->divertedToDiversionAirport
                : null;
            $this->atc->emitTaxiOutClearance($fl, $divOrigin);
        }

        // 2. Airborne FIR handoffs + live telemetry sync + Approach/Landing/Taxi-In/Offboarding
        $airborne = $match->flights()
            ->with(['originAirport.airport', 'destinationAirport.airport', 'divertedToMatchAirport.airport', 'divertedToDiversionAirport'])
            ->whereIn('status', [
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
            ])
            ->get();

        $telemetryBatch = [];

        foreach ($airborne as $fl) {
            $isReturning = $fl->status === FlightStatusEnum::RETURNING;
            $isDiverting = $fl->status === FlightStatusEnum::DIVERTING;
            $state = GameTickEngine::evaluateFlightCached($fl, $now);

            $nextVs = (int) ($state['vs_fpm'] ?? 0);
            $nextGs = max(0, (int) ($state['gs_kts'] ?? 0));
            $nextIas = max(0, (int) ($state['ias_kts'] ?? 0));
            $nextMach = round(max(0.0, min(9.999, (float) ($state['mach'] ?? 0.0))), 3);
            $nextFir = $fl->last_fir_iata;
            $nextStatus = $fl->status->value;
            $nextPhase = (string) ($fl->flight_phase ?? 'cruise');
            $prevPhase = $nextPhase;

            $progress = (float) ($state['progress'] ?? 0.0);

            // Detect FIR country crossing during cruise for live Center-to-Center ATC handoff!
            if ($progress >= 0.10 && $progress <= 0.86) {
                $fir = $this->airspace->detectCurrentFirCountry((float) $state['lng'], (float) $state['lat']);
                if ($fir && $fir['iata'] !== $fl->last_fir_iata) {
                    $prevRwy = $fl->last_fir_iata ? $this->runways->forIata($fl->last_fir_iata) : null;
                    $nextRwy = $this->runways->forIata($fir['iata']);
                    $fromCenter = $prevRwy['center_name_en'] ?? 'Regional Control';
                    $toCenterEn = $nextRwy['center_name_en'] ?? ($fir['iata'].' Control');
                    $toCenterFa = $nextRwy['center_name_fa'] ?? $fir['country_fa'];
                    $toFreq = $nextRwy['frequencies']['center'] ?? '132.450';

                    $this->atc->emitFirHandoff($fl, $fromCenter, $toCenterEn, $toCenterFa, $toFreq, $fir['country_fa']);
                    $nextFir = $fir['iata'];
                }
            }

            $diversionAtcTarget = null;
            if ($isDiverting) {
                $diversionAtcTarget = $fl->divertedToDiversionAirport
                    ?? ($fl->divertedToMatchAirport ? $this->buildHubDiversionTarget($fl->divertedToMatchAirport) : null);
            }

            if (in_array($fl->status, [FlightStatusEnum::FLYING, FlightStatusEnum::RETURNING, FlightStatusEnum::DIVERTING], true) && $fl->touchdown_at && $fl->arrived_gate_at) {
                if ($now->gte($fl->arrived_gate_at)) {
                    if ($prevPhase !== 'offboarding') {
                        if (! in_array($prevPhase, ['landing', 'taxi_in'], true)) {
                            $this->atc->emitApproachAndLandingClearance($fl, $isReturning, $diversionAtcTarget);
                        }
                        if ($prevPhase !== 'taxi_in') {
                            $this->atc->emitTaxiInClearance($fl, $isReturning, $diversionAtcTarget);
                        }
                        $this->atc->emitOffboarding($fl, $isReturning, $diversionAtcTarget);
                    }
                    $nextStatus = FlightStatusEnum::OFFBOARDING->value;
                    $nextPhase = 'offboarding';
                } elseif ($now->gte($fl->touchdown_at->copy()->addSeconds(3))) {
                    if ($prevPhase !== 'taxi_in') {
                        if ($prevPhase !== 'landing') {
                            $this->atc->emitApproachAndLandingClearance($fl, $isReturning, $diversionAtcTarget);
                        }
                        $this->atc->emitTaxiInClearance($fl, $isReturning, $diversionAtcTarget);
                    }
                    $nextPhase = 'taxi_in';
                } elseif ($now->gte($fl->touchdown_at->copy()->subSeconds(10))) {
                    if ($prevPhase !== 'landing') {
                        $this->atc->emitApproachAndLandingClearance($fl, $isReturning, $diversionAtcTarget);
                    }
                    $nextPhase = 'landing';
                } else {
                    $nextPhase = $isReturning
                        ? 'returning'
                        : ($isDiverting ? 'diverting' : $this->mapEvaluatorPhaseToKey((string) ($state['phase'] ?? 'ENROUTE_CRUISE')));
                }
            } elseif ($isReturning && $progress >= 0.88 && $prevPhase !== 'landing') {
                $this->atc->emitApproachAndLandingClearance($fl, true);
                $nextPhase = 'landing';
            } elseif ($isDiverting && $progress >= 0.85 && $prevPhase !== 'landing') {
                $this->atc->emitApproachAndLandingClearance($fl, false, $diversionAtcTarget);
                $nextPhase = 'landing';
            }

            if (
                $nextVs !== (int) $fl->live_vs_fpm
                || $nextGs !== (int) $fl->live_gs_kts
                || $nextIas !== (int) $fl->live_ias_kts
                || abs($nextMach - (float) $fl->live_mach) >= 0.001
                || $nextFir !== $fl->last_fir_iata
                || $nextStatus !== $fl->status->value
                || $nextPhase !== $prevPhase
            ) {
                $telemetryBatch[(int) $fl->id] = [
                    'live_vs_fpm' => $nextVs,
                    'live_gs_kts' => $nextGs,
                    'live_ias_kts' => $nextIas,
                    'live_mach' => $nextMach,
                    'last_fir_iata' => $nextFir,
                    'status' => $nextStatus,
                    'flight_phase' => $nextPhase,
                ];
            }
        }

        if ($telemetryBatch !== []) {
            $this->batchUpdateAirborneTelemetry($telemetryBatch);
        }
    }

    /**
     * Delegates maintenance completion to FleetManagementService::processCompletedMaintenance()
     * so aircraft condition & Check A/C FH counters are restored properly ON COMPLETION!
     */
    public function finishDueMaintenance(GameMatch $match): void
    {
        if (method_exists($this->fleet, 'processCompletedMaintenance')) {
            $this->fleet->processCompletedMaintenance($match);

            return;
        }

        $done = AirlineAirplane::where('game_match_id', $match->id)
            ->where('status', AirlineAirplaneStatusEnum::MAINTENANCE)
            ->whereNotNull('maintenance_ends_at')
            ->where('maintenance_ends_at', '<=', now())
            ->with('activeSchedule')
            ->get();

        foreach ($done as $aircraft) {
            $aircraft->update([
                'status' => $aircraft->activeSchedule ? AirlineAirplaneStatusEnum::SCHEDULED : AirlineAirplaneStatusEnum::IDLE,
                'maintenance_ends_at' => null,
            ]);
        }
    }

    /**
     * Transitions BOARDING/DELAYED flights to FLYING, deducting real wind- & payload-adjusted fuel cost
     * and emitting live METAR Takeoff Clearance on the real active runway!
     */
    public function processTakeoffs(GameMatch $match): void
    {
        $dueTakeoff = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport', 'divertedToDiversionAirport', 'freightOrder', 'schedule'])
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
            ->where('departed_at', '<=', now())
            ->get();

        foreach ($dueTakeoff as $flight) {
            DB::transaction(function () use ($match, $flight): void {
                $locked = Flight::where('id', $flight->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
                    return;
                }

                $orig = $flight->originAirport;
                $dest = $flight->destinationAirport;
                $isDivFerry = $locked->flight_type === FlightTypeEnum::FERRY && $flight->divertedToDiversionAirport !== null;

                if ((! $isDivFerry && $orig->isUnderNotam()) || $dest->isUnderNotam()) {
                    $this->abortGroundFlightCleanly($locked, 'بسته شدن حریم هوایی تحت نوتام پیش از تیک‌آف', preserveSchedule: true);

                    return;
                }

                if ($dest->owner_airline_id && $this->contracts->isSanctionedBetween($match, $flight->airline_id, $dest->owner_airline_id)) {
                    $this->abortGroundFlightCleanly($locked, 'بسته شدن فرودگاه مقصد به دلیل تحریم هوایی پیش از تیک‌آف', preserveSchedule: false);

                    return;
                }

                $aircraft = $flight->airlineAirplane;
                $plane = $aircraft->airplane;

                $divOrigin = $isDivFerry ? $flight->divertedToDiversionAirport : null;
                $this->atc->emitTaxiOutClearance($flight, $divOrigin);
                $this->atc->emitTakeoffClearance($flight, $divOrigin);

                // Deduct REAL fuel cost based on wind-aware fuel burn (ZERO 1.2 kg/km floor!)
                $payloadKg = $locked->isCargo()
                    ? $locked->totalCargoKg()
                    : ($locked->totalPassengers() * 95);
                $tripBurnKg = $this->geo->estimateFuelBurnKg($plane, (float) $locked->distance_km, (float) $locked->wind_component_kts, $payloadKg);
                $baseFuelPrice = (float) config('game.finance.base_fuel_price_per_kg', 0.85);
                $fuelIndex = (float) $match->global_fuel_index;
                $fuelCost = max(0, (int) round($tripBurnKg * $baseFuelPrice * $fuelIndex));

                $detourFuel = 0;
                if ($locked->detour_distance_km > 0) {
                    $directBurnKg = $this->geo->estimateFuelBurnKg($plane, (float) ($locked->direct_distance_km ?: $locked->distance_km), (float) $locked->wind_component_kts, $payloadKg);
                    $detourFuel = max(0, $fuelCost - (int) round($directBurnKg * $baseFuelPrice * $fuelIndex));
                }

                $desc = $locked->detour_distance_km > 0
                    ? "هزینه سوخت پرواز {$locked->flight_number} (شامل +".number_format($detourFuel).' دلار سوخت دور زدن)'
                    : "هزینه سوخت پرواز {$locked->flight_number}";
                $this->finance->chargeOperational($flight->airline, $fuelCost, 'fuel_cost', $desc);

                // Recompute ICAO loaded fuel accurately with actual boarded payload
                $reservePct = (int) ($locked->fuel_reserve_pct ?: config('game.fuel.default_reserve_pct', 15));
                $loadedKg = $this->safety->calculateLoadedFuelKg((int) $locked->distance_km, $plane, $reservePct, (float) $locked->wind_component_kts, $payloadKg);

                $locked->update([
                    'fuel_loaded_kg' => max((int) $locked->fuel_loaded_kg, $loadedKg),
                    'fuel_cost' => $fuelCost,
                    'detour_fuel_cost' => $detourFuel,
                    'flight_phase' => 'takeoff',
                    'status' => FlightStatusEnum::FLYING,
                ]);
            });
        }
    }

    /**
     * Checks live operational slot saturation at destination airports for approaching flights
     * using a Holding-First, Fuel-Safe policy:
     * 1. On first encounter with destination slot saturation (and sufficient holding fuel), enters HOLDING!
     * 2. If already held or fuel is tight, diverts to the nearest fuel-reachable alternate airport.
     * 3. NEVER forces RTB when remaining fuel < fuelNeededToOrigin + finalReserve!
     * 4. Flights with active emergency or priority approach are always exempt.
     */
    public function processInFlightSlotSaturation(GameMatch $match): void
    {
        $inboundAll = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING])
            ->get();

        if ($inboundAll->isEmpty()) {
            return;
        }

        $now = now();
        $approachProgress = (float) config('game.airspace.slot_approach_check_progress', 0.72);
        $graceSec = (int) config('game.airspace.slot_turnaround_grace_seconds', 60);
        $cutoff = $now->copy()->subSeconds($graceSec);
        $holdMins = (int) config('game.atc_requests.holding_pattern_game_minutes', 8);
        $holdBurnRatio = (float) config('game.fuel.holding_burn_ratio', 0.68);

        $byDest = $inboundAll->groupBy('destination_match_airport_id');
        $destIds = $byDest->keys()->map(fn ($id) => (int) $id)->all();

        // Compute base occupied slot counts for ALL active destination hubs in 1 single query!
        $occupyingRows = Flight::where('game_match_id', $match->id)
            ->where(function ($q) use ($destIds, $cutoff): void {
                $q->where(fn ($s) => $s->whereIn('origin_match_airport_id', $destIds)->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::RETURNING]))
                    ->orWhere(fn ($s) => $s->whereIn('destination_match_airport_id', $destIds)->where('status', FlightStatusEnum::OFFBOARDING))
                    ->orWhere(fn ($s) => $s->whereIn('destination_match_airport_id', $destIds)->where('status', FlightStatusEnum::LANDED)->where('landed_at', '>=', $cutoff));
            })
            ->get(['origin_match_airport_id', 'destination_match_airport_id', 'status']);

        $baseOccupiedByHub = [];
        foreach ($occupyingRows as $row) {
            if (in_array($row->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::RETURNING], true)) {
                $oid = (int) $row->origin_match_airport_id;
                $baseOccupiedByHub[$oid] = ($baseOccupiedByHub[$oid] ?? 0) + 1;
            } else {
                $did = (int) $row->destination_match_airport_id;
                $baseOccupiedByHub[$did] = ($baseOccupiedByHub[$did] ?? 0) + 1;
            }
        }

        foreach ($byDest as $destId => $inboundFlights) {
            /** @var MatchAirport $dest */
            $dest = $inboundFlights->first()->destinationAirport;
            $maxSlots = max(1, (int) $dest->max_slots);
            $baseOccupied = (int) ($baseOccupiedByHub[(int) $destId] ?? 0);

            if (($baseOccupied + $inboundFlights->count()) <= $maxSlots) {
                continue;
            }

            $ordered = $inboundFlights->sort(function (Flight $a, Flight $b) use ($dest): int {
                $aEmerg = $a->hasActiveEmergency() ? 0 : 1;
                $bEmerg = $b->hasActiveEmergency() ? 0 : 1;
                if ($aEmerg !== $bEmerg) {
                    return $aEmerg <=> $bEmerg;
                }
                $aPrio = $a->hasPriorityApproach() ? 0 : 1;
                $bPrio = $b->hasPriorityApproach() ? 0 : 1;
                if ($aPrio !== $bPrio) {
                    return $aPrio <=> $bPrio;
                }
                $aOwner = $dest->owner_airline_id && $a->airline_id === $dest->owner_airline_id ? 0 : 1;
                $bOwner = $dest->owner_airline_id && $b->airline_id === $dest->owner_airline_id ? 0 : 1;
                if ($aOwner !== $bOwner) {
                    return $aOwner <=> $bOwner;
                }

                return $a->landed_at->getTimestampMs() <=> $b->landed_at->getTimestampMs();
            })->values();

            $availableForArrivals = max(0, $maxSlots - $baseOccupied);

            foreach ($ordered as $idx => $flight) {
                if ($idx < $availableForArrivals || $flight->hasActiveEmergency() || $flight->hasPriorityApproach()) {
                    continue;
                }

                $pos = GameTickEngine::evaluateFlightCached($flight, $now);
                $inApproachZone = ((float) ($pos['progress'] ?? 0.0)) >= $approachProgress
                    || $flight->status === FlightStatusEnum::HOLDING
                    || ($flight->landed_at && $flight->landed_at->lte($now));

                if (! $inApproachZone) {
                    continue;
                }

                $hasFuelTracking = (int) $flight->fuel_loaded_kg > 0;
                $fuel = $hasFuelTracking ? $this->safety->computeLiveFuelState($flight, $now) : null;
                $remainingKg = $fuel !== null ? (int) $fuel['remaining_kg'] : PHP_INT_MAX;
                $finalReserveKg = $fuel !== null ? (int) $fuel['final_reserve_kg'] : 0;
                $fuelNeededToDestKg = $fuel !== null ? (int) $fuel['fuel_needed_to_dest_kg'] : 0;
                $holdBurnKg = $fuel !== null
                    ? (int) ceil(((float) $fuel['burn_kg_per_min']) * $holdBurnRatio * $holdMins)
                    : 0;

                $origAp = $flight->originAirport?->airport;
                $plane = $flight->airlineAirplane?->airplane;
                $distToOriginKm = $origAp
                    ? max(50.0, $this->airspace->geodesicDistanceKm((float) $pos['lat'], (float) $pos['lng'], (float) $origAp->latitude, (float) $origAp->longitude))
                    : (float) max(50, (int) $flight->distance_km);
                $burnRate = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: ($plane?->fuel_burn_kg_per_km ?? 3.0)));
                $fuelNeededToOriginKg = (int) ceil($distToOriginKm * $burnRate * 1.05);

                $canSafelyHold = ! $hasFuelTracking
                    || $remainingKg >= ($fuelNeededToDestKg + $holdBurnKg + (int) round($finalReserveKg * 1.15));
                $canSafelyRtb = ! $hasFuelTracking
                    || $remainingKg >= ($fuelNeededToOriginKg + $finalReserveKg);

                $slotHoldCount = (int) (($flight->atc_cooldowns_json['slot_hold_count'] ?? 0));

                // 1. Holding-First: place approaching FLYING aircraft into HOLDING on first saturation encounter
                if ($flight->status === FlightStatusEnum::FLYING && $slotHoldCount === 0 && $canSafelyHold) {
                    try {
                        app(AtcRequestService::class)->enterSlotSaturationHolding($flight, $holdMins);

                        continue;
                    } catch (\Throwable $e) {
                        Log::warning("Slot-saturation holding fallback for flight {$flight->id}: {$e->getMessage()}");
                    }
                }

                // Already actively holding with safe fuel and time remaining -> keep circling in hold!
                if ($flight->status === FlightStatusEnum::HOLDING && $flight->holding_until?->isFuture() && $canSafelyHold) {
                    continue;
                }

                // 2. Already held OR fuel is tight -> NEVER force RTB if remaining_kg < fuelNeededToOrigin + finalReserve!
                //    Divert to nearest fuel-reachable alternate airport first!
                $diverted = false;
                if (! $canSafelyRtb || ! $canSafelyHold || $slotHoldCount >= 1 || $flight->status === FlightStatusEnum::HOLDING) {
                    try {
                        $emergencies = app(EmergencyDiversionService::class);
                        $emgHint = ! $canSafelyHold ? EmergencyTypeEnum::MINIMUM_FUEL : null;
                        $ranked = $emergencies->findRankedAlternateAirports($flight, $pos, $emgHint, ["hub:{$dest->id}"], 10);

                        $bestAlt = null;
                        foreach ($ranked as $cand) {
                            if ($cand['is_fuel_reachable'] && ! $cand['notam_is_physical_hazard'] && ($cand['is_runway_suitable'] || ($cand['is_runway_marginal'] ?? false))) {
                                $bestAlt = $cand;
                                break;
                            }
                        }
                        if ($bestAlt === null) {
                            foreach ($ranked as $cand) {
                                if ($cand['is_fuel_reachable'] && ! $cand['notam_is_physical_hazard']) {
                                    $bestAlt = $cand;
                                    break;
                                }
                            }
                        }

                        // If fuel cannot reach origin safely, ALWAYS divert to best reachable alternate (never RTB!).
                        // If fuel CAN reach origin safely and origin itself is the closest/top choice, fall through to safe RTB.
                        if ($bestAlt !== null) {
                            $bestIsOriginHub = $bestAlt['type'] === 'hub' && (int) $bestAlt['id'] === (int) $flight->origin_match_airport_id;
                            if (! $canSafelyRtb || ! $bestIsOriginHub) {
                                if (! $canSafelyHold && $flight->emergency_type === null) {
                                    $flight->update([
                                        'emergency_type' => EmergencyTypeEnum::MINIMUM_FUEL,
                                        'emergency_severity' => 'warning',
                                        'emergency_started_at' => $now,
                                    ]);
                                }
                                $emergencies->executeApprovedDiversion($flight->fresh(), (string) $bestAlt['type'], (int) $bestAlt['id']);
                                $diverted = true;
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Slot-saturation alternate diversion fallback for flight {$flight->id}: {$e->getMessage()}");
                    }
                }

                if ($diverted) {
                    continue;
                }

                // 3. Safe RTB ONLY when fuel strictly covers origin return + full ICAO final reserve!
                if ($canSafelyRtb) {
                    $this->initiateReturnToOrigin(
                        $flight,
                        'slot_full',
                        "تکمیل بودن ظرفیت اسلات فرودگاه {$dest->airport->city_fa} ({$dest->airport->iata_code}) — بازگشت ایمن به مبدأ"
                    );
                }
            }
        }
    }

    /**
     * Enforces Blanket NOTAM Airspace Closure on active flights in the match.
     * Respects ICAO MAYDAY override for non-physical NOTAMs!
     */
    public function handleNotamAirspaceClosure(GameMatch $match, Notam $notam): int
    {
        $notam->loadMissing(['matchAirport.airport', 'issuerAirline']);
        $closedHub = $notam->matchAirport;
        $closedAp = $closedHub->airport;
        $isPhysicalHazard = NotamService::isPhysicalHazardReason($notam->reason_code);
        $affected = 0;

        // 1. Abort BOARDING/DELAYED flights touching this closed hub
        $groundFlights = $match->flights()
            ->with(['airlineAirplane', 'freightOrder', 'schedule'])
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
            ->where(fn ($q) => $q->where('origin_match_airport_id', $closedHub->id)->orWhere('destination_match_airport_id', $closedHub->id))
            ->get();

        foreach ($groundFlights as $gf) {
            $this->abortGroundFlightCleanly(
                $gf,
                "توقف روی زمین به علت نوتام {$notam->notam_code} ({$notam->reason_fa})",
                preserveSchedule: true,
                resumeAt: $notam->ends_at->copy()->addSeconds(15),
            );
            $affected++;
        }

        // 2. Inbound FLYING/HOLDING flights heading to this closed hub -> RTB (skipping active MAYDAY unless physical hazard!)
        $inboundFlying = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING])
            ->where('destination_match_airport_id', $closedHub->id)
            ->get();

        foreach ($inboundFlying as $fl) {
            if (! $isPhysicalHazard && $fl->emergency_type?->isMayday()) {
                continue;
            }
            $this->initiateFuelSafeRtbOrDiversion(
                $fl,
                'notam_closure',
                "بسته شدن کامل حریم هوایی {$closedAp->country_fa} تحت {$notam->notam_code} — بازگشت اضطراری به مبدأ",
                ["hub:{$closedHub->id}"]
            );
            $affected++;
        }

        // 3. Overflying flights -> smooth bank-limited detour preserving flown trail!
        $overflying = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->where('status', FlightStatusEnum::FLYING)
            ->where('origin_match_airport_id', '!=', $closedHub->id)
            ->where('destination_match_airport_id', '!=', $closedHub->id)
            ->get();

        foreach ($overflying as $fl) {
            $pos = $this->airspace->interpolateFlightPosition($fl);
            if (! $this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $closedAp->iata_code)) {
                continue;
            }

            $affected++;
            $plane = $fl->airlineAirplane->airplane;
            $reroute = $this->airspace->planRoute(
                $match,
                $fl->airline,
                ['lat' => $pos['lat'], 'lng' => $pos['lng']],
                $fl->destinationAirport,
                $plane
            );

            $totalMissionKm = $pos['flown_km'] + $reroute['actual_distance_km'];
            if ($reroute['path_blocked'] || $totalMissionKm > (int) $plane->range_km) {
                $reasonTxt = $reroute['path_blocked']
                    ? "محاصره کامل حریم هوایی پس از نوتام {$notam->notam_code} ({$closedAp->country_fa}) — بازگشت به مبدأ"
                    : "کمبود بُرد برای دور زدن نوتام {$notam->notam_code} ({$closedAp->country_fa}) — بازگشت به مبدأ";
                $this->initiateFuelSafeRtbOrDiversion(
                    $fl,
                    'notam_out_of_range',
                    $reasonTxt,
                    ["hub:{$closedHub->id}", "hub:{$fl->destination_match_airport_id}"]
                );

                continue;
            }

            $this->applyMidFlightDetour($match, $fl, $fl->airline, $plane, $pos, $reroute, $closedAp->country_fa, "NOTAM {$notam->notam_code}");
        }

        return $affected;
    }

    /**
     * Immediately enforces mid-flight sanction effects when $imposer sanctions $target.
     */
    public function handleMidFlightSanctionImpacts(GameMatch $match, Airline $imposer, Airline $target): void
    {
        $imposer->loadMissing('homeAirport.airport');
        $target->loadMissing('homeAirport.airport');
        $imposerHub = $imposer->homeAirport;
        $targetHub = $target->homeAirport;

        // 1. Abort BOARDING/DELAYED flights directly between the sanctioned pair
        $groundFlights = $match->flights()
            ->with(['airlineAirplane', 'freightOrder', 'schedule'])
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])
            ->where(function ($q) use ($imposer, $target, $imposerHub, $targetHub): void {
                if ($imposerHub) {
                    $q->orWhere(fn ($s) => $s->where('airline_id', $target->id)->where('destination_match_airport_id', $imposerHub->id));
                }
                if ($targetHub) {
                    $q->orWhere(fn ($s) => $s->where('airline_id', $imposer->id)->where('destination_match_airport_id', $targetHub->id));
                }
            })
            ->get();

        foreach ($groundFlights as $gf) {
            $this->abortGroundFlightCleanly($gf, "تحریم هوایی توسط {$imposer->name} پیش از پرواز", preserveSchedule: false);
        }

        // 2. Mid-flight direct destination sanction -> Immediate smooth RTB!
        $directFlying = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING])
            ->where(function ($q) use ($imposer, $target, $imposerHub, $targetHub): void {
                if ($imposerHub) {
                    $q->orWhere(fn ($s) => $s->where('airline_id', $target->id)->where('destination_match_airport_id', $imposerHub->id));
                }
                if ($targetHub) {
                    $q->orWhere(fn ($s) => $s->where('airline_id', $imposer->id)->where('destination_match_airport_id', $targetHub->id));
                }
            })
            ->get();

        foreach ($directFlying as $fl) {
            $this->initiateFuelSafeRtbOrDiversion(
                $fl,
                'mid_flight_sanction',
                "اعمال تحریم هوایی توسط {$imposer->name} حین پرواز — بازگشت اضطراری به مبدأ",
                ["hub:{$fl->destination_match_airport_id}"]
            );
        }

        // 3. Mid-flight OVERFLIGHT sanction check for $target's other flights heading to third countries!
        if (! $imposerHub?->airport) {
            return;
        }

        $zoneAp = $imposerHub->airport;
        $otherTargetFlights = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->where('status', FlightStatusEnum::FLYING)
            ->where('airline_id', $target->id)
            ->where('destination_match_airport_id', '!=', $imposerHub->id)
            ->get();

        foreach ($otherTargetFlights as $fl) {
            $pos = $this->airspace->interpolateFlightPosition($fl);
            if (! $this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $zoneAp->iata_code)) {
                continue;
            }

            $plane = $fl->airlineAirplane->airplane;
            $reroute = $this->airspace->planRoute(
                $match,
                $target,
                ['lat' => $pos['lat'], 'lng' => $pos['lng']],
                $fl->destinationAirport,
                $plane
            );

            $totalMissionKm = $pos['flown_km'] + $reroute['actual_distance_km'];
            if ($reroute['path_blocked'] || $totalMissionKm > (int) $plane->range_km) {
                $reasonTxt = $reroute['path_blocked']
                    ? "محاصره کامل حریم هوایی پس از بسته شدن آسمان {$zoneAp->country_fa} — بازگشت اضطراری به مبدأ"
                    : "کمبود بُرد هواپیما برای دور زدن کامل حریم هوایی {$zoneAp->country_fa} — بازگشت به مبدأ";
                $this->initiateFuelSafeRtbOrDiversion(
                    $fl,
                    'detour_out_of_range',
                    $reasonTxt,
                    ["hub:{$imposerHub->id}", "hub:{$fl->destination_match_airport_id}"]
                );

                continue;
            }

            $this->applyMidFlightDetour($match, $fl, $target, $plane, $pos, $reroute, $zoneAp->country_fa, 'Sanction Airspace Closure');
        }
    }

    /**
     * Fuel-safe RTB guard for NOTAM closures and mid-flight sanctions:
     * Checks live fuel feasibility + origin accessibility before forcing RTB to origin.
     * If remaining fuel cannot safely reach origin with ICAO final reserve (or origin itself is blocked),
     * diverts to the nearest fuel-reachable safe alternate via EmergencyDiversionService instead of
     * forcing an impossible fuel-exhaustion RTB!
     *
     * @param  array<int, string>  $excludeTargets
     */
    private function initiateFuelSafeRtbOrDiversion(
        Flight $flight,
        string $reasonCode,
        string $reasonFa,
        array $excludeTargets = [],
    ): Flight {
        $flight->loadMissing([
            'gameMatch',
            'airline',
            'airlineAirplane.airplane',
            'originAirport.airport',
            'destinationAirport.airport',
        ]);

        if (! in_array($flight->status, [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING], true)) {
            return $flight;
        }

        $now = now();
        $match = $flight->gameMatch;
        $airline = $flight->airline;
        $plane = $flight->airlineAirplane?->airplane;
        $origin = $flight->originAirport;

        $pos = GameTickEngine::evaluateFlightCached($flight, $now);
        $hasFuelTracking = (int) $flight->fuel_loaded_kg > 0;
        $fuel = $hasFuelTracking ? $this->safety->computeLiveFuelState($flight, $now) : null;
        $remainingKg = $fuel !== null ? (int) $fuel['remaining_kg'] : PHP_INT_MAX;
        $finalReserveKg = $fuel !== null ? (int) $fuel['final_reserve_kg'] : 0;

        $originBlocked = $origin === null
            || $origin->activeNotam() !== null
            || (
                $origin->owner_airline_id !== null
                && $origin->owner_airline_id !== $airline->id
                && $this->contracts->isSanctionedBetween($match, $airline->id, $origin->owner_airline_id)
            );

        $returnPlan = ($plane && $origin)
            ? $this->airspace->planRoute(
                $match,
                $airline,
                ['lat' => (float) $pos['lat'], 'lng' => (float) $pos['lng']],
                $origin,
                $plane
            )
            : null;

        if ($returnPlan !== null && ! empty($returnPlan['path_blocked'])) {
            $originBlocked = true;
        }

        $origAp = $origin?->airport;
        $distToOriginKm = $returnPlan !== null
            ? max(50.0, (float) $returnPlan['actual_distance_km'])
            : ($origAp
                ? max(50.0, $this->airspace->geodesicDistanceKm((float) $pos['lat'], (float) $pos['lng'], (float) $origAp->latitude, (float) $origAp->longitude))
                : (float) max(50, (int) $flight->distance_km));

        $burnRate = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: ($plane?->fuel_burn_kg_per_km ?? 3.0)));
        $condition = (float) ($flight->airlineAirplane?->condition ?? 100.0);
        $burnMult = $condition < (float) config('game.fuel.neglect_leak_condition_threshold', 25.0) ? 1.35 : 1.0;

        $returnWindKts = ($plane && $origAp)
            ? $this->weather->routeWindComponentKts(
                $match,
                (float) $pos['lat'],
                (float) $pos['lng'],
                (float) $origAp->latitude,
                (float) $origAp->longitude,
                (int) ($flight->cleared_cruise_alt_ft ?: $plane->cruise_altitude_ft)
            )
            : 0.0;
        $speedKts = max(120.0, ((float) ($plane?->speed_kmh ?? 820)) * 0.539957);
        $gsKts = max(90.0, $speedKts + $returnWindKts);
        $windBurnRatio = max(0.78, min(1.40, $speedKts / $gsKts));
        $fuelNeededToOriginKg = (int) ceil($distToOriginKm * $burnRate * $burnMult * $windBurnRatio * 1.05);

        $canSafelyRtb = ! $originBlocked
            && (! $hasFuelTracking || $remainingKg >= ($fuelNeededToOriginKg + $finalReserveKg));

        if ($canSafelyRtb) {
            return $this->initiateReturnToOrigin($flight, $reasonCode, $reasonFa);
        }

        // Fuel cannot safely cover RTB to origin (or origin itself is blocked) -> divert to nearest safe reachable alternate!
        $excluded = $excludeTargets;
        if ($origin !== null) {
            $excluded[] = "hub:{$origin->id}";
        }
        $excluded = array_values(array_unique($excluded));

        $emgType = ($fuel !== null && (($fuel['is_mayday'] ?? false) || $remainingKg < $fuelNeededToOriginKg))
            ? EmergencyTypeEnum::MAYDAY_FUEL
            : EmergencyTypeEnum::MINIMUM_FUEL;

        try {
            $emergencies = app(EmergencyDiversionService::class);
            $ranked = $emergencies->findRankedAlternateAirports($flight, $pos, $emgType, $excluded, 15);
            $bestAlt = $this->pickBestSafeAlternate($ranked);

            if ($bestAlt !== null) {
                $targetEmgType = (($bestAlt['has_notam'] ?? false) || ($bestAlt['is_sanctioned'] ?? false))
                    ? EmergencyTypeEnum::MAYDAY_FUEL
                    : $emgType;

                try {
                    $emergencies->initiateEmergencyDiversion(
                        $flight->fresh(),
                        (string) $bestAlt['type'],
                        (int) $bestAlt['id'],
                        $targetEmgType,
                        'pilot_auto',
                        $excluded
                    );

                    return $flight->fresh();
                } catch (\Throwable $divErr) {
                    Log::warning("Fuel-safe NOTAM/sanction emergency diversion fallback for flight {$flight->id}: {$divErr->getMessage()}");

                    $freshFlight = $flight->fresh();
                    $freshFlight->update([
                        'emergency_type' => $freshFlight->emergency_type ?? $targetEmgType,
                        'emergency_severity' => $targetEmgType->defaultSeverity(),
                        'emergency_started_at' => $freshFlight->emergency_started_at ?? $now,
                        'squawk_code' => $targetEmgType->isMayday() ? '7700' : $freshFlight->squawk_code,
                    ]);

                    return $emergencies->executeApprovedDiversion(
                        $freshFlight->fresh(),
                        (string) $bestAlt['type'],
                        (int) $bestAlt['id']
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Fuel-safe alternate search fallback for flight {$flight->id}: {$e->getMessage()}");
        }

        return $this->initiateReturnToOrigin($flight, $reasonCode, $reasonFa);
    }

    /**
     * Picks the best fuel-reachable, non-hazard alternate airport from EmergencyDiversionService::findRankedAlternateAirports(),
     * prioritizing open (non-NOTAM, non-sanctioned) airports with suitable runways first.
     *
     * @param  array<int, array<string, mixed>>  $ranked
     * @return array<string, mixed>|null
     */
    private function pickBestSafeAlternate(array $ranked): ?array
    {
        foreach ($ranked as $cand) {
            if (($cand['is_fuel_reachable'] ?? false)
                && ! ($cand['notam_is_physical_hazard'] ?? false)
                && ! ($cand['has_notam'] ?? false)
                && ! ($cand['is_sanctioned'] ?? false)
                && ($cand['is_runway_suitable'] ?? false)) {
                return $cand;
            }
        }

        foreach ($ranked as $cand) {
            if (($cand['is_fuel_reachable'] ?? false)
                && ! ($cand['notam_is_physical_hazard'] ?? false)
                && ! ($cand['has_notam'] ?? false)
                && ! ($cand['is_sanctioned'] ?? false)
                && (($cand['is_runway_suitable'] ?? false) || ($cand['is_runway_marginal'] ?? false))) {
                return $cand;
            }
        }

        foreach ($ranked as $cand) {
            if (($cand['is_fuel_reachable'] ?? false)
                && ! ($cand['notam_is_physical_hazard'] ?? false)
                && (($cand['is_runway_suitable'] ?? false) || ($cand['is_runway_marginal'] ?? false))) {
                return $cand;
            }
        }

        foreach ($ranked as $cand) {
            if (($cand['is_fuel_reachable'] ?? false) && ! ($cand['notam_is_physical_hazard'] ?? false)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * Turns an in-flight aircraft around via TrajectoryBuilderService::rebuildMidFlightTrajectory
     * with a smooth bank-limited turn arc, NEVER wiping flown trail, and preserving fuel continuity!
     */
    public function initiateReturnToOrigin(Flight $flight, string $reasonCode, string $reasonFa): Flight
    {
        return DB::transaction(function () use ($flight, $reasonCode, $reasonFa): Flight {
            $locked = Flight::where('id', $flight->id)
                ->with(['gameMatch', 'airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING], true)) {
                return $locked;
            }

            $match = $locked->gameMatch;
            $airline = $locked->airline;
            $plane = $locked->airlineAirplane->airplane;
            $live = GameTickEngine::evaluateFlightCached($locked);

            $returnPlan = $this->airspace->planRoute(
                $match,
                $airline,
                ['lat' => (float) $live['lat'], 'lng' => (float) $live['lng']],
                $locked->originAirport,
                $plane
            );

            $origIata = $locked->originAirport->airport->iata_code;
            $origMetar = $this->weather->getHubMetar($match, $origIata);
            $origRunway = $this->runways->selectActiveRunway($origIata, $origMetar);
            $windKts = $this->weather->routeWindComponentKts(
                $match,
                (float) $live['lat'],
                (float) $live['lng'],
                (float) $locked->originAirport->airport->latitude,
                (float) $locked->originAirport->airport->longitude,
                (int) ($locked->cleared_cruise_alt_ft ?: $plane->cruise_altitude_ft)
            );

            $returnKm = max(50, $returnPlan['actual_distance_km']);
            $returnFuelKg = $this->geo->estimateFuelBurnKg($plane, (float) $returnKm, $windKts);
            $returnFuelCost = max(0, (int) round($returnFuelKg * (float) config('game.finance.base_fuel_price_per_kg', 0.85) * (float) $match->global_fuel_index));

            if ($returnFuelCost > 0) {
                $this->finance->chargeOperational(
                    $airline,
                    $returnFuelCost,
                    'fuel_cost',
                    "سوخت مسیر بازگشت به مبدأ (RTB) پرواز {$locked->flight_number}"
                );
            }

            $rebuilt = $this->trajectoryBuilder->rebuildMidFlightTrajectory(
                $locked,
                $live,
                $returnPlan['waypoints'],
                $origRunway,
                $origMetar,
                $windKts,
                max(1.0, $match->effectiveTimeScale()),
                'rtb'
            );

            $now = now();
            $returnDurationGameMins = $this->geo->estimateFlightDurationGameMinutes((float) $returnKm, (float) $plane->speed_kmh, $windKts, $plane);
            $returnRealSecs = $this->realSecondsForGameMinutes($match, $returnDurationGameMins);

            // TrajectoryBuilderService::rebuildMidFlightTrajectory preserves cum_dist_start_km = $flownKmSoFar,
            // so TrajectoryEvaluator::evaluate() already returns cumulative flown_km — NEVER double-count fuel_extra_burned_kg!
            $hasRebuilt = is_array($rebuilt) && ! empty($rebuilt['segments']);
            $nextExtraBurnedKg = (int) $locked->fuel_extra_burned_kg;
            if (! $hasRebuilt) {
                $burnRate = max(0.15, (float) ($locked->fuel_burn_rate_kg_per_km ?: $plane->fuel_burn_kg_per_km));
                $nextExtraBurnedKg += (int) round(((float) ($live['flown_km'] ?? 0.0)) * $burnRate);
            }

            $locked->update([
                'status' => FlightStatusEnum::RETURNING,
                'flight_phase' => 'returning',
                'return_reason' => $reasonCode,
                'return_reason_fa' => $reasonFa,
                'return_started_at' => $now,
                'return_origin_lat' => (float) $live['lat'],
                'return_origin_lng' => (float) $live['lng'],
                'active_runway_arr' => (string) ($origRunway['runway_id'] ?? $locked->active_runway_arr),
                'wind_component_kts' => (int) round($windKts),
                'waypoints_json' => $returnPlan['waypoints'],
                'trajectory_json' => $hasRebuilt ? $rebuilt : $locked->trajectory_json,
                'flown_history_json' => $rebuilt['flown_history'] ?? $locked->flown_history_json,
                'route_version' => (int) ($rebuilt['route_version'] ?? (((int) $locked->route_version) + 1)),
                'holding_until' => null,
                'holding_fix_json' => null,
                'departed_at' => $now,
                'airborne_at' => $now,
                'touchdown_at' => isset($rebuilt['touchdown_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['touchdown_ms'], config('app.timezone')) : $now->copy()->addSeconds(max(5, $returnRealSecs - 8)),
                'arrived_gate_at' => isset($rebuilt['arrived_gate_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['arrived_gate_ms'], config('app.timezone')) : $now->copy()->addSeconds(max(8, $returnRealSecs - 3)),
                'landed_at' => isset($rebuilt['end_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['end_ms'], config('app.timezone')) : $now->copy()->addSeconds($returnRealSecs),
                'return_fuel_cost' => $returnFuelCost,
                'fuel_cost' => $locked->fuel_cost + $returnFuelCost,
                'fuel_extra_burned_kg' => $nextExtraBurnedKg,
            ]);
            GameTickEngine::invalidateFlightEvalCache($locked->id);

            $this->atc->emitGoAroundRtb($locked, $reasonFa);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => $airline->id,
                'flight_id' => $locked->id,
                'type' => MatchEventTypeEnum::AIRSPACE_RTB,
                'severity' => 'danger',
                'title_fa' => "بازگشت اضطراری پرواز {$locked->flight_number} به مبدأ!",
                'description_fa' => "{$reasonFa}. هواپیما با قوس نرم به سمت {$locked->originAirport->airport->city_fa} ({$origIata}) دور زد (سوخت برگشت: $".number_format($returnFuelCost).').',
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Completes RETURNING flights that have touched back down at their origin airport,
     * updating FH + FC + Check A/C counters accurately.
     */
    public function processReturningLandings(GameMatch $match): void
    {
        $dueReturns = $match->flights()
            ->with([
                'airline',
                'airlineAirplane.airplane',
                'airlineAirplane.activeLease',
                'originAirport.airport',
                'schedule',
                'freightOrder',
            ])
            ->where(function ($q): void {
                $q->where('status', FlightStatusEnum::RETURNING)
                    ->orWhere(function ($o): void {
                        $o->where('status', FlightStatusEnum::OFFBOARDING)
                            ->whereNotNull('return_started_at');
                    });
            })
            ->where('landed_at', '<=', now())
            ->get();

        foreach ($dueReturns as $flight) {
            DB::transaction(function () use ($flight): void {
                $locked = Flight::where('id', $flight->id)->lockForUpdate()->firstOrFail();
                $isReturningFlight = $locked->status === FlightStatusEnum::RETURNING
                    || ($locked->status === FlightStatusEnum::OFFBOARDING && $locked->return_started_at !== null);
                if (! $isReturningFlight || $locked->is_revenue_settled) {
                    return;
                }

                $aircraft = $flight->airlineAirplane;
                $planeModel = $aircraft->airplane;
                $airline = $flight->airline;
                $originAirport = $flight->originAirport;

                $this->atc->emitApproachAndLandingClearance($locked, true);
                $this->atc->emitTaxiInClearance($locked, true);
                $this->atc->emitOffboarding($locked, true);

                $refundedGross = (int) $locked->gross_revenue;
                $flightHours = max(0.4, ($locked->duration_game_minutes * 1.1) / 60.0);
                $crewHourly = max(150, (int) ($planeModel->crew_cost_per_hour ?: config('game.finance.crew_cost_per_hour_base', 1050)));
                $crewCost = (int) round($flightHours * $crewHourly);

                if ($crewCost > 0) {
                    $this->finance->chargeOperational($airline, $crewCost, 'crew_cost', "هزینه خدمه پرواز بازگشتی {$locked->flight_number}");
                }

                if ($flight->freightOrder) {
                    $order = $flight->freightOrder;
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

                $netProfit = -($locked->fuel_cost + $crewCost);

                $locked->update([
                    'gross_revenue' => 0,
                    'passenger_revenue' => 0,
                    'vip_revenue' => 0,
                    'cargo_revenue' => 0,
                    'return_refund_cost' => $refundedGross,
                    'crew_cost' => $crewCost,
                    'net_profit' => $netProfit,
                    'is_revenue_settled' => true,
                    'flight_phase' => 'offboarding',
                    'status' => FlightStatusEnum::RETURNED,
                ]);

                $wear = $this->computeFlightWear($planeModel, $flightHours);

                $nextStatus = AirlineAirplaneStatusEnum::IDLE;
                if ($flight->schedule) {
                    $originSide = $locked->origin_match_airport_id === $flight->schedule->outbound_origin_id ? 'outbound' : 'inbound';

                    if (! $flight->schedule->is_active || in_array($locked->return_reason, ['mid_flight_sanction', 'detour_out_of_range'], true)) {
                        $flight->schedule->update([
                            'is_active' => false,
                            'next_leg' => $originSide,
                        ]);
                        $nextStatus = AirlineAirplaneStatusEnum::IDLE;
                    } else {
                        $flight->schedule->update([
                            'next_leg' => $originSide,
                            'next_departure_at' => now()->addSeconds(60),
                        ]);
                        $nextStatus = AirlineAirplaneStatusEnum::SCHEDULED;
                    }
                }

                $aircraft->update([
                    'current_match_airport_id' => $originAirport->id,
                    'current_diversion_airport_id' => null,
                    'condition' => max(5.0, round($aircraft->condition - $wear, 2)),
                    'total_flight_hours' => round($aircraft->total_flight_hours + $flightHours, 2),
                    'total_flight_cycles' => ((int) $aircraft->total_flight_cycles) + 1,
                    'fh_since_check_a' => round(((float) $aircraft->fh_since_check_a) + $flightHours, 2),
                    'fh_since_check_c' => round(((float) $aircraft->fh_since_check_c) + $flightHours, 2),
                    'status' => $nextStatus,
                ]);

                $repHit = $locked->return_reason === 'slot_full'
                    ? (float) config('game.airspace.rtb_slot_full_reputation_hit', 0.6)
                    : 0.0;
                if ($repHit > 0) {
                    $airline->update(['reputation' => max(10.0, round($airline->reputation - $repHit, 2))]);
                }
            });
        }
    }

    /**
     * Settles arriving FLYING/OFFBOARDING flights using FinanceLedgerService::calculateFlightCostBreakdown:
     * - Zero Revenue Share!
     * - Real MTOW landing, Pax terminal / Cargo handling, Overflight FIR nav, Catering, Gate parking, Crew, Maint reserve, Insurance.
     * - Wet Lease (ACMI) lessor pays crew + maintenance reserve + hull insurance!
     * - Updates total_flight_cycles += 1, fh_since_check_a, fh_since_check_c, and FH+FC wear!
     */
    public function processLandings(GameMatch $match): void
    {
        $dueLanding = $match->flights()
            ->with([
                'airline.alliance',
                'airline.wallet',
                'airlineAirplane.airplane',
                'airlineAirplane.activeSchedule',
                'airlineAirplane.activeLease.lessorAirline.wallet',
                'originAirport.airport',
                'destinationAirport.ownerAirline.wallet',
                'destinationAirport.airport',
                'routeContract.targetAirline',
                'freightOrder',
            ])
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::OFFBOARDING])
            ->whereNull('return_started_at')
            ->whereNull('diverted_from_match_airport_id')
            ->where('landed_at', '<=', now())
            ->get();

        foreach ($dueLanding as $flight) {
            DB::transaction(function () use ($match, $flight): void {
                $locked = Flight::where('id', $flight->id)->lockForUpdate()->firstOrFail();
                if (
                    ! in_array($locked->status, [FlightStatusEnum::FLYING, FlightStatusEnum::OFFBOARDING], true)
                    || $locked->return_started_at !== null
                    || $locked->diverted_from_match_airport_id !== null
                    || $locked->is_revenue_settled
                ) {
                    return;
                }

                $aircraft = $flight->airlineAirplane;
                $planeModel = $aircraft->airplane;
                $airline = $flight->airline;
                $originAirport = $flight->originAirport;
                $destAirport = $flight->destinationAirport;

                if (! ($locked->status === FlightStatusEnum::OFFBOARDING && $locked->flight_phase === 'offboarding')) {
                    $this->atc->emitApproachAndLandingClearance($locked, false);
                    $this->atc->emitTaxiInClearance($locked, false);
                    $this->atc->emitOffboarding($locked, false);
                }

                // Skill-based serious incident ONLY if condition was willfully neglected below danger threshold
                if ($aircraft->condition < (float) config('game.maintenance.danger_threshold', 35.0)) {
                    $incidentChance = $aircraft->condition < 15.0 ? 8 : 3;
                    if (random_int(1, 100) <= $incidentChance) {
                        $repairFine = (int) round($aircraft->depreciatedValue() * 0.08);
                        $this->finance->chargeOperational($airline, $repairFine, 'incident_penalty', "خسارت و جریمه سانحه فنی پرواز {$locked->flight_number}");
                        $airline->update(['reputation' => max(10.0, $airline->reputation - 10.0)]);
                        $aircraft->update([
                            'status' => AirlineAirplaneStatusEnum::MAINTENANCE,
                            'condition' => 45.0,
                            'maintenance_ends_at' => now()->addSeconds(360),
                            'current_match_airport_id' => $destAirport->id,
                            'current_diversion_airport_id' => null,
                            'total_flight_cycles' => ((int) $aircraft->total_flight_cycles) + 1,
                        ]);
                        $locked->update([
                            'status' => FlightStatusEnum::INCIDENT,
                            'flight_phase' => 'offboarding',
                            'is_revenue_settled' => true,
                            'net_profit' => -($locked->fuel_cost + $repairFine),
                        ]);

                        MatchEvent::create([
                            'game_match_id' => $match->id,
                            'airline_id' => $airline->id,
                            'flight_id' => $locked->id,
                            'type' => MatchEventTypeEnum::INCIDENT,
                            'severity' => 'danger',
                            'title_fa' => "سانحه فنی هنگام فرود پرواز {$locked->flight_number}!",
                            'description_fa' => "بی‌توجهی به سرویس هواپیمای {$aircraft->callsign} منجر به سانحه فرود، افت اعتبار و هزینه تعمیر $".number_format($repairFine).' شد.',
                        ]);

                        return;
                    }
                }

                $isFerry = $locked->flight_type === FlightTypeEnum::FERRY;
                $gross = $isFerry ? 0 : (int) $locked->gross_revenue;

                if ($flight->freightOrder) {
                    $order = $flight->freightOrder;
                    if ($locked->landed_at->lte($order->deadline_at)) {
                        $order->update(['status' => FreightOrderStatusEnum::COMPLETED]);
                    } else {
                        $gross = max(0, $gross - $order->failure_penalty);
                        $order->update(['status' => FreightOrderStatusEnum::FAILED]);
                    }
                }

                // Split revenue cleanly by strict 2-mode (Passenger, VIP, Cargo)
                [$paxRev, $vipRev, $cargoRev] = $this->resolveSplitRevenues($locked, $gross, $isFerry);

                $flightHours = max(0.35, ($locked->duration_game_minutes ?: 45) / 60.0);
                $payloadKg = $locked->isCargo() ? $locked->totalCargoKg() : ($locked->totalPassengers() * 95);
                $actualFuelBurnKg = $this->geo->estimateFuelBurnKg($planeModel, (float) $locked->distance_km, (float) $locked->wind_component_kts, $payloadKg);

                // Exact real-world itemized cost breakdown from FinanceLedgerService (ZERO revenue share!)
                $breakdown = $this->finance->calculateFlightCostBreakdown(
                    $locked,
                    $planeModel,
                    $originAirport,
                    $destAirport,
                    $flight->routeContract,
                    $flightHours,
                    (float) $locked->distance_km,
                    $actualFuelBurnKg,
                    (float) $match->global_fuel_index
                );

                // Consolidate ALL itemized revenue & operating fee entries into 1 atomic wallet batch
                // (preserves every exact itemized transaction row while cutting 8-14 wallet roundtrips to 1!)
                $ledgerEntries = [];

                if (! $isFerry && $gross > 0) {
                    if ($locked->flight_type?->isCharter()) {
                        $cat = $locked->isCargo() ? 'cargo_charter_revenue' : 'vip_charter_revenue';
                        $desc = $locked->isCargo()
                            ? "درآمد چارتِر باری {$locked->flight_number} (".number_format($locked->totalCargoKg()).' کیلو بار)'
                            : "درآمد چارتِر VIP {$locked->flight_number} ({$locked->booked_vip} مسافر VIP)";
                        $ledgerEntries[] = [
                            'airline' => $airline,
                            'type' => 'deposit',
                            'amount' => $gross,
                            'category' => $cat,
                            'description_fa' => $desc,
                            'meta' => ['flight_id' => $locked->id],
                        ];
                    } else {
                        if ($paxRev > 0) {
                            $ledgerEntries[] = [
                                'airline' => $airline,
                                'type' => 'deposit',
                                'amount' => $paxRev,
                                'category' => 'passenger_revenue',
                                'description_fa' => "درآمد بلیت مسافری {$locked->flight_number} (".($locked->booked_eco + $locked->booked_biz).' مسافر)',
                                'meta' => ['flight_id' => $locked->id],
                            ];
                        }
                        if ($vipRev > 0) {
                            $ledgerEntries[] = [
                                'airline' => $airline,
                                'type' => 'deposit',
                                'amount' => $vipRev,
                                'category' => 'vip_revenue',
                                'description_fa' => "درآمد صندلی VIP پرواز {$locked->flight_number} ({$locked->booked_vip} VIP)",
                                'meta' => ['flight_id' => $locked->id],
                            ];
                        }
                        if ($cargoRev > 0) {
                            $ledgerEntries[] = [
                                'airline' => $airline,
                                'type' => 'deposit',
                                'amount' => $cargoRev,
                                'category' => 'cargo_revenue',
                                'description_fa' => "درآمد حمل بار پرواز {$locked->flight_number} (".number_format($locked->totalCargoKg()).' کیلو بار)',
                                'meta' => ['flight_id' => $locked->id],
                            ];
                        }
                    }
                }

                // Destination airport fees (MTOW landing + Pax terminal + Cargo handling + Gate parking)
                $destOwner = ($destAirport->ownerAirline && $destAirport->owner_airline_id !== $airline->id)
                    ? $destAirport->ownerAirline
                    : null;

                $this->pushAirportOrGovFeeEntries($ledgerEntries, $airline, $destOwner, (int) $breakdown['mtow_landing_fee'], 'airport_landing_fee', "عوارض فرود MTOW پرواز {$locked->flight_number} در {$destAirport->airport->iata_code}");
                $this->pushAirportOrGovFeeEntries($ledgerEntries, $airline, $destOwner, (int) $breakdown['pax_terminal_fee'], 'pax_terminal_fee', "عوارض ترمینال مسافر {$locked->flight_number} در {$destAirport->airport->iata_code}");
                $this->pushAirportOrGovFeeEntries($ledgerEntries, $airline, $destOwner, (int) $breakdown['cargo_handling_fee'], 'cargo_handling_fee', "هزینه هندلینگ بار {$locked->flight_number} در {$destAirport->airport->iata_code}");
                $this->pushAirportOrGovFeeEntries($ledgerEntries, $airline, $destOwner, (int) $breakdown['gate_parking_fee'], 'gate_parking_fee', "هزینه پارکینگ گیت {$locked->flight_number} در {$destAirport->airport->iata_code}");

                // En-route navigation & passenger catering
                if ((int) $breakdown['overflight_nav_fee'] > 0) {
                    $ledgerEntries[] = [
                        'airline' => $airline,
                        'type' => 'withdraw',
                        'amount' => (int) $breakdown['overflight_nav_fee'],
                        'category' => 'overflight_nav_fee',
                        'description_fa' => "عوارض ناوبری FIR پرواز {$locked->flight_number}",
                        'meta' => [],
                    ];
                }
                if ((int) $breakdown['catering_handling_cost'] > 0) {
                    $ledgerEntries[] = [
                        'airline' => $airline,
                        'type' => 'withdraw',
                        'amount' => (int) $breakdown['catering_handling_cost'],
                        'category' => 'catering_handling_cost',
                        'description_fa' => "هزینه کترینگ و خدمات کابین {$locked->flight_number}",
                        'meta' => [],
                    ];
                }

                // Crew, Maintenance Reserve & Hull Insurance — Wet Lease lessor covers when wet-leased!
                if (! empty($breakdown['is_wet_leased']) && ! empty($breakdown['lessor_airline_id']) && (int) $breakdown['wet_lease_lessor_covered_cost'] > 0) {
                    $lessor = $aircraft->activeLease?->lessorAirline;
                    if (! $lessor || $lessor->id !== (int) $breakdown['lessor_airline_id']) {
                        $lessor = Airline::with('wallet')->find((int) $breakdown['lessor_airline_id']);
                    }
                    if ($lessor) {
                        $ledgerEntries[] = [
                            'airline' => $lessor,
                            'type' => 'withdraw',
                            'amount' => (int) $breakdown['wet_lease_lessor_covered_cost'],
                            'category' => 'crew_cost',
                            'description_fa' => "هزینه خدمه/تعمیرات/بیمه اجاره مرطوب (Wet Lease) پرواز {$locked->flight_number}",
                            'meta' => [],
                        ];
                    }
                } else {
                    if ((int) $breakdown['crew_cost'] > 0) {
                        $ledgerEntries[] = [
                            'airline' => $airline,
                            'type' => 'withdraw',
                            'amount' => (int) $breakdown['crew_cost'],
                            'category' => 'crew_cost',
                            'description_fa' => "هزینه خدمه پرواز {$locked->flight_number}",
                            'meta' => [],
                        ];
                    }
                    if ((int) $breakdown['maintenance_reserve_cost'] > 0) {
                        $ledgerEntries[] = [
                            'airline' => $airline,
                            'type' => 'withdraw',
                            'amount' => (int) $breakdown['maintenance_reserve_cost'],
                            'category' => 'maintenance_reserve',
                            'description_fa' => "ذخیره تعمیرات دوره‌ای {$locked->flight_number}",
                            'meta' => [],
                        ];
                    }
                    if ((int) $breakdown['insurance_cost'] > 0) {
                        $ledgerEntries[] = [
                            'airline' => $airline,
                            'type' => 'withdraw',
                            'amount' => (int) $breakdown['insurance_cost'],
                            'category' => 'hull_insurance',
                            'description_fa' => "بیمه بدنه و مسئولیت {$locked->flight_number}",
                            'meta' => [],
                        ];
                    }
                }

                if ($ledgerEntries !== []) {
                    $this->finance->applyBatchEntries($ledgerEntries);
                }

                // Fuel was already deducted at takeoff; compute true net profit using actual fuel_cost + landed opex
                $landedOpex = (int) $breakdown['mtow_landing_fee']
                    + (int) $breakdown['pax_terminal_fee']
                    + (int) $breakdown['cargo_handling_fee']
                    + (int) $breakdown['overflight_nav_fee']
                    + (int) $breakdown['catering_handling_cost']
                    + (int) $breakdown['gate_parking_fee']
                    + (int) $breakdown['crew_cost']
                    + (int) $breakdown['maintenance_reserve_cost']
                    + (int) $breakdown['insurance_cost']
                    + (int) $locked->transit_fee_cost;

                $netProfit = $gross - (int) $locked->fuel_cost - $landedOpex;

                $locked->update([
                    'gross_revenue' => $gross,
                    'passenger_revenue' => $paxRev,
                    'vip_revenue' => $vipRev,
                    'cargo_revenue' => $cargoRev,
                    'landing_fee_cost' => (int) $breakdown['mtow_landing_fee'],
                    'pax_terminal_fee_cost' => (int) $breakdown['pax_terminal_fee'],
                    'cargo_handling_fee_cost' => (int) $breakdown['cargo_handling_fee'],
                    'overflight_nav_fee_cost' => (int) $breakdown['overflight_nav_fee'],
                    'catering_handling_cost' => (int) $breakdown['catering_handling_cost'],
                    'gate_parking_fee_cost' => (int) $breakdown['gate_parking_fee'],
                    'service_fee_cost' => 0, // Revenue Share eliminated!
                    'crew_cost' => (int) $breakdown['crew_cost'],
                    'maintenance_reserve_cost' => (int) $breakdown['maintenance_reserve_cost'],
                    'insurance_cost' => (int) $breakdown['insurance_cost'],
                    'net_profit' => $netProfit,
                    'is_revenue_settled' => true,
                    'flight_phase' => 'offboarding',
                    'status' => FlightStatusEnum::LANDED,
                ]);

                // Real FH + FC wear & Check A/C counters!
                $wear = $this->computeFlightWear($planeModel, $flightHours);
                $nextStatus = (! $isFerry && $aircraft->activeSchedule) ? AirlineAirplaneStatusEnum::SCHEDULED : AirlineAirplaneStatusEnum::IDLE;

                $aircraft->update([
                    'current_match_airport_id' => $destAirport->id,
                    'current_diversion_airport_id' => null,
                    'condition' => max(5.0, round($aircraft->condition - $wear, 2)),
                    'total_flight_hours' => round($aircraft->total_flight_hours + $flightHours, 2),
                    'total_flight_cycles' => ((int) $aircraft->total_flight_cycles) + 1,
                    'fh_since_check_a' => round(((float) $aircraft->fh_since_check_a) + $flightHours, 2),
                    'fh_since_check_c' => round(((float) $aircraft->fh_since_check_c) + $flightHours, 2),
                    'status' => $nextStatus,
                ]);

                if ($isFerry) {
                    MatchEvent::create([
                        'game_match_id' => $match->id,
                        'airline_id' => $airline->id,
                        'flight_id' => $locked->id,
                        'type' => MatchEventTypeEnum::MATCH_STATUS,
                        'severity' => 'info',
                        'title_fa' => "انتقال هواپیمای {$aircraft->callsign} به {$destAirport->airport->iata_code} تکمیل شد",
                        'description_fa' => "پرواز انتقال خالی {$locked->flight_number} در فرودگاه {$destAirport->airport->city_fa} ({$destAirport->airport->iata_code}) فرود آمد و آماده مأموریت است.",
                    ]);
                } elseif ($locked->delay_minutes === 0) {
                    $airline->update(['reputation' => min(100.0, round($airline->reputation + 0.25, 2))]);
                }
            });
        }
    }

    public function delayFlight(Airline $airline, Flight $flight, int $extraMinutes, string $reason): Flight
    {
        if ($flight->airline_id !== $airline->id) {
            throw new RuntimeException('شما مالک این پرواز نیستید.');
        }

        if (! in_array($flight->status, [FlightStatusEnum::SCHEDULED, FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
            throw new RuntimeException('پروازی که بلند شده، فرود آمده یا لغو شده قابل تأخیر نیست.');
        }

        $flight->loadMissing('gameMatch');
        $extraGameMinutes = max(1, min(360, $extraMinutes));
        $timeScale = max(0.0167, (float) ($flight->gameMatch?->effectiveTimeScale() ?? 60.0));
        $extraRealSeconds = max(1, (int) round(($extraGameMinutes * 60.0) / $timeScale));

        $shiftedTraj = $this->trajectoryBuilder->shiftTrajectoryForPause($flight, $extraRealSeconds);
        if (empty($shiftedTraj['segments'])) {
            $shiftedTraj = $this->shiftTrajectoryBySeconds($flight->trajectory_json, $extraRealSeconds);
        }

        $flight->update([
            'status' => FlightStatusEnum::DELAYED,
            'delay_minutes' => ((int) $flight->delay_minutes) + $extraGameMinutes,
            'delay_reason' => mb_substr(trim($reason), 0, 250),
            'trajectory_json' => ! empty($shiftedTraj) ? $shiftedTraj : $flight->trajectory_json,
            'taxi_out_at' => $flight->taxi_out_at?->copy()->addSeconds($extraRealSeconds),
            'departed_at' => $flight->departed_at?->copy()->addSeconds($extraRealSeconds),
            'airborne_at' => $flight->airborne_at?->copy()->addSeconds($extraRealSeconds),
            'touchdown_at' => $flight->touchdown_at?->copy()->addSeconds($extraRealSeconds),
            'arrived_gate_at' => $flight->arrived_gate_at?->copy()->addSeconds($extraRealSeconds),
            'landed_at' => $flight->landed_at?->copy()->addSeconds($extraRealSeconds),
        ]);
        GameTickEngine::invalidateFlightEvalCache($flight->id);

        return $flight->fresh();
    }

    public function cancelFlight(Airline $airline, Flight $flight, string $reason): Flight
    {
        if ($flight->airline_id !== $airline->id) {
            throw new RuntimeException('شما مالک این پرواز نیستید.');
        }

        if (! in_array($flight->status, [FlightStatusEnum::SCHEDULED, FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
            throw new RuntimeException('این پرواز دیگر قابل لغو نیست.');
        }

        return DB::transaction(function () use ($airline, $flight, $reason): Flight {
            $penalty = (int) round($flight->gross_revenue * 0.20);
            if ($penalty > 0) {
                $this->finance->chargeOperational($airline, $penalty, 'cancellation_refund_penalty', "خسارت لغو پرواز {$flight->flight_number}");
            }

            $airline->update(['reputation' => max(10.0, round($airline->reputation - 1.5, 2))]);

            if ($flight->freightOrder) {
                $flight->freightOrder->update([
                    'status' => FreightOrderStatusEnum::OPEN,
                    'claimed_by_airline_id' => null,
                    'assigned_flight_id' => null,
                ]);
            }

            $aircraft = $flight->airlineAirplane;
            if ($aircraft) {
                $aircraft->update([
                    'status' => $aircraft->activeSchedule ? AirlineAirplaneStatusEnum::SCHEDULED : AirlineAirplaneStatusEnum::IDLE,
                ]);
            }

            $flight->update([
                'status' => FlightStatusEnum::CANCELED,
                'cancel_reason' => mb_substr(trim($reason), 0, 250),
                'gross_revenue' => 0,
                'passenger_revenue' => 0,
                'vip_revenue' => 0,
                'cargo_revenue' => 0,
                'net_profit' => -$penalty,
                'is_revenue_settled' => true,
            ]);

            return $flight->fresh();
        });
    }

    /**
     * Unified flight creation helper: selects METAR active runways, non-overlapping typed gates,
     * wind-aware duration, realistic cruise altitude (no FL410 cap), ICAO fuel loading,
     * and full deterministic TrajectoryBuilderService 4D trajectory!
     *
     * @param  array<string, mixed>  $routePlan
     * @param  array<string, mixed>  $origMetar
     * @param  array<string, mixed>  $destMetar
     * @param  array<string, mixed>  $extraAttributes
     * @param  array<string, mixed>|null  $customOriginRunway
     * @param  array{0: float, 1: float}|null  $customOriginCoords
     */
    private function createFlightWithTrajectory(
        GameMatch $match,
        Airline $airline,
        AirlineAirplane $aircraft,
        MatchAirport $origin,
        MatchAirport $destination,
        FlightTypeEnum $flightType,
        FlightModeEnum $mode,
        FlightSubModeEnum $tier,
        array $routePlan,
        array $origMetar,
        array $destMetar,
        int $reservePct,
        array $extraAttributes = [],
        int $payloadKg = 0,
        ?array $customOriginRunway = null,
        ?array $customOriginCoords = null,
        ?DiversionAirport $diversionOrigin = null,
        ?array $preloadedOccupiedOrigGates = null,
        ?array $preloadedOccupiedDestGates = null,
    ): Flight {
        $plane = $aircraft->airplane;
        $origAp = $origin->airport;
        $destAp = $destination->airport;

        $oLat = $customOriginCoords[0] ?? (float) $origAp->latitude;
        $oLng = $customOriginCoords[1] ?? (float) $origAp->longitude;
        $dLat = (float) $destAp->latitude;
        $dLng = (float) $destAp->longitude;

        $bearing = $this->geo->bearingFromCoords($oLat, $oLng, $dLat, $dLng);
        $actualKm = (int) $routePlan['actual_distance_km'];
        $cruiseAltFt = $this->runways->assignCruiseAltitude($plane, $bearing, (float) $actualKm, (int) $aircraft->id);

        $windKts = $this->weather->routeWindComponentKts($match, $oLat, $oLng, $dLat, $dLng, $cruiseAltFt);
        $durationGameMins = $this->geo->estimateFlightDurationGameMinutes((float) $actualKm, (float) $plane->speed_kmh, $windKts, $plane);
        $fuelLoadedKg = $this->safety->calculateLoadedFuelKg($actualKm, $plane, $reservePct, $windKts, $payloadKg);

        $origRunway = $customOriginRunway ?? $this->runways->selectActiveRunway(
            $origAp->iata_code,
            $origMetar,
            $plane->requiredTakeoffRunwayM((int) $origAp->elevation_ft, $this->surfaceMultiplier((string) ($origMetar['surface'] ?? 'DRY')))
        );
        $destRunway = $this->runways->selectActiveRunway(
            $destAp->iata_code,
            $destMetar,
            $plane->requiredLandingRunwayM((int) $destAp->elevation_ft, $this->surfaceMultiplier((string) ($destMetar['surface'] ?? 'DRY')))
        );

        // Pick non-overlapping typed gate (P01..P12 for PASSENGER, C01..C04 for CARGO)
        $occupiedOrigGates = $preloadedOccupiedOrigGates ?? $this->occupiedGatesAtHub($match, $origin->id);
        $occupiedDestGates = $preloadedOccupiedDestGates ?? $this->occupiedGatesAtHub($match, $destination->id);
        $origGate = $diversionOrigin
            ? ['gate_code' => 'REMOTE-1', 'coords' => [$oLng, $oLat], 'pushback_coords' => [$oLng, $oLat], 'pushback_node' => 'remote', 'heading_deg' => (float) ($origRunway['heading_deg'] ?? 0)]
            : $this->runways->pickAvailableGate($origAp->iata_code, $mode, $occupiedOrigGates);
        $destGate = $this->runways->pickAvailableGate($destAp->iata_code, $mode, $occupiedDestGates);

        $fallbackTimes = $this->buildPhaseTimestamps($match, $durationGameMins);

        $flight = Flight::create(array_merge([
            'game_match_id' => $match->id,
            'airline_id' => $airline->id,
            'airline_airplane_id' => $aircraft->id,
            'origin_match_airport_id' => $origin->id,
            'destination_match_airport_id' => $destination->id,
            'flight_number' => $this->geo->generateFlightNumber($airline),
            'squawk_code' => $this->runways->generateSquawk(),
            'gate_index' => $aircraft->id % 12,
            'active_runway_dep' => (string) ($origRunway['runway_id'] ?? ''),
            'active_runway_arr' => (string) ($destRunway['runway_id'] ?? ''),
            'assigned_gate_code' => (string) ($origGate['gate_code'] ?? 'P01'),
            'wind_component_kts' => (int) round($windKts),
            'last_fir_iata' => $diversionOrigin?->iata_code ?? $origAp->iata_code,
            'flight_type' => $flightType,
            'flight_mode' => $mode,
            'service_tier' => $tier,
            'flight_phase' => 'onboarding',
            'assigned_cruise_alt_ft' => $cruiseAltFt,
            'cleared_cruise_alt_ft' => $cruiseAltFt,
            'distance_km' => $actualKm,
            'direct_distance_km' => (int) $routePlan['direct_distance_km'],
            'detour_distance_km' => (int) $routePlan['detour_distance_km'],
            'detour_fuel_cost' => (int) $routePlan['detour_fuel_cost'],
            'detour_minutes' => (int) $routePlan['detour_minutes'],
            'fuel_loaded_kg' => $fuelLoadedKg,
            'fuel_reserve_pct' => $reservePct,
            'fuel_burn_rate_kg_per_km' => (float) $plane->fuel_burn_kg_per_km,
            'waypoints_json' => $routePlan['waypoints'],
            'flown_history_json' => [],
            'route_version' => 1,
            'avoided_countries_json' => $routePlan['avoided_countries'],
            'duration_game_minutes' => $durationGameMins,
            'taxi_out_at' => $fallbackTimes['taxi_out_at'],
            'departed_at' => $fallbackTimes['departed_at'],
            'airborne_at' => $fallbackTimes['airborne_at'],
            'touchdown_at' => $fallbackTimes['touchdown_at'],
            'arrived_gate_at' => $fallbackTimes['arrived_gate_at'],
            'landed_at' => $fallbackTimes['landed_at'],
            'status' => FlightStatusEnum::BOARDING,
        ], $extraAttributes));

        // Build full deterministic 4D trajectory and synchronize exact milestone timestamps!
        try {
            $trajectory = $this->trajectoryBuilder->buildFullTrajectory(
                $flight,
                $origRunway,
                $destRunway,
                $routePlan['waypoints'],
                $origMetar,
                $destMetar,
                $windKts,
                max(0.0167, $match->effectiveTimeScale()),
                [
                    'cruise_alt_ft' => $cruiseAltFt,
                    'origin_gate' => $origGate,
                    'dest_gate' => $destGate,
                    'occupied_origin_gates' => $occupiedOrigGates,
                    'occupied_dest_gates' => $occupiedDestGates,
                ]
            );

            $flight->update([
                'trajectory_json' => $trajectory,
                'taxi_out_at' => isset($trajectory['taxi_out_at_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['taxi_out_at_ms'], config('app.timezone')) : $flight->taxi_out_at,
                'departed_at' => isset($trajectory['departed_at_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['departed_at_ms'], config('app.timezone')) : $flight->departed_at,
                'airborne_at' => isset($trajectory['airborne_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['airborne_ms'], config('app.timezone')) : $flight->airborne_at,
                'touchdown_at' => isset($trajectory['touchdown_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['touchdown_ms'], config('app.timezone')) : $flight->touchdown_at,
                'arrived_gate_at' => isset($trajectory['arrived_gate_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['arrived_gate_ms'], config('app.timezone')) : $flight->arrived_gate_at,
                'landed_at' => isset($trajectory['end_ms']) ? Carbon::createFromTimestampMs((int) $trajectory['end_ms'], config('app.timezone')) : $flight->landed_at,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Trajectory build fallback for flight {$flight->id}: {$e->getMessage()}");
        }

        $aircraft->update(['status' => AirlineAirplaneStatusEnum::FLYING]);
        $this->atc->emitOnboardingAndClearance($flight, $diversionOrigin);

        return $flight->fresh();
    }

    /**
     * Applies an atomic mid-flight detour (Sanction or NOTAM) via TrajectoryBuilderService,
     * preserving flown trail & burned fuel continuity!
     *
     * @param  array<string, mixed>  $pos
     * @param  array<string, mixed>  $reroute
     */
    private function applyMidFlightDetour(
        GameMatch $match,
        Flight $fl,
        Airline $operatingAirline,
        Airplane $plane,
        array $pos,
        array $reroute,
        string $closedCountryFa,
        string $sourceLabelEn,
    ): void {
        DB::transaction(function () use ($match, $fl, $operatingAirline, $plane, $pos, $reroute, $closedCountryFa, $sourceLabelEn): void {
            $locked = Flight::where('id', $fl->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FlightStatusEnum::FLYING) {
                return;
            }

            $live = GameTickEngine::evaluateFlightCached($locked);
            $destIata = $locked->destinationAirport->airport->iata_code;
            $destMetar = $this->weather->getHubMetar($match, $destIata);
            $destRunway = $this->runways->selectActiveRunway($destIata, $destMetar);
            $windKts = $this->weather->routeWindComponentKts(
                $match,
                (float) $live['lat'],
                (float) $live['lng'],
                (float) $locked->destinationAirport->airport->latitude,
                (float) $locked->destinationAirport->airport->longitude,
                (int) ($locked->cleared_cruise_alt_ft ?: $plane->cruise_altitude_ft)
            );

            $extraKm = max(0, (int) ($reroute['detour_distance_km'] ?? 0), $reroute['actual_distance_km'] - (int) $pos['remaining_km']);
            $extraFuelKg = $extraKm > 0 ? $this->geo->estimateFuelBurnKg($plane, (float) $extraKm, $windKts) : 0;
            $extraFuelCost = max(0, (int) round($extraFuelKg * (float) config('game.finance.base_fuel_price_per_kg', 0.85) * (float) $match->global_fuel_index));

            $newRemGameMins = $this->geo->estimateFlightDurationGameMinutes((float) $reroute['actual_distance_km'], (float) $plane->speed_kmh, $windKts, $plane);
            $oldRemGameMins = $this->geo->estimateFlightDurationGameMinutes(max(50.0, (float) $pos['remaining_km']), (float) $plane->speed_kmh, $windKts, $plane);
            $extraGameMins = max(0, $newRemGameMins - $oldRemGameMins);

            if ($extraFuelCost > 0) {
                $this->finance->chargeOperational(
                    $operatingAirline,
                    $extraFuelCost,
                    'fuel_cost',
                    "سوخت اضافه تغییر مسیر اضطراری پرواز {$locked->flight_number} (دور زدن {$closedCountryFa})"
                );
            }

            $rebuilt = $this->trajectoryBuilder->rebuildMidFlightTrajectory(
                $locked,
                $live,
                $reroute['waypoints'],
                $destRunway,
                $destMetar,
                $windKts,
                max(1.0, $match->effectiveTimeScale()),
                'notam_detour'
            );

            // rebuildMidFlightTrajectory preserves cum_dist_start_km = $flownKmSoFar -> NEVER double-count fuel_extra_burned_kg!
            $hasRebuilt = is_array($rebuilt) && ! empty($rebuilt['segments']);
            $nextExtraBurnedKg = (int) $locked->fuel_extra_burned_kg;
            if (! $hasRebuilt) {
                $burnRate = max(0.15, (float) ($locked->fuel_burn_rate_kg_per_km ?: $plane->fuel_burn_kg_per_km));
                $nextExtraBurnedKg += (int) round(((float) ($live['flown_km'] ?? $pos['flown_km'])) * $burnRate);
            }

            $existingAvoided = is_array($locked->avoided_countries_json) ? $locked->avoided_countries_json : [];
            $mergedAvoided = collect($existingAvoided)
                ->merge($reroute['avoided_countries'])
                ->unique('iata')
                ->values()
                ->all();

            $now = now();
            $newRemRealSecs = $this->realSecondsForGameMinutes($match, $newRemGameMins);

            $locked->update([
                'waypoints_json' => $reroute['waypoints'],
                'trajectory_json' => $hasRebuilt ? $rebuilt : $locked->trajectory_json,
                'flown_history_json' => $rebuilt['flown_history'] ?? $locked->flown_history_json,
                'route_version' => (int) ($rebuilt['route_version'] ?? (((int) $locked->route_version) + 1)),
                'avoided_countries_json' => $mergedAvoided,
                'wind_component_kts' => (int) round($windKts),
                'distance_km' => $locked->distance_km + $extraKm,
                'detour_distance_km' => $locked->detour_distance_km + $extraKm,
                'detour_fuel_cost' => $locked->detour_fuel_cost + $extraFuelCost,
                'fuel_cost' => $locked->fuel_cost + $extraFuelCost,
                'fuel_extra_burned_kg' => $nextExtraBurnedKg,
                'duration_game_minutes' => $locked->duration_game_minutes + $extraGameMins,
                'detour_minutes' => $locked->detour_minutes + $extraGameMins,
                'departed_at' => $now,
                'airborne_at' => $now,
                'touchdown_at' => isset($rebuilt['touchdown_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['touchdown_ms'], config('app.timezone')) : $now->copy()->addSeconds(max(5, $newRemRealSecs - 6)),
                'arrived_gate_at' => isset($rebuilt['arrived_gate_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['arrived_gate_ms'], config('app.timezone')) : $now->copy()->addSeconds(max(7, $newRemRealSecs - 2)),
                'landed_at' => isset($rebuilt['end_ms']) ? Carbon::createFromTimestampMs((int) $rebuilt['end_ms'], config('app.timezone')) : $now->copy()->addSeconds($newRemRealSecs),
            ]);
            GameTickEngine::invalidateFlightEvalCache($locked->id);

            $exitPrefix = ! empty($reroute['emergency_exit'])
                ? "خروج فوری از نزدیک‌ترین مرز آزاد {$closedCountryFa} و تغییر مسیر پرواز {$locked->flight_number}"
                : "تغییر مسیر اضطراری پرواز {$locked->flight_number}";

            $this->atc->emitAirspaceDetourVector(
                $locked,
                "{$sourceLabelEn} active — turn smoothly to remain 100% clear of closed airspace (+{$extraKm} km detour).",
                "بسته شدن حریم هوایی {$closedCountryFa} — تغییر مسیر نرم با ۰٪ نفوذ (+{$extraKm} کیلومتر دور زدن)."
            );

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => $operatingAirline->id,
                'flight_id' => $locked->id,
                'type' => MatchEventTypeEnum::AIRSPACE_RTB,
                'severity' => 'warning',
                'title_fa' => $exitPrefix,
                'description_fa' => "به‌دلیل بسته شدن حریم هوایی {$closedCountryFa}، پرواز {$locked->flight_number} مسیر خود را کاملاً دور زد (+{$extraKm} کیلومتر، +$".number_format($extraFuelCost).' سوخت اضافه).',
            ]);
        });
    }

    private function abortGroundFlightCleanly(
        Flight $flight,
        string $reason,
        bool $preserveSchedule = false,
        ?Carbon $resumeAt = null,
    ): void {
        if ($flight->freightOrder) {
            $flight->freightOrder->update([
                'status' => $flight->freightOrder->deadline_at->isFuture() ? FreightOrderStatusEnum::OPEN : FreightOrderStatusEnum::EXPIRED,
                'claimed_by_airline_id' => null,
                'assigned_flight_id' => null,
            ]);
        }

        $aircraft = $flight->airlineAirplane;
        if ($aircraft) {
            if ($preserveSchedule && $flight->schedule && $flight->schedule->is_active) {
                $originSide = $flight->origin_match_airport_id === $flight->schedule->outbound_origin_id ? 'outbound' : 'inbound';
                $flight->schedule->update([
                    'next_leg' => $originSide,
                    'next_departure_at' => $resumeAt ?? now()->addSeconds(45),
                ]);
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::SCHEDULED]);
            } else {
                $aircraft->update(['status' => AirlineAirplaneStatusEnum::IDLE]);
            }
        }

        $flight->update([
            'status' => FlightStatusEnum::CANCELED,
            'cancel_reason' => $reason,
            'gross_revenue' => 0,
            'passenger_revenue' => 0,
            'vip_revenue' => 0,
            'cargo_revenue' => 0,
            'net_profit' => 0,
            'is_revenue_settled' => true,
        ]);
    }

    /**
     * Strict 2-mode price sanitizer: zeros out opposite-mode prices unconditionally.
     *
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float}
     */
    private function sanitizeStrictModePrices(
        FlightModeEnum $mode,
        FlightSubModeEnum $tier,
        float $ecoPrice,
        float $bizPrice,
        float $vipPrice,
        float $genCargoRate,
        float $expCargoRate,
    ): array {
        if ($mode === FlightModeEnum::CARGO) {
            return [0.0, 0.0, 0.0, max(0.0, round($genCargoRate, 2)), max(0.0, round($expCargoRate, 2))];
        }

        if ($tier === FlightSubModeEnum::VIP) {
            return [0.0, 0.0, max(0.0, round($vipPrice, 2)), 0.0, 0.0];
        }

        return [
            max(0.0, round($ecoPrice, 2)),
            max(0.0, round($bizPrice, 2)),
            max(0.0, round($vipPrice, 2)),
            0.0,
            0.0,
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function resolveSplitRevenues(Flight $flight, int $gross, bool $isFerry): array
    {
        if ($isFerry || $gross <= 0) {
            return [0, 0, 0];
        }

        $storedSum = (int) $flight->passenger_revenue + (int) $flight->vip_revenue + (int) $flight->cargo_revenue;
        if ($storedSum === $gross && $storedSum > 0) {
            return [(int) $flight->passenger_revenue, (int) $flight->vip_revenue, (int) $flight->cargo_revenue];
        }

        if ($flight->isCargo()) {
            return [0, 0, $gross];
        }

        if ($flight->isVip()) {
            return [0, $gross, 0];
        }

        $vipRaw = (int) round($flight->booked_vip * (float) $flight->vip_price);
        $vipRev = min($gross, max(0, $vipRaw));
        $paxRev = max(0, $gross - $vipRev);

        return [$paxRev, $vipRev, 0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function pushAirportOrGovFeeEntries(array &$entries, Airline $airline, ?Airline $hubOwner, int $amount, string $category, string $descFa): void
    {
        if ($amount <= 0) {
            return;
        }
        if ($hubOwner) {
            $entries[] = [
                'airline' => $airline,
                'type' => 'withdraw',
                'amount' => $amount,
                'category' => $category,
                'description_fa' => $descFa,
                'meta' => ['counterparty_airline_id' => $hubOwner->id],
            ];
            $entries[] = [
                'airline' => $hubOwner,
                'type' => 'deposit',
                'amount' => $amount,
                'category' => $category,
                'description_fa' => $descFa,
                'meta' => ['counterparty_airline_id' => $airline->id],
            ];
        } else {
            $entries[] = [
                'airline' => $airline,
                'type' => 'withdraw',
                'amount' => $amount,
                'category' => $category,
                'description_fa' => $descFa,
                'meta' => [],
            ];
        }
    }

    /**
     * Persists all airborne live telemetry & phase transitions in a single batched SQL CASE UPDATE
     * (replaces 60-80 individual per-flight UPDATE queries every tick!).
     *
     * @param  array<int, array{live_vs_fpm: int, live_gs_kts: int, live_ias_kts: int, live_mach: float, last_fir_iata: ?string, status: string, flight_phase: string}>  $batch
     */
    private function batchUpdateAirborneTelemetry(array $batch): void
    {
        $nowStr = now()->toDateTimeString();

        foreach (array_chunk($batch, 250, true) as $chunk) {
            $vsCases = [];
            $gsCases = [];
            $iasCases = [];
            $machCases = [];
            $firCases = [];
            $statusCases = [];
            $phaseCases = [];
            $vsB = [];
            $gsB = [];
            $iasB = [];
            $machB = [];
            $firB = [];
            $statusB = [];
            $phaseB = [];
            $ids = [];

            foreach ($chunk as $id => $vals) {
                $vsCases[] = 'WHEN ? THEN ?';
                $vsB[] = $id;
                $vsB[] = $vals['live_vs_fpm'];

                $gsCases[] = 'WHEN ? THEN ?';
                $gsB[] = $id;
                $gsB[] = $vals['live_gs_kts'];

                $iasCases[] = 'WHEN ? THEN ?';
                $iasB[] = $id;
                $iasB[] = $vals['live_ias_kts'];

                $machCases[] = 'WHEN ? THEN ?';
                $machB[] = $id;
                $machB[] = $vals['live_mach'];

                $firCases[] = 'WHEN ? THEN ?';
                $firB[] = $id;
                $firB[] = $vals['last_fir_iata'];

                $statusCases[] = 'WHEN ? THEN ?';
                $statusB[] = $id;
                $statusB[] = $vals['status'];

                $phaseCases[] = 'WHEN ? THEN ?';
                $phaseB[] = $id;
                $phaseB[] = $vals['flight_phase'];

                $ids[] = $id;
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'UPDATE flights SET '
                .'live_vs_fpm = CASE id '.implode(' ', $vsCases).' END, '
                .'live_gs_kts = CASE id '.implode(' ', $gsCases).' END, '
                .'live_ias_kts = CASE id '.implode(' ', $iasCases).' END, '
                .'live_mach = CASE id '.implode(' ', $machCases).' END, '
                .'last_fir_iata = CASE id '.implode(' ', $firCases).' END, '
                .'status = CASE id '.implode(' ', $statusCases).' END, '
                .'flight_phase = CASE id '.implode(' ', $phaseCases).' END, '
                .'updated_at = ? '
                .'WHERE id IN ('.$placeholders.')';

            DB::update($sql, array_merge($vsB, $gsB, $iasB, $machB, $firB, $statusB, $phaseB, [$nowStr], $ids));
        }
    }

    private function settleAirportOrGovFee(Airline $airline, ?Airline $hubOwner, int $amount, string $category, string $descFa): void
    {
        if ($amount <= 0) {
            return;
        }
        if ($hubOwner) {
            $this->finance->transferOperational($airline, $hubOwner, $amount, $category, $descFa);
        } else {
            $this->finance->chargeOperational($airline, $amount, $category, $descFa);
        }
    }

    private function computeFlightWear(Airplane $planeModel, float $flightHours): float
    {
        $era = $planeModel->era->value;
        $fhRate = (float) config("game.maintenance.wear_per_flight_hour_{$era}", 0.10);
        $fcRate = (float) config("game.maintenance.wear_per_flight_cycle_{$era}", 0.15);

        return round(($flightHours * $fhRate) + $fcRate, 2);
    }

    /**
     * @return array<int, string>
     */
    private function occupiedGatesAtHub(GameMatch $match, int $matchAirportId): array
    {
        return Flight::where('game_match_id', $match->id)
            ->where(fn ($q) => $q->where('origin_match_airport_id', $matchAirportId)->orWhere('destination_match_airport_id', $matchAirportId))
            ->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::OFFBOARDING])
            ->whereNotNull('assigned_gate_code')
            ->pluck('assigned_gate_code')
            ->all();
    }

    private function surfaceMultiplier(string $surface): float
    {
        return match (strtoupper($surface)) {
            'CONTAMINATED' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
            'WET' => (float) config('game.emergency.wet_runway_factor', 1.15),
            default => 1.0,
        };
    }

    private function mapEvaluatorPhaseToKey(string $phase): string
    {
        return match (strtoupper($phase)) {
            'GATE_BOARDING' => 'onboarding',
            'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT' => 'taxi_out',
            'TAKEOFF_ROLL' => 'takeoff',
            'SID_CLIMB' => 'climb',
            'HOLDING' => 'holding',
            'STAR_APPROACH' => 'approach',
            'FLARE_ROLLOUT' => 'landing',
            'TAXI_IN' => 'taxi_in',
            'OFFBOARDING' => 'offboarding',
            default => 'cruise',
        };
    }

    /**
     * @param  array<string, mixed>|null  $traj
     * @return array<string, mixed>|null
     */
    private function shiftTrajectoryBySeconds(?array $traj, int $deltaSec): ?array
    {
        if (! is_array($traj) || empty($traj['segments']) || $deltaSec === 0) {
            return $traj;
        }

        $shiftMs = $deltaSec * 1000;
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
     * Fallback ground & airborne phase timestamps scaled smoothly by effectiveTimeScale.
     *
     * @return array{taxi_out_at: Carbon, departed_at: Carbon, airborne_at: Carbon, touchdown_at: Carbon, arrived_gate_at: Carbon, landed_at: Carbon}
     */
    private function buildPhaseTimestamps(GameMatch $match, int $durationGameMins, ?Carbon $forcedTakeoffAt = null): array
    {
        $cfg = config('game.atc_ground_phases', []);
        $scale = max(1.0, $match->effectiveTimeScale());

        $onbSec = max(3, (int) round((((int) ($cfg['onboarding_game_min_base'] ?? 15)) * 60.0) / $scale));
        $txOutSec = max(3, (int) round(((int) ($cfg['pushback_game_sec'] ?? 180) + 240) / $scale));
        $toRollSec = max(2, (int) round(((int) ($cfg['takeoff_roll_game_sec'] ?? 42)) / $scale));
        $ldRollSec = max(2, (int) round(((int) ($cfg['landing_roll_game_sec'] ?? 36)) / $scale));
        $txInSec = max(3, (int) round(240.0 / $scale));
        $offbSec = max(3, (int) round((((int) ($cfg['offboarding_game_min_base'] ?? 10)) * 60.0) / $scale));

        $airborneSecs = $this->realSecondsForGameMinutes($match, $durationGameMins);

        if ($forcedTakeoffAt) {
            $departedAt = $forcedTakeoffAt->copy();
            $taxiOutAt = $departedAt->copy()->subSeconds($txOutSec);
        } else {
            $taxiOutAt = now()->addSeconds($onbSec);
            $departedAt = $taxiOutAt->copy()->addSeconds($txOutSec);
        }

        $airborneAt = $departedAt->copy()->addSeconds($toRollSec);
        $touchdownAt = $airborneAt->copy()->addSeconds($airborneSecs);
        $arrivedGateAt = $touchdownAt->copy()->addSeconds($ldRollSec + $txInSec);
        $landedAt = $arrivedGateAt->copy()->addSeconds($offbSec);

        return [
            'taxi_out_at' => $taxiOutAt,
            'departed_at' => $departedAt,
            'airborne_at' => $airborneAt,
            'touchdown_at' => $touchdownAt,
            'arrived_gate_at' => $arrivedGateAt,
            'landed_at' => $landedAt,
        ];
    }

    /**
     * Wraps a MatchAirport hub into an unsaved DiversionAirport value object so AtcRadioService logs
     * the diverted hub's actual Tower/Ground station instead of the flight's original destination.
     */
    private function buildHubDiversionTarget(MatchAirport $hub): DiversionAirport
    {
        $hub->loadMissing('airport');
        $ap = $hub->airport;
        $iata = (string) ($ap?->iata_code ?? '');
        $rwy = $this->runways->forIata($iata) ?? [];

        return new DiversionAirport([
            'iata_code' => $iata,
            'icao_code' => (string) ($ap?->icao_code ?: $iata),
            'name_fa' => (string) ($ap?->name_fa ?: $ap?->city_fa ?: $iata),
            'city_fa' => (string) ($ap?->city_fa ?: $iata),
            'country_fa' => (string) ($ap?->country_fa ?? ''),
            'latitude' => (float) ($ap?->latitude ?? 0.0),
            'longitude' => (float) ($ap?->longitude ?? 0.0),
            'elevation_ft' => (int) ($ap?->elevation_ft ?? 0),
            'runway_id' => (string) ($rwy['runway_id'] ?? '09'),
            'runway_heading_deg' => (float) ($rwy['heading_deg'] ?? 90.0),
            'runway_length_m' => $hub->runwayLengthM(),
            'tower_freq' => (string) ($rwy['frequencies']['tower'] ?? '118.100'),
            'ground_freq' => (string) ($rwy['frequencies']['ground'] ?? '121.700'),
            'approach_freq' => (string) ($rwy['frequencies']['approach'] ?? '124.200'),
        ]);
    }

    private function realSecondsForGameMinutes(GameMatch $match, int $gameMinutes): int
    {
        $effectiveScale = max(1.0, $match->effectiveTimeScale());

        return max(12, (int) round($gameMinutes * (60.0 / $effectiveScale)));
    }
}
