<?php

namespace App\Services;

use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\MatchStatusEnum;
use App\Events\AtcRequestCreated;
use App\Events\AtcRequestResolved;
use App\Models\Airline;
use App\Models\Airplane;
use App\Models\AtcRequest;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AtcRequestService
{
    private const KM_TO_NM = 0.539957;

    private const GROUND_PHASES = [
        'GATE_BOARDING',
        'PUSHBACK',
        'TAXI_OUT',
        'LINEUP_WAIT',
        'TAKEOFF_ROLL',
        'FLARE_ROLLOUT',
        'TAXI_IN',
        'OFFBOARDING',
    ];

    /** @var array<string, int> */
    private const COMMAND_COOLDOWN_SECONDS = [
        'step_climb_fl' => 15,
        'direct_to' => 30,
        'weather_deviation' => 25,
        'speed_change' => 10,
    ];

    public function __construct(
        private readonly AtcRadioService $atc,
        private readonly WeatherAndWindService $weather,
        private readonly TrajectoryEvaluator $evaluator,
        private readonly TrajectoryBuilderService $trajectoryBuilder,
        private readonly RunwayGeometryService $runways,
        private readonly AirspaceRoutingService $airspace,
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly EmergencyDiversionService $emergency,
    ) {}

    /**
     * Creates an interactive Pilot-to-ATC request covering ALL 13 AtcRequestTypeEnum types.
     * - Resolves target station/airport (MatchAirport hub, DiversionAirport, or En-route Center).
     * - Routes to human Tower Queue (with 15s MAYDAY / 20s normal timeout) OR swift offline AI Tower/ATC.
     * - Logs pilot radio call linked via atc_request_id and broadcasts AtcRequestCreated.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createRequest(
        Flight $flight,
        AtcRequestTypeEnum $type,
        array $payload = [],
        string $initiator = 'player_command',
    ): AtcRequest {
        $flight->loadMissing([
            'gameMatch',
            'airline',
            'airlineAirplane.airplane',
            'originAirport.airport',
            'originAirport.ownerAirline',
            'destinationAirport.airport',
            'destinationAirport.ownerAirline',
            'divertedToMatchAirport.airport',
            'divertedToMatchAirport.ownerAirline',
            'divertedToDiversionAirport',
        ]);

        if ($flight->status?->isTerminal()) {
            throw new RuntimeException('برای پروازی که به پایان رسیده نمی‌توان درخواست ATC ارسال کرد.');
        }

        $match = $flight->gameMatch;
        if (! $match || $match->status !== MatchStatusEnum::ACTIVE) {
            throw new RuntimeException('مسابقه در حال اجرا نیست و امکان ثبت فرمان یا درخواست ATC وجود ندارد.');
        }

        if ($match->is_paused) {
            throw new RuntimeException('مسابقه در حالت توقف (Pause) است؛ پس از ادامه بازی دستور ارسال کنید.');
        }

        $now = now();
        $live = $this->evaluateLiveState($flight, $now);
        $livePhase = strtoupper((string) ($live['phase'] ?? ''));
        $onGround = array_key_exists('on_ground', $live)
            ? (bool) $live['on_ground']
            : in_array($livePhase, self::GROUND_PHASES, true);
        $isAirborne = array_key_exists('is_airborne', $live)
            ? (bool) $live['is_airborne']
            : (! $onGround && ($flight->status?->isActiveAirborne() ?? false));
        $progress = (float) ($live['progress'] ?? 0.0);

        $isGroundClearance = in_array($type, [
            AtcRequestTypeEnum::PUSHBACK_CLEARANCE,
            AtcRequestTypeEnum::TAXI_CLEARANCE,
            AtcRequestTypeEnum::TAKEOFF_CLEARANCE,
        ], true);

        // Strict Live Phase Guards (Airborne vs Ground)
        if ($isGroundClearance) {
            if ($isAirborne || ! $onGround || ! in_array($flight->status, [FlightStatusEnum::SCHEDULED, FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
                throw new RuntimeException('مجوزهای زمینی (پوش‌بک، تاکسی و تیک‌آف) فقط قبل از بلندشدن هواپیما قابل ارسال هستند.');
            }
        } else {
            if ($onGround || in_array($livePhase, self::GROUND_PHASES, true) || ! ($flight->status?->isActiveAirborne() ?? false)) {
                throw new RuntimeException('این دستور فقط زمانی که هواپیما در آسمان است قابل اجراست؛ هواپیما هم‌اکنون روی زمین یا در گیت قرار دارد.');
            }
        }

        // Duplicate Pending Prevention
        $existingSame = AtcRequest::where('flight_id', $flight->id)
            ->where('request_type', $type)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->latest('id')
            ->first();

        if ($existingSame) {
            if ($initiator === 'player_command') {
                throw new RuntimeException("درخواست {$type->labelFa()} هم‌اکنون در صف انتظار برج مراقبت است؛ لطفاً منتظر پاسخ بمانید.");
            }

            return $existingSame;
        }

        // Real Cooldown Enforcement (stored in flights.atc_cooldowns_json)
        if (isset(self::COMMAND_COOLDOWN_SECONDS[$type->value])) {
            $remCooldown = $flight->cooldownRemainingSeconds($type->value, $now);
            if ($remCooldown > 0) {
                throw new RuntimeException("کول‌داون دستور {$type->labelFa()} فعال است؛ لطفاً {$remCooldown} ثانیه دیگر صبر کنید.");
            }
        }

        // Per-Command Semantic & Phase Guards (BEFORE creating request / logging pilot radio!)
        $payload = $this->validateAndNormalizeRequestPayload($flight, $type, $payload, $live, $livePhase, $progress, $now);

        // Emergencies supersede open non-emergency requests on this flight
        if ($type->isEmergency()) {
            AtcRequest::where('flight_id', $flight->id)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->whereNotIn('request_type', [AtcRequestTypeEnum::MAYDAY_DIVERSION, AtcRequestTypeEnum::PAN_PAN_DIVERSION])
                ->update([
                    'status' => AtcRequestStatusEnum::CANCELED,
                    'responded_at' => $now,
                ]);
        } else {
            $maxPending = (int) config('game.atc_requests.max_pending_per_flight', 2);
            $openCount = AtcRequest::where('flight_id', $flight->id)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->count();

            if ($openCount >= $maxPending) {
                throw new RuntimeException("حداکثر {$maxPending} درخواست ATC هم‌زمان برای یک پرواز مجاز است.");
            }
        }

        [$targetHub, $targetDiv, $stationName, $freq] = $this->resolveTargetStation($flight, $type, $payload);

        $owner = $targetHub?->ownerAirline;
        $isHumanTower = $owner !== null
            && ! $owner->is_ai
            && ($owner->id !== $flight->airline_id || $initiator === 'pilot_auto');

        $responderType = $isHumanTower
            ? 'player_tower'
            : ($owner !== null && $owner->is_ai ? 'ai_tower' : 'ai_atc');

        $timeoutSec = $type->defaultTimeoutSeconds();

        $enrichedPayload = array_merge($payload, [
            'flight_number' => $flight->flight_number,
            'target_iata' => $payload['target_iata'] ?? $targetDiv?->iata_code ?? $targetHub?->airport?->iata_code ?? null,
            'target_name_fa' => $payload['target_name_fa'] ?? $targetDiv?->city_fa ?? $targetHub?->airport?->city_fa ?? 'مرکز کنترل منطقه‌ای',
        ]);

        $request = AtcRequest::create([
            'game_match_id' => $match->id,
            'flight_id' => $flight->id,
            'airline_id' => $flight->airline_id,
            'target_match_airport_id' => $targetHub?->id,
            'target_diversion_airport_id' => $targetDiv?->id,
            'request_type' => $type,
            'priority' => $type->defaultPriority(),
            'status' => AtcRequestStatusEnum::PENDING,
            'initiator' => $initiator,
            'responder_type' => $responderType,
            'responder_airline_id' => $owner?->id,
            'payload_json' => $enrichedPayload,
            'requested_at' => $now,
            'expires_at' => $isHumanTower ? $now->copy()->addSeconds($timeoutSec) : $now->copy()->addSeconds(5),
        ]);

        // Log bilingual pilot transmission linked via atc_request_id
        [$pilotEn, $pilotFa, $sev] = $this->formatPilotRequestTransmission($flight, $type, $enrichedPayload, $stationName);
        $this->atc->emitAtcRequestPilotCall($request, $stationName, $freq, $pilotEn, $pilotFa, $sev);

        try {
            event(new AtcRequestCreated($request));
        } catch (\Throwable $e) {
            Log::debug("AtcRequestCreated broadcast skipped: {$e->getMessage()}");
        }

        // Non-human stations (AI Tower / Neutral ATC / Diversion / Center) resolve swiftly offline!
        if (! $isHumanTower) {
            return $this->resolveViaOfflineAtcOrAiTower($request);
        }

        return $request->fresh();
    }

    /**
     * Resolves an open AtcRequest with decision ('approve' | 'deny' | 'hold'), executes the real
     * aerodynamic/operational state change on the flight, logs Tower reply, and broadcasts AtcRequestResolved.
     *
     * @param  array<string, mixed>  $responsePayload
     */
    public function respondToRequest(
        AtcRequest $request,
        string $decision,
        array $responsePayload = [],
        ?Airline $responder = null,
        string $responderType = 'player_tower',
    ): AtcRequest {
        $normalizedDecision = match (strtolower(trim($decision))) {
            'approve', 'approved', 'clear', 'cleared' => 'approve',
            'hold', 'holding', 'wait' => 'hold',
            'deny', 'denied', 'reject', 'rejected' => 'deny',
            default => throw new RuntimeException('تصمیم برج مراقبت نامعتبر است (approve, deny یا hold).'),
        };

        $resolved = DB::transaction(function () use ($request, $normalizedDecision, $responsePayload, $responder, $responderType): AtcRequest {
            $locked = AtcRequest::where('id', $request->id)
                ->with([
                    'gameMatch',
                    'flight.airline',
                    'flight.airlineAirplane.airplane',
                    'flight.originAirport.airport',
                    'flight.destinationAirport.airport',
                    'targetMatchAirport.airport',
                    'targetMatchAirport.ownerAirline',
                    'targetDiversionAirport',
                ])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                throw new RuntimeException('این درخواست قبلاً پاسخ داده شده یا منقضی شده است.');
            }

            if (! $locked->gameMatch || $locked->gameMatch->status !== MatchStatusEnum::ACTIVE) {
                throw new RuntimeException('مسابقه فعال نیست و امکان پاسخ به درخواست ATC وجود ندارد.');
            }

            if ($locked->gameMatch->is_paused && $responderType === 'player_tower') {
                throw new RuntimeException('مسابقه در حالت توقف (Pause) است؛ ابتدا بازی را ادامه دهید.');
            }

            // Authority validation for human Player Tower
            if ($responderType === 'player_tower' && $responder !== null) {
                if (! $locked->targetMatchAirport || $locked->targetMatchAirport->owner_airline_id !== $responder->id) {
                    throw new RuntimeException('شما مالک برج مراقبت این فرودگاه نیستید و مجاز به پاسخگویی به این درخواست نیستید.');
                }
            }

            $flight = $locked->flight;
            $execResult = $this->executeRequestDecision($locked, $flight, $normalizedDecision, $responsePayload, $responder);
            $effectiveDecision = (string) ($execResult['effective_decision'] ?? $normalizedDecision);

            // Persist real per-command cooldown onto flight.atc_cooldowns_json
            $this->recordCommandCooldown($flight->fresh(), $locked, now());

            $finalStatus = match ($effectiveDecision) {
                'approve' => $responderType === 'ai_fallback' ? AtcRequestStatusEnum::AUTO_RESOLVED : AtcRequestStatusEnum::APPROVED,
                'hold' => AtcRequestStatusEnum::HOLDING,
                default => AtcRequestStatusEnum::DENIED,
            };

            $mergedResponse = array_merge($responsePayload, $execResult, [
                'decision' => $effectiveDecision,
                'responder_type' => $responderType,
            ]);

            $locked->update([
                'status' => $finalStatus,
                'responder_type' => $responderType,
                'responder_airline_id' => $responder?->id ?? $locked->responder_airline_id,
                'response_json' => $mergedResponse,
                'responded_at' => now(),
            ]);

            [$stationName, $freq, $speaker] = $this->stationMetaForRequest($locked);
            [$replyEn, $replyFa, $sev] = $this->formatTowerReplyTransmission($locked, $flight, $effectiveDecision, $mergedResponse);
            $this->atc->emitAtcRequestTowerResponse($locked, $speaker, $stationName, $freq, $replyEn, $replyFa, $sev);

            if ($locked->isEmergency() || $effectiveDecision === 'deny' || $locked->request_type === AtcRequestTypeEnum::PRIORITY_APPROACH) {
                MatchEvent::create([
                    'game_match_id' => $locked->game_match_id,
                    'airline_id' => $flight->airline_id,
                    'flight_id' => $flight->id,
                    'match_airport_id' => $locked->target_match_airport_id,
                    'type' => MatchEventTypeEnum::ATC_REQUEST,
                    'severity' => $effectiveDecision === 'deny' ? 'warning' : 'info',
                    'title_fa' => "پاسخ برج مراقبت به {$flight->flight_number}: {$locked->request_type->labelFa()} ({$finalStatus->labelFa()})",
                    'description_fa' => $replyFa,
                ]);
            }

            return $locked->fresh();
        });

        try {
            event(new AtcRequestResolved($resolved, (string) ($resolved->response_json['decision'] ?? $normalizedDecision)));
        } catch (\Throwable $e) {
            Log::debug("AtcRequestResolved broadcast skipped: {$e->getMessage()}");
        }

        // Trigger emergency denial fallback AFTER committing the denial record so 2nd-alternate request runs cleanly
        if ($resolved->isEmergency() && $resolved->status === AtcRequestStatusEnum::DENIED) {
            $denier = $responder ?? $resolved->targetMatchAirport?->ownerAirline;
            $this->emergency->handleDeniedEmergencyDiversion($resolved->flight->fresh(), $resolved, $denier);
        }

        return $resolved;
    }

    /**
     * Per-tick processor:
     * (a) Auto-resolves expired human-Tower requests via safe offline AI fallback so gameplay NEVER stalls.
     * (b) Releases HOLDING flights whose holding_until has elapsed.
     * (c) Generates smart autonomous pilot requests (Weather Deviation, Priority Approach, Step-Climb FL).
     */
    public function processPendingAndAutoPilotRequests(GameMatch $match): void
    {
        if ($match->status !== MatchStatusEnum::ACTIVE || $match->is_paused) {
            return;
        }

        $now = now();

        // (a) Auto-resolve expired pending requests
        $expired = AtcRequest::where('game_match_id', $match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->with(['flight.airlineAirplane.airplane', 'targetMatchAirport.airport', 'targetDiversionAirport'])
            ->get();

        foreach ($expired as $req) {
            if (! $req->flight || $req->flight->status?->isTerminal()) {
                $req->update([
                    'status' => AtcRequestStatusEnum::EXPIRED,
                    'responded_at' => $now,
                ]);

                continue;
            }

            $fallback = $this->decideOfflineFallbackDecision($req);
            try {
                $this->respondToRequest(
                    $req,
                    (string) $fallback['decision'],
                    array_merge($fallback['payload'] ?? [], [
                        'auto_fallback' => true,
                        'reason_en' => $fallback['reason_en'] ?? 'Auto-ATC backup cleared due to Tower timeout.',
                        'reason_fa' => $fallback['reason_fa'] ?? 'پاسخ خودکار پشتیبان ATC به دلیل اتمام تایمر برج.',
                    ]),
                    null,
                    'ai_fallback'
                );
            } catch (\Throwable $e) {
                Log::warning("ATC fallback auto-resolve skipped for request {$req->id}: {$e->getMessage()}");
            }
        }

        // (b) Release HOLDING flights once holding timer ends
        $dueRelease = $match->flights()
            ->with(['airlineAirplane.airplane', 'destinationAirport.airport'])
            ->where('status', FlightStatusEnum::HOLDING)
            ->whereNotNull('holding_until')
            ->where('holding_until', '<=', $now)
            ->get();

        foreach ($dueRelease as $heldFlight) {
            $hasOpenRelease = AtcRequest::where('flight_id', $heldFlight->id)
                ->where('request_type', AtcRequestTypeEnum::HOLDING_RELEASE)
                ->where('status', AtcRequestStatusEnum::PENDING)
                ->exists();
            if (! $hasOpenRelease) {
                try {
                    $this->createRequest($heldFlight, AtcRequestTypeEnum::HOLDING_RELEASE, [
                        'reason_fa' => 'پایان زمان مدار انتظار و درخواست ادامه تقرب به باند',
                    ], 'pilot_auto');
                } catch (\Throwable) {
                    $this->releaseFlightFromHolding($heldFlight);
                }
            }
        }

        // (c) Smart autonomous pilot requests for FLYING flights (storm deviation, congestion priority, cruise step-climb)
        $airborne = $match->flights()
            ->with(['airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport'])
            ->where('status', FlightStatusEnum::FLYING)
            ->get();

        if ($airborne->isEmpty()) {
            return;
        }

        $airborneIds = $airborne->pluck('id')->all();

        $openReqFlightIds = AtcRequest::where('game_match_id', $match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->pluck('flight_id')
            ->flip()
            ->all();

        // Preload existing auto-request history for airborne flights in 1 single query (avoids 3*N EXISTS queries/tick!)
        $existingAutoReqs = AtcRequest::whereIn('flight_id', $airborneIds)
            ->whereIn('request_type', [
                AtcRequestTypeEnum::WEATHER_DEVIATION,
                AtcRequestTypeEnum::PRIORITY_APPROACH,
                AtcRequestTypeEnum::STEP_CLIMB_FL,
            ])
            ->get(['flight_id', 'request_type', 'requested_at']);

        $recentWxCutoff = $now->copy()->subMinutes(5);
        $recentWxDevFlightIds = [];
        $prioFlightIds = [];
        $stepClimbFlightIds = [];

        foreach ($existingAutoReqs as $ar) {
            $fid = (int) $ar->flight_id;
            if ($ar->request_type === AtcRequestTypeEnum::WEATHER_DEVIATION) {
                if ($ar->requested_at && $ar->requested_at->gte($recentWxCutoff)) {
                    $recentWxDevFlightIds[$fid] = true;
                }
            } elseif ($ar->request_type === AtcRequestTypeEnum::PRIORITY_APPROACH) {
                $prioFlightIds[$fid] = true;
            } elseif ($ar->request_type === AtcRequestTypeEnum::STEP_CLIMB_FL) {
                $stepClimbFlightIds[$fid] = true;
            }
        }

        $autoBudget = 4; // Cap per tick so radio stays natural and DB load stays minimal
        foreach ($airborne as $flight) {
            if ($autoBudget <= 0) {
                break;
            }
            if (isset($openReqFlightIds[$flight->id]) || $flight->hasActiveEmergency()) {
                continue;
            }

            $live = $this->evaluateLiveState($flight, $now);
            $livePhase = strtoupper((string) ($live['phase'] ?? ''));
            $onGround = array_key_exists('on_ground', $live)
                ? (bool) $live['on_ground']
                : in_array($livePhase, self::GROUND_PHASES, true);
            $progress = (float) ($live['progress'] ?? 0.0);
            if ($onGround || $progress < 0.12 || $progress > 0.90) {
                continue;
            }

            // 1. Storm cell intersection -> Autonomous WEATHER_DEVIATION
            $remWaypoints = $this->resolveRemainingWaypoints($flight, $live);

            $storm = $this->safeStormIntersection($match, $remWaypoints);
            if ($storm !== null && ! isset($recentWxDevFlightIds[$flight->id])) {
                $stormId = (string) ($storm['id'] ?? 'storm');
                try {
                    $this->createRequest($flight, AtcRequestTypeEnum::WEATHER_DEVIATION, [
                        'storm' => $storm,
                        'storm_id' => $stormId,
                        'reason_fa' => 'تلاقی مسیر با سلول طوفان همرفتی — درخواست انحراف ایمن',
                    ], 'pilot_auto');
                    $recentWxDevFlightIds[$flight->id] = true;
                    $autoBudget--;

                    continue;
                } catch (\Throwable) {
                }
            }

            // 2. Destination congestion near approach -> PRIORITY_APPROACH
            if ($progress >= 0.72 && $progress <= 0.86 && ! $flight->hasPriorityApproach() && ! isset($prioFlightIds[$flight->id])) {
                $dest = $flight->destinationAirport;
                $inboundCount = $airborne->where('destination_match_airport_id', $dest->id)->count();
                if ($inboundCount >= max(2, (int) $dest->max_slots)) {
                    try {
                        $this->createRequest($flight, AtcRequestTypeEnum::PRIORITY_APPROACH, [
                            'reason_fa' => 'ترافیک سنگین تقرب مقصد — درخواست اولویت فرود',
                        ], 'pilot_auto');
                        $prioFlightIds[$flight->id] = true;
                        $autoBudget--;

                        continue;
                    } catch (\Throwable) {
                    }
                }
            }

            // 3. Long-haul mid-cruise fuel-saving STEP_CLIMB_FL (+2000 ft RVSM)
            $plane = $flight->airlineAirplane?->airplane;
            $curAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: 34000);
            $maxAlt = $plane ? min(60000, (int) $plane->cruise_altitude_ft) : 41000;
            if (
                $plane
                && ! isset($stepClimbFlightIds[$flight->id])
                && $flight->distance_km >= 2400
                && $progress >= 0.36
                && $progress <= 0.56
                && ($curAlt + 2000) <= $maxAlt
                && random_int(1, 100) <= 6
            ) {
                $targetAlt = $curAlt + 2000;
                try {
                    $this->createRequest($flight, AtcRequestTypeEnum::STEP_CLIMB_FL, [
                        'target_alt_ft' => $targetAlt,
                        'target_fl' => (int) round($targetAlt / 100),
                        'reason_fa' => 'کاهش وزن سوخت — درخواست صعود پله‌ای (Step-Climb) برای کاهش مصرف سوخت',
                    ], 'pilot_auto');
                    $stepClimbFlightIds[$flight->id] = true;
                    $autoBudget--;
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * Places an approaching flight into a racetrack HOLDING pattern when destination slots are temporarily
     * saturated (Holding-First safety policy), incrementing its slot_hold_count and recording a clean event.
     */
    public function enterSlotSaturationHolding(Flight $flight, ?int $holdGameMinutes = null): Flight
    {
        $flight->loadMissing(['gameMatch', 'destinationAirport.airport']);
        $holdMins = $holdGameMinutes ?? (int) config('game.atc_requests.holding_pattern_game_minutes', 8);

        $this->placeFlightInHolding($flight, $holdMins);

        $fresh = $flight->fresh();
        $cooldowns = is_array($fresh->atc_cooldowns_json) ? $fresh->atc_cooldowns_json : [];
        $cooldowns['slot_hold_count'] = ((int) ($cooldowns['slot_hold_count'] ?? 0)) + 1;
        $fresh->update(['atc_cooldowns_json' => $cooldowns]);

        $destAp = $fresh->destinationAirport?->airport;
        $destIata = (string) ($destAp?->iata_code ?? '');
        $destCity = (string) ($destAp?->city_fa ?? $destIata);

        MatchEvent::create([
            'game_match_id' => $fresh->game_match_id,
            'airline_id' => $fresh->airline_id,
            'flight_id' => $fresh->id,
            'match_airport_id' => $fresh->destination_match_airport_id,
            'type' => MatchEventTypeEnum::ATC_REQUEST,
            'severity' => 'warning',
            'title_fa' => "ورود پرواز {$fresh->flight_number} به مدار انتظار ({$destIata})",
            'description_fa' => "ظرفیت اسلات فرودگاه {$destCity} ({$destIata}) موقتاً تکمیل است؛ پرواز {$fresh->flight_number} پیش از تصمیم انحراف وارد مدار انتظار {$holdMins} دقیقه‌ای (Holding) شد.",
        ]);

        return $fresh->fresh();
    }

    /**
     * Serializes an AtcRequest into a clean API / Livewire array.
     *
     * @return array<string, mixed>
     */
    public function serializeRequest(AtcRequest $request): array
    {
        $request->loadMissing(['flight', 'airline', 'targetMatchAirport.airport', 'targetDiversionAirport']);

        return [
            'id' => (int) $request->id,
            'flight_id' => (int) $request->flight_id,
            'flight_number' => (string) ($request->flight?->flight_number ?? ''),
            'airline_id' => (int) $request->airline_id,
            'airline_name' => (string) ($request->airline?->name ?? ''),
            'request_type' => $request->request_type->value,
            'request_type_fa' => $request->request_type->labelFa(),
            'category' => $request->request_type->category(),
            'priority' => (int) $request->priority,
            'status' => $request->status->value,
            'status_fa' => $request->status->labelFa(),
            'initiator' => (string) $request->initiator,
            'responder_type' => $request->responder_type,
            'responder_airline_id' => $request->responder_airline_id ? (int) $request->responder_airline_id : null,
            'target_match_airport_id' => $request->target_match_airport_id ? (int) $request->target_match_airport_id : null,
            'target_diversion_airport_id' => $request->target_diversion_airport_id ? (int) $request->target_diversion_airport_id : null,
            'target_iata' => $request->targetDiversionAirport?->iata_code ?? $request->targetMatchAirport?->airport?->iata_code,
            'is_emergency' => $request->isEmergency(),
            'remaining_seconds' => $request->remainingSeconds(),
            'expires_at' => $request->expires_at?->toIso8601String(),
            'requested_at' => $request->requested_at?->toIso8601String(),
            'responded_at' => $request->responded_at?->toIso8601String(),
            'payload' => $request->payload_json ?? [],
            'response' => $request->response_json ?? [],
        ];
    }

    /**
     * Executes the actual flight physics/state change corresponding to the AtcRequest decision.
     *
     * @param  array<string, mixed>  $responsePayload
     * @return array<string, mixed>
     */
    private function executeRequestDecision(
        AtcRequest $request,
        Flight $flight,
        string $decision,
        array $responsePayload,
        ?Airline $responder,
    ): array {
        $payload = is_array($request->payload_json) ? $request->payload_json : [];
        $type = $request->request_type;

        return match ($type) {
            AtcRequestTypeEnum::STEP_CLIMB_FL => $this->applyStepClimb($flight, $decision, $payload),
            AtcRequestTypeEnum::DIRECT_TO => $this->applyDirectTo($flight, $decision, $payload),
            AtcRequestTypeEnum::SPEED_CHANGE => $this->applySpeedChange($flight, $decision, $payload),
            AtcRequestTypeEnum::WEATHER_DEVIATION => $this->applyWeatherDeviation($flight, $decision, $payload),
            AtcRequestTypeEnum::HOLDING_RELEASE => $this->applyHoldingRelease($flight, $decision),
            AtcRequestTypeEnum::PRIORITY_APPROACH => $this->applyPriorityApproach($flight, $decision),
            AtcRequestTypeEnum::PUSHBACK_CLEARANCE,
            AtcRequestTypeEnum::TAXI_CLEARANCE,
            AtcRequestTypeEnum::TAKEOFF_CLEARANCE => $this->applyGroundDepartureClearance($flight, $type, $decision),
            AtcRequestTypeEnum::LANDING_CLEARANCE => $this->applyLandingClearance($flight, $decision),
            AtcRequestTypeEnum::GO_AROUND => $this->applyGoAround($flight, $decision),
            AtcRequestTypeEnum::PAN_PAN_DIVERSION,
            AtcRequestTypeEnum::MAYDAY_DIVERSION => $this->applyEmergencyDiversionDecision($flight, $request, $decision, $payload, $responsePayload),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applyStepClimb(Flight $flight, string $decision, array $payload): array
    {
        if ($decision !== 'approve') {
            return ['effective_decision' => $decision, 'reason_fa' => 'تغییر ارتفاع به دلیل ترافیک RVSM تأیید نشد؛ ارتفاع فعلی حفظ شود.'];
        }

        $plane = $flight->airlineAirplane?->airplane;
        $maxAlt = min(60000, max(10000, (int) ($plane?->cruise_altitude_ft ?? 41000)));
        $minAlt = ($plane && (int) $plane->cruise_altitude_ft <= 16000) ? 5000 : 9000;
        $curAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: 34000);
        $curAlt = max($minAlt, min($maxAlt, (int) (round($curAlt / 1000) * 1000)));

        $requestedAlt = isset($payload['target_alt_ft'])
            ? (int) $payload['target_alt_ft']
            : (isset($payload['target_fl']) ? ((int) $payload['target_fl']) * 100 : ($curAlt + 2000));

        $targetAlt = max($minAlt, min($maxAlt, (int) (round($requestedAlt / 1000) * 1000)));

        if ($targetAlt === $curAlt) {
            return [
                'effective_decision' => 'deny',
                'reason_en' => 'Already at requested/limit flight level.',
                'reason_fa' => 'هواپیما هم‌اکنون در همین ارتفاع یا سقف/کف مجاز پروازی قرار دارد.',
            ];
        }

        // RVSM 1000ft vertical separation safety check against nearby airborne traffic!
        if (! $this->isRvsmAltitudeClear($flight, $targetAlt)) {
            $altOption = ($targetAlt + 2000 <= $maxAlt && ($targetAlt + 2000) !== $curAlt && $this->isRvsmAltitudeClear($flight, $targetAlt + 2000))
                ? $targetAlt + 2000
                : (($targetAlt - 2000 >= $minAlt && ($targetAlt - 2000) !== $curAlt && $this->isRvsmAltitudeClear($flight, $targetAlt - 2000)) ? $targetAlt - 2000 : null);

            if ($altOption === null) {
                return [
                    'effective_decision' => 'deny',
                    'reason_en' => 'Unable FL change due to RVSM 1000ft conflicting traffic.',
                    'reason_fa' => 'تغییر ارتفاع به دلیل تداخل ترافیک RVSM (تفکیک ۱۰۰۰ فوتی) رد شد.',
                ];
            }
            $targetAlt = $altOption;
        }

        // Higher optimal FL reduces fuel burn gently (-2.5% per 2000ft up to -8%); lower FL burns slightly more
        $altDeltaFt = $targetAlt - $curAlt;
        $baseBurn = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: ($plane?->fuel_burn_kg_per_km ?? 3.0)));
        $burnFactor = max(0.92, min(1.08, 1.0 - (($altDeltaFt / 2000.0) * 0.025)));
        $newBurn = round($baseBurn * $burnFactor, 3);
        $now = now();

        $updates = [
            'cleared_cruise_alt_ft' => $targetAlt,
            'assigned_cruise_alt_ft' => $targetAlt,
            'fuel_burn_rate_kg_per_km' => $newBurn,
            'live_vs_fpm' => $altDeltaFt > 0 ? 1500 : -1500,
        ];

        $stepResult = null;
        try {
            if (method_exists($this->trajectoryBuilder, 'applyStepClimbToTrajectory')) {
                $stepResult = $this->trajectoryBuilder->applyStepClimbToTrajectory(
                    $flight,
                    $targetAlt,
                    $now,
                    max(0.0167, (float) $flight->gameMatch->effectiveTimeScale())
                );
            }
        } catch (\Throwable $e) {
            Log::warning("applyStepClimbToTrajectory fallback for flight {$flight->id}: {$e->getMessage()}");
            $stepResult = null;
        }

        $updatedTraj = is_array($stepResult['trajectory'] ?? null)
            ? $stepResult['trajectory']
            : (is_array($stepResult) ? $stepResult : null);
        $stepTimestamps = is_array($stepResult['timestamps'] ?? null) ? $stepResult['timestamps'] : [];

        if (is_array($updatedTraj) && ! empty($updatedTraj['segments'])) {
            $tz = config('app.timezone');
            $updates['trajectory_json'] = $updatedTraj;
            $updates['route_version'] = isset($stepResult['route_version'])
                ? (int) $stepResult['route_version']
                : (isset($updatedTraj['route_version']) ? (int) $updatedTraj['route_version'] : (((int) $flight->route_version) + 1));

            if (isset($stepTimestamps['touchdown_at'])) {
                $updates['touchdown_at'] = $stepTimestamps['touchdown_at'];
            } elseif (isset($updatedTraj['touchdown_ms'])) {
                $updates['touchdown_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['touchdown_ms'], $tz);
            }

            if (isset($stepTimestamps['arrived_gate_at'])) {
                $updates['arrived_gate_at'] = $stepTimestamps['arrived_gate_at'];
            } elseif (isset($updatedTraj['arrived_gate_ms'])) {
                $updates['arrived_gate_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['arrived_gate_ms'], $tz);
            }

            if (isset($stepTimestamps['landed_at'])) {
                $updates['landed_at'] = $stepTimestamps['landed_at'];
            } elseif (isset($updatedTraj['end_ms'])) {
                $updates['landed_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['end_ms'], $tz);
            }
        }

        $flight->update($updates);
        GameTickEngine::invalidateFlightEvalCache($flight->id);

        $fl = (int) round($targetAlt / 100);
        $verbEn = $altDeltaFt > 0 ? 'climb' : 'descend';
        $verbFa = $altDeltaFt > 0 ? 'صعود' : 'نزول';

        return [
            'effective_decision' => 'approve',
            'cleared_alt_ft' => $targetAlt,
            'cleared_fl' => $fl,
            'new_fuel_burn_rate' => $newBurn,
            'reason_en' => "Cleared to {$verbEn} and maintain FL{$fl} (RVSM clear).",
            'reason_fa' => "مجوز {$verbFa} به ارتفاع FL{$fl} با تفکیک ایمن RVSM صادر و اعمال شد.",
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applyDirectTo(Flight $flight, string $decision, array $payload): array
    {
        if ($decision !== 'approve') {
            return ['effective_decision' => $decision, 'reason_fa' => 'درخواست مسیر مستقیم (Direct-To) تأیید نشد؛ مسیر فعلی ادامه یابد.'];
        }

        $match = $flight->gameMatch;
        $live = $this->evaluateLiveState($flight);
        [$targetHub, $targetDiv, $destLat, $destLng, $destIata, $destCityFa] = $this->resolveActiveFlightTarget($flight);

        $startPt = [(float) $live['lng'], (float) $live['lat']];
        $endPt = [$destLng, $destLat];
        $zones = $this->airspace->activeNoFlyZonesForAirline($match, $flight->airline);

        if (! empty($zones) && ! $this->airspace->segmentIsStrictlyClear($startPt, $endPt, $zones)) {
            return [
                'effective_decision' => 'deny',
                'reason_en' => 'Unable Direct-To: route crosses restricted/NOTAM airspace.',
                'reason_fa' => 'مسیر مستقیم به دلیل برخورد با حریم هوایی بسته یا تحریمی رد شد.',
            ];
        }

        $directWaypoints = [
            [round($startPt[0], 5), round($startPt[1], 5)],
            [round($endPt[0], 5), round($endPt[1], 5)],
        ];

        $this->rebuildFlightLegSmoothly($flight, $live, $directWaypoints, 'direct_to', $targetHub, $targetDiv);

        return [
            'effective_decision' => 'approve',
            'direct_to_iata' => $destIata,
            'reason_en' => "Cleared Direct-To {$destIata}.",
            'reason_fa' => "مسیر مستقیم (Direct-To) به مقصد {$destCityFa} ({$destIata}) تأیید و روی رادار اعمال شد.",
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applySpeedChange(Flight $flight, string $decision, array $payload): array
    {
        if ($decision !== 'approve') {
            return ['effective_decision' => $decision, 'reason_fa' => 'تغییر سرعت کروز به دلیل فاصله‌گذاری ترافیک رد شد.'];
        }

        $mode = match (strtolower(trim((string) ($payload['speed_mode'] ?? $payload['mode'] ?? 'normal')))) {
            'high_speed', 'fast', 'max' => 'high_speed',
            'econ', 'economy' => 'econ',
            default => 'normal',
        };

        [$speedFactor, $fuelFactor, $labelFa] = match ($mode) {
            'high_speed' => [1.06, 1.14, 'سرعت بالا (High-Speed +۶٪ سرعت / +۱۴٪ مصرف سوخت)'],
            'normal' => [1.00, 1.00, 'سرعت استاندارد کروز (Normal)'],
            default => [0.93, 0.91, 'سرعت اقتصادی (ECON -۷٪ سرعت / -۹٪ مصرف سوخت)'],
        };

        $plane = $flight->airlineAirplane?->airplane;
        $baseBurn = max(0.15, (float) ($plane?->fuel_burn_kg_per_km ?? $flight->fuel_burn_rate_kg_per_km ?: 3.0));
        $newBurn = round($baseBurn * $fuelFactor, 3);
        $now = now();

        $updates = [
            'speed_mode' => $mode,
            'fuel_burn_rate_kg_per_km' => $newBurn,
            'live_mach' => round(min(2.04, max(0.30, (float) ($plane?->cruise_mach ?? 0.785) * $speedFactor)), 3),
        ];

        // Update real segment v_start_kts / v_end_kts at the SAME match time_scale (zero warp-speed compounding!)
        $speedResult = null;
        try {
            if (method_exists($this->trajectoryBuilder, 'applySpeedModeToTrajectory')) {
                $speedResult = $this->trajectoryBuilder->applySpeedModeToTrajectory(
                    $flight,
                    $mode,
                    $now,
                    max(0.0167, (float) $flight->gameMatch->effectiveTimeScale())
                );
            }
        } catch (\Throwable $e) {
            Log::warning("applySpeedModeToTrajectory fallback for flight {$flight->id}: {$e->getMessage()}");
            $speedResult = null;
        }

        $updatedTraj = is_array($speedResult['trajectory'] ?? null)
            ? $speedResult['trajectory']
            : (is_array($speedResult) ? $speedResult : null);
        $speedTimestamps = is_array($speedResult['timestamps'] ?? null) ? $speedResult['timestamps'] : [];

        if (is_array($updatedTraj) && ! empty($updatedTraj['segments'])) {
            $tz = config('app.timezone');
            $updates['trajectory_json'] = $updatedTraj;
            $updates['route_version'] = isset($speedResult['route_version'])
                ? (int) $speedResult['route_version']
                : (isset($updatedTraj['route_version']) ? (int) $updatedTraj['route_version'] : (((int) $flight->route_version) + 1));

            if (isset($speedTimestamps['touchdown_at'])) {
                $updates['touchdown_at'] = $speedTimestamps['touchdown_at'];
            } elseif (isset($updatedTraj['touchdown_ms'])) {
                $updates['touchdown_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['touchdown_ms'], $tz);
            }

            if (isset($speedTimestamps['arrived_gate_at'])) {
                $updates['arrived_gate_at'] = $speedTimestamps['arrived_gate_at'];
            } elseif (isset($updatedTraj['arrived_gate_ms'])) {
                $updates['arrived_gate_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['arrived_gate_ms'], $tz);
            }

            if (isset($speedTimestamps['landed_at'])) {
                $updates['landed_at'] = $speedTimestamps['landed_at'];
            } elseif (isset($updatedTraj['end_ms'])) {
                $updates['landed_at'] = Carbon::createFromTimestampMs((int) $updatedTraj['end_ms'], $tz);
            }

            $postEval = TrajectoryEvaluator::evaluateTrajectory($updatedTraj, (int) $now->getTimestampMs(), (int) ($flight->tcas_altitude_offset_ft ?? 0));
            $updates['live_gs_kts'] = isset($speedResult['effective_gs_kts']) && (int) $speedResult['effective_gs_kts'] > 0
                ? (int) $speedResult['effective_gs_kts']
                : max(0, (int) ($postEval['gs_kts'] ?? 0));
            if (isset($speedResult['effective_mach']) && (float) $speedResult['effective_mach'] > 0.0) {
                $updates['live_mach'] = round(max(0.0, min(9.999, (float) $speedResult['effective_mach'])), 3);
            } elseif (($postEval['mach'] ?? 0.0) > 0) {
                $updates['live_mach'] = round(max(0.0, min(9.999, (float) $postEval['mach'])), 3);
            }
        } else {
            $baseKts = max(120.0, ((float) ($plane?->speed_kmh ?? 820)) * self::KM_TO_NM);
            $updates['live_gs_kts'] = max(90, (int) round(($baseKts * $speedFactor) + (float) $flight->wind_component_kts));
        }

        $flight->update($updates);
        GameTickEngine::invalidateFlightEvalCache($flight->id);

        return [
            'effective_decision' => 'approve',
            'speed_mode' => $mode,
            'speed_factor' => $speedFactor,
            'new_fuel_burn_rate' => $newBurn,
            'reason_en' => "Speed mode set to {$mode}.",
            'reason_fa' => "تغییر سرعت به حالت {$labelFa} تأیید و اعمال شد.",
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applyWeatherDeviation(Flight $flight, string $decision, array $payload): array
    {
        if ($decision !== 'approve') {
            return ['effective_decision' => $decision, 'reason_fa' => 'درخواست انحراف از طوفان رد شد؛ پرواز با احتیاط در مسیر فعلی ادامه می‌دهد.'];
        }

        $match = $flight->gameMatch;
        $live = $this->evaluateLiveState($flight);
        $remWaypoints = $this->resolveRemainingWaypoints($flight, $live);
        [$targetHub, $targetDiv, $destLat, $destLng] = $this->resolveActiveFlightTarget($flight);

        $storm = is_array($payload['storm'] ?? null)
            ? $payload['storm']
            : $this->safeStormIntersection($match, $remWaypoints);

        if (! $storm) {
            return [
                'effective_decision' => 'deny',
                'reason_en' => 'No convective storm cell intersects remaining route ahead.',
                'reason_fa' => 'سلول طوفانی در مسیر پیش‌رو وجود ندارد.',
            ];
        }

        $zones = $this->airspace->activeNoFlyZonesForAirline($match, $flight->airline);
        $devWaypoints = null;

        try {
            if (method_exists($this->airspace, 'planWeatherDeviationWaypoints')) {
                $devWaypoints = $this->airspace->planWeatherDeviationWaypoints(
                    ['lat' => (float) $live['lat'], 'lng' => (float) $live['lng']],
                    $remWaypoints,
                    $storm,
                    $zones
                );
            }
        } catch (\Throwable) {
            $devWaypoints = null;
        }

        if (! is_array($devWaypoints) || count($devWaypoints) < 2) {
            $devWaypoints = $this->computeGeometricStormBypass($live, $destLat, $destLng, $storm);
        }

        $this->rebuildFlightLegSmoothly($flight, $live, $devWaypoints, 'weather_deviation', $targetHub, $targetDiv);

        return [
            'effective_decision' => 'approve',
            'storm_id' => $storm['id'] ?? null,
            'reason_en' => 'Weather deviation around convective storm cell approved.',
            'reason_fa' => 'انحراف جانبی ایمن از سلول طوفان تأیید و مسیر جدید اعمال شد.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyHoldingRelease(Flight $flight, string $decision): array
    {
        if ($decision === 'approve') {
            $this->releaseFlightFromHolding($flight);

            return [
                'effective_decision' => 'approve',
                'reason_en' => 'Cleared to leave holding pattern, proceed inbound ILS.',
                'reason_fa' => 'مجوز خروج از مدار انتظار صادر شد؛ ادامه تقرب به باند مقصد.',
            ];
        }

        $this->placeFlightInHolding($flight);

        return [
            'effective_decision' => 'hold',
            'reason_en' => 'Continue holding pattern, expect further clearance shortly.',
            'reason_fa' => 'مدار انتظار تمدید شد؛ تا تخلیه ترافیک باند در مدار بمانید.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyPriorityApproach(Flight $flight, string $decision): array
    {
        if ($decision === 'approve') {
            if ($flight->status === FlightStatusEnum::HOLDING) {
                $this->releaseFlightFromHolding($flight);
                $flight->refresh();
            }

            $now = now();
            $match = $flight->gameMatch;
            $live = $this->evaluateLiveState($flight, $now);
            [$targetHub, $targetDiv, $destLat, $destLng, $destIata] = $this->resolveActiveFlightTarget($flight);

            if ($targetDiv) {
                $destMetar = $this->safeDiversionMetar($match, $targetDiv);
                $destRunway = $this->safeDiversionRunwaySpec($targetDiv);
            } else {
                $destMetar = $this->safeHubMetar($match, $destIata);
                $destRunway = $this->safeSelectHubRunway($destIata, $destMetar);
            }

            $windKts = $this->safeRouteWind(
                $match,
                (float) $live['lat'],
                (float) $live['lng'],
                $destLat,
                $destLng,
                (int) ($flight->cleared_cruise_alt_ft ?: 24000)
            );

            $updates = [
                'has_priority_approach' => true,
            ];

            $prioResult = null;
            try {
                if (method_exists($this->trajectoryBuilder, 'applyPriorityApproachToTrajectory')) {
                    $prioResult = $this->trajectoryBuilder->applyPriorityApproachToTrajectory(
                        $flight,
                        $live,
                        $destRunway,
                        $destMetar,
                        $windKts,
                        $now,
                        max(0.0167, (float) $match->effectiveTimeScale())
                    );
                }
            } catch (\Throwable $e) {
                Log::warning("applyPriorityApproachToTrajectory fallback for flight {$flight->id}: {$e->getMessage()}");
                $prioResult = null;
            }

            $prioTraj = is_array($prioResult['trajectory'] ?? null)
                ? $prioResult['trajectory']
                : (is_array($prioResult) ? $prioResult : null);
            $prioTimestamps = is_array($prioResult['timestamps'] ?? null) ? $prioResult['timestamps'] : [];

            if (is_array($prioTraj) && ! empty($prioTraj['segments'])) {
                $tz = config('app.timezone');
                $updates['trajectory_json'] = $prioTraj;
                if (is_array($prioTraj['flown_history'] ?? null)) {
                    $updates['flown_history_json'] = $prioTraj['flown_history'];
                }
                $updates['route_version'] = isset($prioResult['route_version'])
                    ? (int) $prioResult['route_version']
                    : (isset($prioTraj['route_version']) ? (int) $prioTraj['route_version'] : (((int) $flight->route_version) + 1));

                if (isset($prioTimestamps['touchdown_at'])) {
                    $updates['touchdown_at'] = $prioTimestamps['touchdown_at'];
                } elseif (isset($prioTraj['touchdown_ms'])) {
                    $updates['touchdown_at'] = Carbon::createFromTimestampMs((int) $prioTraj['touchdown_ms'], $tz);
                }

                if (isset($prioTimestamps['arrived_gate_at'])) {
                    $updates['arrived_gate_at'] = $prioTimestamps['arrived_gate_at'];
                } elseif (isset($prioTraj['arrived_gate_ms'])) {
                    $updates['arrived_gate_at'] = Carbon::createFromTimestampMs((int) $prioTraj['arrived_gate_ms'], $tz);
                }

                if (isset($prioTimestamps['landed_at'])) {
                    $updates['landed_at'] = $prioTimestamps['landed_at'];
                } elseif (isset($prioTraj['end_ms'])) {
                    $updates['landed_at'] = Carbon::createFromTimestampMs((int) $prioTraj['end_ms'], $tz);
                }
            }

            $flight->update($updates);
            GameTickEngine::invalidateFlightEvalCache($flight->id);

            return [
                'effective_decision' => 'approve',
                'priority_granted' => true,
                'reason_en' => 'Priority approach approved — number one for landing, direct final sequencing.',
                'reason_fa' => 'اولویت تقرب و فرود تأیید شد — پرواز شماره ۱ در صف باند هستید (معاف از بازگشت اشباع اسلات).',
            ];
        }

        if ($decision === 'hold') {
            $this->placeFlightInHolding($flight);

            return [
                'effective_decision' => 'hold',
                'reason_en' => 'Traffic saturated — enter holding pattern as published.',
                'reason_fa' => 'ترافیک باند سنگین است — ورود به مدار انتظار (Holding).',
            ];
        }

        return [
            'effective_decision' => 'deny',
            'reason_en' => 'Unable priority approach — maintain normal arrival sequence.',
            'reason_fa' => 'اولویت فرود رد شد؛ ترتیب عادی تقرب را حفظ کنید.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyGroundDepartureClearance(Flight $flight, AtcRequestTypeEnum $type, string $decision): array
    {
        if (! in_array($flight->status, [FlightStatusEnum::SCHEDULED, FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
            return [
                'effective_decision' => 'deny',
                'reason_en' => 'Aircraft already airborne — ground clearance no longer applicable.',
                'reason_fa' => 'هواپیما قبلاً بلند شده است و مجوز زمینی دیگر قابل اعمال نیست.',
            ];
        }

        $now = now();
        $timeScale = max(0.0167, (float) ($flight->gameMatch?->effectiveTimeScale() ?? 60.0));

        if ($decision === 'approve') {
            if ($type === AtcRequestTypeEnum::PUSHBACK_CLEARANCE || $type === AtcRequestTypeEnum::TAXI_CLEARANCE) {
                if ($flight->status === FlightStatusEnum::BOARDING && $flight->taxi_out_at && $flight->taxi_out_at->isFuture()) {
                    $trimSec = max(0, (int) $now->diffInSeconds($flight->taxi_out_at, false));
                    $updates = ['taxi_out_at' => $now, 'flight_phase' => 'taxi_out'];
                    if ($trimSec > 0 && is_array($flight->trajectory_json) && ! empty($flight->trajectory_json['segments'])) {
                        $shifted = $this->shiftTrajectoryBySeconds($flight->trajectory_json, -$trimSec);
                        $updates['trajectory_json'] = $shifted;
                        $updates['departed_at'] = $flight->departed_at?->copy()->subSeconds($trimSec);
                        $updates['airborne_at'] = $flight->airborne_at?->copy()->subSeconds($trimSec);
                        $updates['touchdown_at'] = $flight->touchdown_at?->copy()->subSeconds($trimSec);
                        $updates['arrived_gate_at'] = $flight->arrived_gate_at?->copy()->subSeconds($trimSec);
                        $updates['landed_at'] = $flight->landed_at?->copy()->subSeconds($trimSec);
                    }
                    $flight->update($updates);
                }
            } elseif ($type === AtcRequestTypeEnum::TAKEOFF_CLEARANCE) {
                if (in_array($flight->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true) && $flight->departed_at && $flight->departed_at->isFuture()) {
                    $trim = min(10, (int) $now->diffInSeconds($flight->departed_at, false));
                    if ($trim > 0) {
                        $updates = [
                            'departed_at' => $flight->departed_at->copy()->subSeconds($trim),
                            'airborne_at' => $flight->airborne_at?->copy()->subSeconds($trim),
                            'touchdown_at' => $flight->touchdown_at?->copy()->subSeconds($trim),
                            'arrived_gate_at' => $flight->arrived_gate_at?->copy()->subSeconds($trim),
                            'landed_at' => $flight->landed_at?->copy()->subSeconds($trim),
                        ];
                        if (is_array($flight->trajectory_json) && ! empty($flight->trajectory_json['segments'])) {
                            $updates['trajectory_json'] = $this->shiftTrajectoryBySeconds($flight->trajectory_json, -$trim);
                        }
                        $flight->update($updates);
                    }
                }
            }

            $cleanTypeEn = strtoupper(str_replace('_', ' ', $type->value));

            return [
                'effective_decision' => 'approve',
                'reason_en' => "{$cleanTypeEn} approved.",
                'reason_fa' => "{$type->labelFa()} توسط برج مراقبت تأیید شد.",
            ];
        }

        $delaySec = $decision === 'hold' ? 20 : 35;
        $delayGameMins = max(1, (int) round(($delaySec * $timeScale) / 60.0));
        $shiftedTraj = $this->trajectoryBuilder->shiftTrajectoryForPause($flight, $delaySec);
        if (empty($shiftedTraj['segments'])) {
            $shiftedTraj = $this->shiftTrajectoryBySeconds($flight->trajectory_json, $delaySec);
        }

        $flight->update([
            'status' => FlightStatusEnum::DELAYED,
            'delay_minutes' => ((int) $flight->delay_minutes) + $delayGameMins,
            'delay_reason' => 'توقف به دستور برج مراقبت (ATC Hold)',
            'trajectory_json' => ! empty($shiftedTraj) ? $shiftedTraj : $flight->trajectory_json,
            'taxi_out_at' => $flight->taxi_out_at?->copy()->addSeconds($delaySec),
            'departed_at' => $flight->departed_at?->copy()->addSeconds($delaySec),
            'airborne_at' => $flight->airborne_at?->copy()->addSeconds($delaySec),
            'touchdown_at' => $flight->touchdown_at?->copy()->addSeconds($delaySec),
            'arrived_gate_at' => $flight->arrived_gate_at?->copy()->addSeconds($delaySec),
            'landed_at' => $flight->landed_at?->copy()->addSeconds($delaySec),
        ]);

        return [
            'effective_decision' => $decision,
            'hold_seconds' => $delaySec,
            'reason_en' => "Hold position at ramp/runway ({$delaySec}s ATC sequencing).",
            'reason_fa' => "توقف موقت روی زمین به دستور برج مراقبت ({$delaySec} ثانیه).",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyLandingClearance(Flight $flight, string $decision): array
    {
        if ($decision === 'approve') {
            if ($flight->status === FlightStatusEnum::HOLDING) {
                $this->releaseFlightFromHolding($flight);
            }

            return [
                'effective_decision' => 'approve',
                'reason_en' => 'Cleared to land on active runway.',
                'reason_fa' => 'باند آزاد است — مجوز فرود (Cleared to Land) صادر شد.',
            ];
        }

        // Hold or Deny landing -> realistic Go-Around / Holding circuit (NEVER teleport!)
        $this->placeFlightInHolding($flight);

        return [
            'effective_decision' => $decision,
            'reason_en' => $decision === 'deny' ? 'Landing clearance denied — execute Go-Around and hold.' : 'Hold short of final — enter holding pattern.',
            'reason_fa' => $decision === 'deny' ? 'مجوز فرود رد شد — انجام Go-Around و ورود به مدار انتظار.' : 'تا آزادشدن باند در مدار انتظار بمانید.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyGoAround(Flight $flight, string $decision): array
    {
        if ($decision === 'deny') {
            return [
                'effective_decision' => 'deny',
                'reason_en' => 'Go-Around request denied — runway clear, continue final approach.',
                'reason_fa' => 'درخواست انصراف از فرود رد شد — باند آزاد است، تقرب نهایی را ادامه دهید.',
            ];
        }

        $this->placeFlightInHolding($flight, 6);

        return [
            'effective_decision' => $decision,
            'reason_en' => 'Go-Around acknowledged — climb runway heading and join missed-approach holding.',
            'reason_fa' => 'انصراف از فرود (Go-Around) ثبت شد — صعود مجدد و ورود به مدار تقرب دوم.',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $responsePayload
     * @return array<string, mixed>
     */
    private function applyEmergencyDiversionDecision(
        Flight $flight,
        AtcRequest $request,
        string $decision,
        array $payload,
        array $responsePayload,
    ): array {
        $targetType = (string) ($payload['target_type'] ?? ($request->target_diversion_airport_id ? 'diversion' : 'hub'));
        $targetId = (int) ($payload['target_id'] ?? ($request->target_diversion_airport_id ?: $request->target_match_airport_id));

        if ($decision === 'approve') {
            $this->emergency->executeApprovedDiversion($flight, $targetType, $targetId, $responsePayload);

            return [
                'effective_decision' => 'approve',
                'diverted_target_type' => $targetType,
                'diverted_target_id' => $targetId,
                'reason_en' => 'Emergency diversion approved — all emergency ARFF units standing by, cleared direct final!',
                'reason_fa' => 'فرود اضطراری تأیید شد! تمام نیروهای امداد و آتش‌نشانی در باند مستقر هستند — مسیر مستقیم تقرب باز است.',
            ];
        }

        if ($decision === 'hold' && $request->request_type === AtcRequestTypeEnum::PAN_PAN_DIVERSION) {
            // Preserve diversion target so HOLDING_RELEASE resumes toward the diversion airport, NOT original destination!
            $flight->update([
                'diverted_from_match_airport_id' => $flight->diverted_from_match_airport_id ?? $flight->destination_match_airport_id,
                'diverted_to_match_airport_id' => $targetType === 'hub' ? $targetId : null,
                'diverted_to_diversion_airport_id' => $targetType === 'diversion' ? $targetId : null,
            ]);
            $this->placeFlightInHolding($flight->fresh(), 5);

            return [
                'effective_decision' => 'hold',
                'reason_en' => 'PAN-PAN acknowledged — brief 5-minute holding while runway clears for priority landing.',
                'reason_fa' => 'درخواست PAN-PAN دریافت شد — ۵ دقیقه مدار انتظار تا آماده‌سازی باند.',
            ];
        }

        return [
            'effective_decision' => 'deny',
            'reason_en' => 'Emergency diversion request DENIED by Tower! Pilot retargeting alternate airport.',
            'reason_fa' => 'درخواست فرود اضطراری توسط برج مراقبت رد شد! خلبان بلافاصله به سمت دومین فرودگاه مناسب تغییر مسیر می‌دهد.',
        ];
    }

    /**
     * Inserts a realistic racetrack holding pattern into the flight trajectory without wiping flown trail.
     */
    private function placeFlightInHolding(Flight $flight, ?int $holdGameMinutes = null): void
    {
        $flight->loadMissing(['gameMatch', 'destinationAirport.airport', 'airlineAirplane.airplane']);
        $match = $flight->gameMatch;
        $live = $this->evaluateLiveState($flight);
        $holdMins = $holdGameMinutes ?? (int) config('game.atc_requests.holding_pattern_game_minutes', 10);
        $holdRealSec = max(8, (int) round($holdMins * (60.0 / max(1.0, $match->effectiveTimeScale()))));
        $holdFix = [
            'lat' => round((float) ($live['lat'] ?? $flight->destinationAirport->airport->latitude), 5),
            'lng' => round((float) ($live['lng'] ?? $flight->destinationAirport->airport->longitude), 5),
            'inbound_hdg' => round((float) ($live['heading_deg'] ?? 90.0), 1),
            'alt_ft' => (int) ($live['alt_ft'] ?? 12000),
        ];

        $trajUpdate = null;
        try {
            if (method_exists($this->trajectoryBuilder, 'insertHoldingPattern')) {
                $trajUpdate = $this->trajectoryBuilder->insertHoldingPattern(
                    $flight,
                    $live,
                    $holdFix,
                    $holdRealSec,
                    max(1.0, $match->effectiveTimeScale())
                );
            }
        } catch (\Throwable) {
            $trajUpdate = null;
        }

        $now = now();
        $holdUntil = $now->copy()->addSeconds($holdRealSec);
        $updates = [
            'status' => FlightStatusEnum::HOLDING,
            'flight_phase' => 'holding',
            'holding_fix_json' => $holdFix,
            'holding_until' => $holdUntil,
            'touchdown_at' => $flight->touchdown_at?->copy()->addSeconds($holdRealSec),
            'arrived_gate_at' => $flight->arrived_gate_at?->copy()->addSeconds($holdRealSec),
            'landed_at' => $flight->landed_at?->copy()->addSeconds($holdRealSec) ?? $holdUntil->copy()->addSeconds(15),
        ];

        if (is_array($trajUpdate) && ! empty($trajUpdate['segments'])) {
            $updates['trajectory_json'] = $trajUpdate;
            $updates['flown_history_json'] = is_array($trajUpdate['flown_history'] ?? null)
                ? $trajUpdate['flown_history']
                : $flight->flown_history_json;
            $updates['route_version'] = isset($trajUpdate['route_version'])
                ? (int) $trajUpdate['route_version']
                : (((int) $flight->route_version) + 1);
            if (isset($trajUpdate['touchdown_ms'])) {
                $updates['touchdown_at'] = Carbon::createFromTimestampMs((int) $trajUpdate['touchdown_ms'], config('app.timezone'));
            }
            if (isset($trajUpdate['arrived_gate_ms'])) {
                $updates['arrived_gate_at'] = Carbon::createFromTimestampMs((int) $trajUpdate['arrived_gate_ms'], config('app.timezone'));
            }
            if (isset($trajUpdate['end_ms'])) {
                $updates['landed_at'] = Carbon::createFromTimestampMs((int) $trajUpdate['end_ms'], config('app.timezone'));
            }
        }

        $flight->update($updates);
        GameTickEngine::invalidateFlightEvalCache($flight->id);
    }

    /**
     * Releases a flight smoothly from HOLDING back to its ACTUAL active mission (DIVERTING, RETURNING, or FLYING).
     */
    private function releaseFlightFromHolding(Flight $flight): void
    {
        $flight->loadMissing([
            'gameMatch',
            'originAirport.airport',
            'destinationAirport.airport',
            'divertedToMatchAirport.airport',
            'divertedToDiversionAirport',
            'airlineAirplane.airplane',
        ]);
        $live = $this->evaluateLiveState($flight);

        $isDivertingHold = $flight->diverted_from_match_airport_id !== null
            && ($flight->diverted_to_match_airport_id !== null || $flight->diverted_to_diversion_airport_id !== null);
        $isReturningHold = ! $isDivertingHold && $flight->return_started_at !== null;

        if ($isDivertingHold) {
            $targetDiv = $flight->divertedToDiversionAirport;
            $targetHub = $targetDiv ? null : $flight->divertedToMatchAirport;
            $destLat = $targetDiv ? (float) $targetDiv->latitude : (float) $targetHub->airport->latitude;
            $destLng = $targetDiv ? (float) $targetDiv->longitude : (float) $targetHub->airport->longitude;
            $resumedStatus = FlightStatusEnum::DIVERTING;
            $resumedPhase = 'diverting';
        } elseif ($isReturningHold) {
            $targetDiv = null;
            $targetHub = $flight->originAirport;
            $destLat = (float) $targetHub->airport->latitude;
            $destLng = (float) $targetHub->airport->longitude;
            $resumedStatus = FlightStatusEnum::RETURNING;
            $resumedPhase = 'returning';
        } else {
            $targetDiv = null;
            $targetHub = $flight->destinationAirport;
            $destLat = (float) $targetHub->airport->latitude;
            $destLng = (float) $targetHub->airport->longitude;
            $resumedStatus = FlightStatusEnum::FLYING;
            $resumedPhase = 'approach';
        }

        $waypoints = [
            [round((float) $live['lng'], 5), round((float) $live['lat'], 5)],
            [round($destLng, 5), round($destLat, 5)],
        ];

        $flight->update([
            'status' => $resumedStatus,
            'flight_phase' => $resumedPhase,
            'holding_until' => null,
            'holding_fix_json' => null,
        ]);

        $this->rebuildFlightLegSmoothly($flight->fresh(), $live, $waypoints, 'holding_release', $targetHub, $targetDiv);
    }

    /**
     * Smoothly rebuilds remaining flight trajectory via TrajectoryBuilderService preserving flown trail & fuel continuity.
     *
     * @param  array<string, mixed>  $live
     * @param  array<int, array{0: float, 1: float}>  $newWaypoints
     */
    private function rebuildFlightLegSmoothly(
        Flight $flight,
        array $live,
        array $newWaypoints,
        string $reason,
        ?MatchAirport $targetHub = null,
        ?DiversionAirport $targetDiv = null,
    ): void {
        $flight->loadMissing([
            'gameMatch',
            'airlineAirplane.airplane',
            'originAirport.airport',
            'destinationAirport.airport',
            'divertedToMatchAirport.airport',
            'divertedToDiversionAirport',
        ]);
        $match = $flight->gameMatch;
        $plane = $flight->airlineAirplane->airplane;

        if ($targetDiv === null && $targetHub === null) {
            [$targetHub, $targetDiv, $destLat, $destLng, $destIata] = $this->resolveActiveFlightTarget($flight);
        } elseif ($targetDiv !== null) {
            $destLat = (float) $targetDiv->latitude;
            $destLng = (float) $targetDiv->longitude;
            $destIata = (string) $targetDiv->iata_code;
        } else {
            $targetHub->loadMissing('airport');
            $destLat = (float) $targetHub->airport->latitude;
            $destLng = (float) $targetHub->airport->longitude;
            $destIata = (string) $targetHub->airport->iata_code;
        }

        if ($targetDiv !== null) {
            $destMetar = $this->safeDiversionMetar($match, $targetDiv);
            $destRunway = $this->safeDiversionRunwaySpec($targetDiv);
        } else {
            $destMetar = $this->safeHubMetar($match, $destIata);
            $destRunway = $this->safeSelectHubRunway($destIata, $destMetar);
        }

        $windKts = $this->safeRouteWind(
            $match,
            (float) $live['lat'],
            (float) $live['lng'],
            $destLat,
            $destLng,
            (int) ($flight->cleared_cruise_alt_ft ?: 34000)
        );

        $newRemKm = max(25, (int) ceil($this->airspace->polylineLengthKm($newWaypoints)));
        $effectiveScale = max(1.0, $match->effectiveTimeScale());
        $remGameMins = $this->safeDurationGameMinutes($newRemKm, $plane, $windKts);
        $remRealSecs = max(8, (int) round($remGameMins * (60.0 / $effectiveScale)));

        $rebuilt = null;
        try {
            if (method_exists($this->trajectoryBuilder, 'rebuildMidFlightTrajectory')) {
                $rebuilt = $this->trajectoryBuilder->rebuildMidFlightTrajectory(
                    $flight,
                    $live,
                    $newWaypoints,
                    $destRunway,
                    $destMetar,
                    $windKts,
                    $effectiveScale,
                    $reason
                );
            }
        } catch (\Throwable) {
            $rebuilt = null;
        }

        $now = now();
        // rebuildMidFlightTrajectory preserves cum_dist_start_km = $flownKmSoFar -> NEVER double-count fuel_extra_burned_kg!
        $hasRebuilt = is_array($rebuilt) && ! empty($rebuilt['segments']);
        $nextExtraBurnedKg = (int) $flight->fuel_extra_burned_kg;
        if (! $hasRebuilt) {
            $burnRate = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: $plane->fuel_burn_kg_per_km));
            $nextExtraBurnedKg += (int) round(((float) ($live['flown_km'] ?? 0.0)) * $burnRate);
        }

        $flownHistory = is_array($rebuilt['flown_history'] ?? null)
            ? $rebuilt['flown_history']
            : (is_array($flight->flown_history_json) ? $flight->flown_history_json : [[round((float) $live['lng'], 5), round((float) $live['lat'], 5)]]);

        $newTotalKm = (int) round(((float) ($live['flown_km'] ?? 0)) + $newRemKm);
        $extraDetourKm = 0;
        $extraDetourFuelCost = 0;

        if ($reason === 'weather_deviation') {
            $oldRemKm = max(0.0, (float) ($live['remaining_km'] ?? max(0, (int) $flight->distance_km - (float) ($live['flown_km'] ?? 0.0))));
            $extraDetourKm = max(0, (int) round($newRemKm - $oldRemKm));
            if ($extraDetourKm === 0) {
                $baselineKm = max((int) $flight->distance_km, (int) ($flight->direct_distance_km ?: $flight->distance_km));
                $extraDetourKm = max(0, $newTotalKm - $baselineKm);
            }
            if ($extraDetourKm > 0) {
                $burnRate = max(0.15, (float) ($flight->fuel_burn_rate_kg_per_km ?: $plane->fuel_burn_kg_per_km));
                $extraFuelKg = (int) ceil($extraDetourKm * $burnRate);
                $extraDetourFuelCost = max(0, (int) round(
                    $extraFuelKg
                    * (float) config('game.finance.base_fuel_price_per_kg', 0.85)
                    * max(0.5, (float) ($match->global_fuel_index ?? 1.0))
                ));
            }
        }

        $flightUpdates = [
            'waypoints_json' => $newWaypoints,
            'trajectory_json' => $hasRebuilt ? $rebuilt : $flight->trajectory_json,
            'flown_history_json' => $flownHistory,
            'route_version' => isset($rebuilt['route_version']) ? (int) $rebuilt['route_version'] : (((int) $flight->route_version) + 1),
            'distance_km' => $newTotalKm,
            'wind_component_kts' => (int) round($windKts),
            'fuel_extra_burned_kg' => $nextExtraBurnedKg,
            'departed_at' => $now,
            'airborne_at' => $now,
            'touchdown_at' => isset($rebuilt['touchdown_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['touchdown_ms'], config('app.timezone'))
                : $now->copy()->addSeconds(max(5, $remRealSecs - 6)),
            'arrived_gate_at' => isset($rebuilt['arrived_gate_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['arrived_gate_ms'], config('app.timezone'))
                : $now->copy()->addSeconds(max(7, $remRealSecs - 2)),
            'landed_at' => isset($rebuilt['end_ms'])
                ? Carbon::createFromTimestampMs((int) $rebuilt['end_ms'], config('app.timezone'))
                : $now->copy()->addSeconds($remRealSecs),
        ];

        if ($extraDetourKm > 0) {
            $flightUpdates['detour_distance_km'] = ((int) $flight->detour_distance_km) + $extraDetourKm;
            $flightUpdates['detour_fuel_cost'] = ((int) $flight->detour_fuel_cost) + $extraDetourFuelCost;
        }

        $flight->update($flightUpdates);
        GameTickEngine::invalidateFlightEvalCache($flight->id);
    }

    /**
     * Resolves an AtcRequest immediately via offline AI Tower (AiDecisionEngine::decideAiTowerResponse)
     * or neutral/diversion/regional ATC controller.
     */
    private function resolveViaOfflineAtcOrAiTower(AtcRequest $request): AtcRequest
    {
        $request->loadMissing(['targetMatchAirport.ownerAirline', 'flight']);
        $owner = $request->targetMatchAirport?->ownerAirline;

        if ($owner && $owner->is_ai) {
            $aiDecision = null;
            try {
                $aiEngine = app(AiDecisionEngine::class);
                if (method_exists($aiEngine, 'decideAiTowerResponse')) {
                    $aiDecision = $aiEngine->decideAiTowerResponse($owner, $request);
                }
            } catch (\Throwable $e) {
                Log::warning("AI Tower decision fallback for request {$request->id}: {$e->getMessage()}");
            }

            if (is_array($aiDecision) && isset($aiDecision['decision'])) {
                return $this->respondToRequest(
                    $request,
                    (string) $aiDecision['decision'],
                    array_merge($aiDecision['payload'] ?? [], [
                        'reason_en' => $aiDecision['reason_en'] ?? null,
                        'reason_fa' => $aiDecision['reason_fa'] ?? null,
                    ]),
                    $owner,
                    'ai_tower'
                );
            }
        }

        $fallback = $this->decideOfflineFallbackDecision($request);

        return $this->respondToRequest(
            $request,
            (string) $fallback['decision'],
            array_merge($fallback['payload'] ?? [], [
                'reason_en' => $fallback['reason_en'] ?? null,
                'reason_fa' => $fallback['reason_fa'] ?? null,
            ]),
            $owner,
            'ai_atc'
        );
    }

    /**
     * Deterministic, realistic, 100% offline fallback ATC logic.
     *
     * @return array{decision: string, reason_en: string, reason_fa: string, payload: array<string, mixed>}
     */
    private function decideOfflineFallbackDecision(AtcRequest $request): array
    {
        $request->loadMissing(['targetMatchAirport.notams', 'flight']);
        $hub = $request->targetMatchAirport;

        // Physical hazard (volcanic ash) ALWAYS denies landing/diversion
        if ($hub && NotamService::isPhysicalHazardReason($hub->activeNotam()?->reason_code)) {
            if (in_array($request->request_type, [
                AtcRequestTypeEnum::MAYDAY_DIVERSION,
                AtcRequestTypeEnum::PAN_PAN_DIVERSION,
                AtcRequestTypeEnum::LANDING_CLEARANCE,
            ], true)) {
                return [
                    'decision' => 'deny',
                    'reason_en' => 'Runway closed due to severe volcanic/physical hazard.',
                    'reason_fa' => 'باند به دلیل خطر فیزیکی (خاکستر آتشفشانی) غیرقابل فرود است.',
                    'payload' => ['physical_hazard' => true],
                ];
            }
        }

        // ICAO MAYDAY / PAN-PAN humanitarian priority is always approved by standard ATC
        if ($request->isEmergency()) {
            return [
                'decision' => 'approve',
                'reason_en' => 'ICAO emergency priority cleared — runway vacated for immediate arrival.',
                'reason_fa' => 'اولویت اضطراری ICAO تأیید شد — باند برای فرود فوری آماده است.',
                'payload' => ['icao_priority' => true],
            ];
        }

        // Check destination congestion for Priority Approach / Landing Clearance
        if ($hub && in_array($request->request_type, [AtcRequestTypeEnum::LANDING_CLEARANCE], true)) {
            $busy = Flight::where('game_match_id', $request->game_match_id)
                ->where('destination_match_airport_id', $hub->id)
                ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::OFFBOARDING])
                ->count();
            if ($busy > ($hub->max_slots + 2)) {
                return [
                    'decision' => 'hold',
                    'reason_en' => 'Runway saturated — enter holding pattern for sequencing.',
                    'reason_fa' => 'ظرفیت باند موقتاً اشباع است — ورود به مدار انتظار.',
                    'payload' => [],
                ];
            }
        }

        return [
            'decision' => 'approve',
            'reason_en' => 'ATC clearance approved as requested.',
            'reason_fa' => 'درخواست خلبان توسط مرکز کنترل ترافیک هوایی تأیید شد.',
            'payload' => [],
        ];
    }

    /**
     * Checks RVSM 1000 ft vertical separation within 10 NM of $flight at $candidateAltFt.
     */
    private function isRvsmAltitudeClear(Flight $flight, int $candidateAltFt): bool
    {
        $now = now();
        $liveA = $this->evaluateLiveState($flight, $now);

        $others = Flight::where('game_match_id', $flight->game_match_id)
            ->where('id', '!=', $flight->id)
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::RETURNING, FlightStatusEnum::DIVERTING])
            ->get();

        foreach ($others as $other) {
            $liveB = $this->evaluateLiveState($other, $now);
            $distNm = $this->airspace->geodesicDistanceKm(
                (float) $liveA['lat'],
                (float) $liveA['lng'],
                (float) $liveB['lat'],
                (float) $liveB['lng']
            ) * self::KM_TO_NM;

            if ($distNm > 10.0) {
                continue;
            }

            $otherAlt = (int) ($liveB['alt_ft'] ?? ($other->cleared_cruise_alt_ft ?: $other->assigned_cruise_alt_ft ?: 35000));
            if (abs($otherAlt - $candidateAltFt) < 1000) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: ?MatchAirport, 1: ?DiversionAirport, 2: string, 3: string}
     */
    private function resolveTargetStation(Flight $flight, AtcRequestTypeEnum $type, array $payload): array
    {
        $match = $flight->gameMatch;

        if (! empty($payload['target_diversion_airport_id'])) {
            $div = DiversionAirport::find((int) $payload['target_diversion_airport_id']);
            if ($div) {
                return [null, $div, "{$div->iata_code} Tower", (string) ($div->tower_freq ?: '118.100')];
            }
        }

        if (! empty($payload['target_match_airport_id'])) {
            $hub = MatchAirport::where('game_match_id', $match->id)
                ->with(['airport', 'ownerAirline'])
                ->find((int) $payload['target_match_airport_id']);
            if ($hub) {
                $rwy = $this->runways->forIata($hub->airport->iata_code);

                return [$hub, null, "{$hub->airport->iata_code} Tower", (string) ($rwy['frequencies']['tower'] ?? '118.100')];
            }
        }

        if (in_array($type, [
            AtcRequestTypeEnum::PUSHBACK_CLEARANCE,
            AtcRequestTypeEnum::TAXI_CLEARANCE,
            AtcRequestTypeEnum::TAKEOFF_CLEARANCE,
        ], true)) {
            $hub = $flight->originAirport;
            $rwy = $this->runways->forIata($hub->airport->iata_code);
            $freqKey = $type === AtcRequestTypeEnum::TAKEOFF_CLEARANCE ? 'tower' : 'ground';
            $unit = $type === AtcRequestTypeEnum::TAKEOFF_CLEARANCE ? 'Tower' : 'Ground';

            return [$hub, null, "{$hub->airport->iata_code} {$unit}", (string) ($rwy['frequencies'][$freqKey] ?? '121.700')];
        }

        if (in_array($type, [
            AtcRequestTypeEnum::LANDING_CLEARANCE,
            AtcRequestTypeEnum::GO_AROUND,
            AtcRequestTypeEnum::PRIORITY_APPROACH,
            AtcRequestTypeEnum::HOLDING_RELEASE,
        ], true)) {
            if ($flight->status === FlightStatusEnum::RETURNING && $flight->originAirport?->airport) {
                $hub = $flight->originAirport;
                $rwy = $this->runways->forIata($hub->airport->iata_code);

                return [$hub, null, "{$hub->airport->iata_code} Approach", (string) ($rwy['frequencies']['approach'] ?? '124.200')];
            }
            if ($flight->divertedToDiversionAirport) {
                $div = $flight->divertedToDiversionAirport;

                return [null, $div, "{$div->iata_code} Approach", (string) ($div->approach_freq ?: '119.700')];
            }
            $hub = $flight->divertedToMatchAirport ?? $flight->destinationAirport;
            $rwy = $this->runways->forIata($hub->airport->iata_code);

            return [$hub, null, "{$hub->airport->iata_code} Approach", (string) ($rwy['frequencies']['approach'] ?? '124.200')];
        }

        // En-route ATC requests (STEP_CLIMB_FL, DIRECT_TO, SPEED_CHANGE, WEATHER_DEVIATION)
        $live = $this->evaluateLiveState($flight);
        $fir = $this->airspace->detectCurrentFirCountry((float) $live['lng'], (float) $live['lat']);
        if ($fir) {
            $rwy = $this->runways->forIata($fir['iata']);
            $centerName = (string) ($rwy['center_name_en'] ?? "{$fir['iata']} Control");
            $centerFreq = (string) ($rwy['frequencies']['center'] ?? '132.450');

            return [null, null, $centerName, $centerFreq];
        }

        return [null, null, 'Regional Control Center', '132.450'];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function stationMetaForRequest(AtcRequest $request): array
    {
        if ($request->targetDiversionAirport) {
            $div = $request->targetDiversionAirport;

            return ["{$div->iata_code} Tower", (string) ($div->tower_freq ?: '118.100'), 'tower'];
        }
        if ($request->targetMatchAirport?->airport) {
            $iata = $request->targetMatchAirport->airport->iata_code;
            $rwy = $this->runways->forIata($iata);
            $isGround = in_array($request->request_type, [AtcRequestTypeEnum::PUSHBACK_CLEARANCE, AtcRequestTypeEnum::TAXI_CLEARANCE], true);

            return [
                "{$iata} ".($isGround ? 'Ground' : 'Tower'),
                (string) ($rwy['frequencies'][$isGround ? 'ground' : 'tower'] ?? '118.100'),
                $isGround ? 'ground' : 'tower',
            ];
        }

        return ['Regional Control', '132.450', 'center'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: string}
     */
    private function formatPilotRequestTransmission(Flight $flight, AtcRequestTypeEnum $type, array $payload, string $stationName): array
    {
        $fn = $flight->flight_number;
        $targetIata = (string) ($payload['target_iata'] ?? $flight->destinationAirport?->airport?->iata_code ?? '');
        $targetNameFa = (string) ($payload['target_name_fa'] ?? $targetIata);
        $fallbackFl = (int) round((($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: 34000)) / 100);
        $targetFl = isset($payload['target_fl'])
            ? (int) $payload['target_fl']
            : (isset($payload['target_alt_ft']) ? (int) round(((int) $payload['target_alt_ft']) / 100) : $fallbackFl);

        $speedMode = (string) ($payload['speed_mode'] ?? 'normal');
        $speedModeEn = match ($speedMode) {
            'high_speed' => 'HIGH SPEED',
            'econ' => 'ECON',
            default => 'NORMAL',
        };
        $speedLabelFa = match ($speedMode) {
            'high_speed' => 'سرعت بالا (High-Speed)',
            'econ' => 'سرعت اقتصادی (ECON)',
            default => 'سرعت استاندارد کروز (Normal)',
        };
        $emgLabelFa = (string) ($payload['emergency_label_fa'] ?? '');
        $emgTypeEn = $this->formatEmergencyPhraseEn((string) ($payload['emergency_type'] ?? ''));
        $emgSuffixFa = $emgLabelFa !== '' ? " ({$emgLabelFa})" : '';
        $cleanTypeEn = strtoupper(str_replace('_', ' ', $type->value));

        return match ($type) {
            AtcRequestTypeEnum::STEP_CLIMB_FL => [
                "{$stationName}, {$fn} requesting flight level change to FL{$targetFl}.",
                "{$stationName}، پرواز {$fn}: درخواست تغییر ارتفاع به FL{$targetFl}.",
                'info',
            ],
            AtcRequestTypeEnum::DIRECT_TO => [
                "{$stationName}, {$fn} requesting Direct-To {$targetIata}.",
                "{$stationName}، پرواز {$fn}: درخواست مسیر مستقیم (Direct-To) به {$targetNameFa} ({$targetIata}).",
                'info',
            ],
            AtcRequestTypeEnum::SPEED_CHANGE => [
                "{$stationName}, {$fn} requesting cruise speed change ({$speedModeEn}).",
                "{$stationName}، پرواز {$fn}: درخواست تغییر سرعت به {$speedLabelFa}.",
                'info',
            ],
            AtcRequestTypeEnum::WEATHER_DEVIATION => [
                "{$stationName}, {$fn} weather cell ahead — requesting lateral weather deviation.",
                "{$stationName}، پرواز {$fn}: سلول طوفان در مسیر پیش‌رو — درخواست انحراف ایمن جانبی.",
                'warning',
            ],
            AtcRequestTypeEnum::HOLDING_RELEASE => [
                "{$stationName}, {$fn} in holding — requesting clearance to resume approach.",
                "{$stationName}، پرواز {$fn}: در مدار انتظار هستیم — درخواست خروج از Holding و ادامه تقرب.",
                'info',
            ],
            AtcRequestTypeEnum::PRIORITY_APPROACH => [
                "{$stationName}, {$fn} requesting priority approach to {$targetIata}.",
                "{$stationName}، پرواز {$fn}: درخواست اولویت تقرب و فرود در {$targetNameFa} ({$targetIata}).",
                'warning',
            ],
            AtcRequestTypeEnum::GO_AROUND => [
                "{$stationName}, {$fn} executing Go-Around — climbing missed approach!",
                "{$stationName}، پرواز {$fn}: اعلام انصراف از فرود (Go-Around) و اوج‌گیری مجدد!",
                'warning',
            ],
            AtcRequestTypeEnum::MAYDAY_DIVERSION => [
                "MAYDAY MAYDAY MAYDAY! {$stationName}, {$fn} declaring {$emgTypeEn}, squawk 7700 requesting immediate emergency landing at {$targetIata}!",
                "می‌دی می‌دی! {$stationName}، پرواز {$fn} اعلام وضعیت بحرانی{$emgSuffixFa} با کد ۷۷۰۰ — درخواست فرود اضطراری فوری در {$targetNameFa} ({$targetIata})!",
                'danger',
            ],
            AtcRequestTypeEnum::PAN_PAN_DIVERSION => [
                "PAN-PAN PAN-PAN! {$stationName}, {$fn} reporting {$emgTypeEn}, requesting priority diversion to {$targetIata}.",
                "پن-پن! {$stationName}، پرواز {$fn} گزارش وضعیت اضطراری{$emgSuffixFa} — درخواست تغییر مسیر اضطراری به {$targetNameFa} ({$targetIata}).",
                'warning',
            ],
            default => [
                "{$stationName}, {$fn} requesting {$cleanTypeEn}.",
                "{$stationName}، پرواز {$fn}: درخواست {$type->labelFa()}.",
                'info',
            ],
        };
    }

    private function formatEmergencyPhraseEn(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'minimum_fuel' => 'MINIMUM FUEL',
            'mayday_fuel' => 'MAYDAY FUEL',
            'engine_failure' => 'ENGINE FAILURE',
            'hydraulic_fault' => 'HYDRAULIC FAULT',
            'cabin_depressurization' => 'CABIN DEPRESSURIZATION',
            'avionics_fault' => 'AVIONICS FAULT',
            'onboard_fire' => 'ONBOARD FIRE',
            'medical_emergency' => 'MEDICAL EMERGENCY',
            '' => 'EMERGENCY',
            default => strtoupper(str_replace('_', ' ', trim($raw))),
        };
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{0: string, 1: string, 2: string}
     */
    private function formatTowerReplyTransmission(AtcRequest $request, Flight $flight, string $decision, array $response): array
    {
        $fn = $flight->flight_number;
        $cleanTypeEn = strtoupper(str_replace('_', ' ', $request->request_type->value));
        $reasonEn = (string) ($response['reason_en'] ?? match ($decision) {
            'approve' => "Request {$cleanTypeEn} approved.",
            'hold' => 'Hold as directed — expect further clearance.',
            default => "Unable — {$cleanTypeEn} denied.",
        });
        $reasonFa = (string) ($response['reason_fa'] ?? match ($decision) {
            'approve' => "درخواست {$request->request_type->labelFa()} تأیید شد.",
            'hold' => 'ورود به مدار انتظار (Holding) تا صدور مجوز بعدی.',
            default => "درخواست {$request->request_type->labelFa()} رد شد.",
        });
        $sev = match ($decision) {
            'approve' => 'success',
            'hold' => 'warning',
            default => 'danger',
        };

        return ["{$fn}, {$reasonEn}", "پرواز {$fn}: {$reasonFa}", $sev];
    }

    /**
     * Validates command-specific phase, ceiling, mode, ahead-storm, direct-to, and target rules
     * BEFORE any AtcRequest or pilot radio transmission is persisted.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $live
     * @return array<string, mixed>
     */
    private function validateAndNormalizeRequestPayload(
        Flight $flight,
        AtcRequestTypeEnum $type,
        array $payload,
        array $live,
        string $livePhase,
        float $progress,
        Carbon $now,
    ): array {
        $match = $flight->gameMatch;

        if ($type === AtcRequestTypeEnum::HOLDING_RELEASE) {
            if ($flight->status !== FlightStatusEnum::HOLDING) {
                throw new RuntimeException('این پرواز در مدار انتظار (Holding) قرار ندارد.');
            }

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::PRIORITY_APPROACH) {
            if ($flight->hasPriorityApproach()) {
                throw new RuntimeException('اولویت تقرب و فرود قبلاً برای این پرواز صادر شده است.');
            }
            if ($progress < 0.45 && $flight->status !== FlightStatusEnum::HOLDING) {
                throw new RuntimeException('درخواست اولویت تقرب فقط در نیمه دوم پرواز یا فاز تقرب (پیشرفت بالای ۴۵٪) مجاز است.');
            }

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::LANDING_CLEARANCE || $type === AtcRequestTypeEnum::GO_AROUND) {
            $inApproachWindow = $livePhase === 'STAR_APPROACH'
                || $flight->status === FlightStatusEnum::HOLDING
                || $progress >= 0.70;
            if (! $inApproachWindow) {
                throw new RuntimeException('دستور مجوز فرود یا انصراف از فرود (Go-Around) فقط در فاز تقرب نهایی (STAR / Approach) مجاز است.');
            }

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::STEP_CLIMB_FL) {
            $plane = $flight->airlineAirplane?->airplane;
            $maxAlt = min(60000, max(10000, (int) ($plane?->cruise_altitude_ft ?? 41000)));
            $minAlt = ($plane && (int) $plane->cruise_altitude_ft <= 16000) ? 5000 : 9000;
            $curAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: ($live['alt_ft'] ?? 34000));
            $curAlt = max($minAlt, min($maxAlt, (int) (round($curAlt / 1000) * 1000)));

            if (isset($payload['target_alt_ft']) && is_numeric($payload['target_alt_ft'])) {
                $requestedAlt = (int) $payload['target_alt_ft'];
            } elseif (isset($payload['target_fl']) && is_numeric($payload['target_fl'])) {
                $requestedAlt = ((int) $payload['target_fl']) * 100;
            } else {
                $requestedAlt = $curAlt + 2000;
            }

            $targetAlt = max($minAlt, min($maxAlt, (int) (round($requestedAlt / 1000) * 1000)));
            if ($targetAlt === $curAlt) {
                $flNow = (int) round($targetAlt / 100);
                if ($targetAlt >= $maxAlt) {
                    throw new RuntimeException("هواپیما هم‌اکنون در سقف مجاز پروازی خود (FL{$flNow}) قرار دارد و امکان صعود بیشتر نیست.");
                }
                if ($targetAlt <= $minAlt) {
                    throw new RuntimeException("هواپیما هم‌اکنون در حداقل ارتفاع کروز مجاز (FL{$flNow}) قرار دارد و امکان نزول بیشتر نیست.");
                }

                throw new RuntimeException("ارتفاع درخواستی (FL{$flNow}) با ارتفاع فعلی پرواز یکسان است.");
            }

            $payload['target_alt_ft'] = $targetAlt;
            $payload['target_fl'] = (int) round($targetAlt / 100);

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::SPEED_CHANGE) {
            $rawMode = strtolower(trim((string) ($payload['speed_mode'] ?? $payload['mode'] ?? '')));
            $normalizedMode = match ($rawMode) {
                'econ', 'economy' => 'econ',
                'normal', 'standard' => 'normal',
                'high_speed', 'fast', 'max' => 'high_speed',
                default => throw new RuntimeException('حالت سرعت نامعتبر است (فقط econ، normal یا high_speed مجاز است).'),
            };

            if ($normalizedMode === $flight->activeSpeedMode()) {
                $modeFa = match ($normalizedMode) {
                    'econ' => 'اقتصادی (ECON)',
                    'high_speed' => 'سرعت بالا (High-Speed)',
                    default => 'عادی (Normal)',
                };
                throw new RuntimeException("پرواز هم‌اکنون در حالت سرعت {$modeFa} قرار دارد.");
            }

            $payload['speed_mode'] = $normalizedMode;

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::DIRECT_TO) {
            [, , $destLat, $destLng, $destIata, $destCityFa] = $this->resolveActiveFlightTarget($flight);
            $distToTargetKm = TrajectoryEvaluator::haversineKm((float) $live['lat'], (float) $live['lng'], $destLat, $destLng);
            if ($distToTargetKm < 60.0) {
                throw new RuntimeException('هواپیما کمتر از ۶۰ کیلومتر تا مقصد فاصله دارد و در تقرب مستقیم است؛ نیازی به Direct-To نیست.');
            }

            $storedWps = is_array($flight->waypoints_json) ? $flight->waypoints_json : [];
            $storedRemWps = $this->sliceStoredWaypointsAhead($flight, $live, $destLat, $destLng);
            $remAirwayKm = $this->airspace->polylineLengthKm($storedRemWps);
            $isAlreadyDirect = (count($storedWps) <= 2 && (int) $flight->detour_distance_km <= 0)
                || (count($storedRemWps) <= 2 && $remAirwayKm <= ($distToTargetKm * 1.015));

            if ($isAlreadyDirect) {
                throw new RuntimeException('مسیر پرواز هم‌اکنون مستقیم (Direct-To) به سمت مقصد است و نقطه انحرافی برای کوتاه‌سازی وجود ندارد.');
            }

            $payload['target_iata'] = $destIata;
            $payload['target_name_fa'] = $destCityFa;

            return $payload;
        }

        if ($type === AtcRequestTypeEnum::WEATHER_DEVIATION) {
            $remWps = $this->resolveRemainingWaypoints($flight, $live);
            $storm = $this->safeStormIntersection($match, $remWps);
            if ($storm === null && is_array($payload['storm'] ?? null)) {
                $candidate = $payload['storm'];
                if ($this->stormIntersectsPolyline($remWps, $candidate)) {
                    $storm = $candidate;
                }
            }

            if ($storm === null) {
                throw new RuntimeException('سلول طوفانی در مسیر پیش‌رو وجود ندارد.');
            }

            $payload['storm'] = $storm;
            $payload['storm_id'] = $storm['id'] ?? ($payload['storm_id'] ?? null);

            return $payload;
        }

        if ($type->isEmergency()) {
            $targetType = strtolower(trim((string) ($payload['target_type'] ?? '')));
            $targetId = (int) ($payload['target_id'] ?? 0);

            if ($targetType === '' && ! empty($payload['target_match_airport_id'])) {
                $targetType = 'hub';
                $targetId = (int) $payload['target_match_airport_id'];
            } elseif ($targetType === '' && ! empty($payload['target_diversion_airport_id'])) {
                $targetType = 'diversion';
                $targetId = (int) $payload['target_diversion_airport_id'];
            }

            if (! in_array($targetType, ['hub', 'diversion'], true) || $targetId <= 0) {
                throw new RuntimeException('برای درخواست فرود اضطراری، انتخاب فرودگاه جایگزین معتبر الزامی است.');
            }

            if ($targetType === 'hub') {
                $hub = MatchAirport::where('game_match_id', $match->id)->with('airport')->find($targetId);
                if (! $hub || ! $hub->airport) {
                    throw new RuntimeException('فرودگاه هاب انتخاب‌شده برای تغییر مسیر اضطراری نامعتبر است.');
                }
                $payload['target_match_airport_id'] = $hub->id;
                $payload['target_iata'] = $hub->airport->iata_code;
                $payload['target_name_fa'] = $hub->airport->city_fa;
            } else {
                $div = DiversionAirport::find($targetId);
                if (! $div) {
                    throw new RuntimeException('فرودگاه جایگزین انتخاب‌شده نامعتبر است.');
                }
                $payload['target_diversion_airport_id'] = $div->id;
                $payload['target_iata'] = $div->iata_code;
                $payload['target_name_fa'] = $div->city_fa;
            }

            $alreadySameTarget = $flight->status === FlightStatusEnum::DIVERTING
                && (
                    ($targetType === 'hub' && (int) $flight->diverted_to_match_airport_id === $targetId)
                    || ($targetType === 'diversion' && (int) $flight->diverted_to_diversion_airport_id === $targetId)
                );
            if ($alreadySameTarget) {
                throw new RuntimeException('این پرواز هم‌اکنون در حال تغییر مسیر اضطراری به همین فرودگاه است.');
            }

            $emgCooldownKey = "emergency:{$targetType}:{$targetId}";
            if ($flight->cooldownRemainingSeconds($emgCooldownKey, $now) > 0) {
                throw new RuntimeException('درخواست اضطراری برای این فرودگاه قبلاً ثبت شده است؛ در صورت نیاز فرودگاه جایگزین دیگری انتخاب کنید.');
            }

            $payload['target_type'] = $targetType;
            $payload['target_id'] = $targetId;
        }

        return $payload;
    }

    /**
     * Persists command cooldown timestamps onto flights.atc_cooldowns_json after resolution.
     */
    private function recordCommandCooldown(Flight $flight, AtcRequest $request, Carbon $now): void
    {
        $cooldowns = is_array($flight->atc_cooldowns_json) ? $flight->atc_cooldowns_json : [];
        $typeKey = $request->request_type->value;
        $changed = false;

        if (isset(self::COMMAND_COOLDOWN_SECONDS[$typeKey])) {
            $cooldowns[$typeKey] = $now->copy()->addSeconds(self::COMMAND_COOLDOWN_SECONDS[$typeKey])->getTimestamp();
            $changed = true;
        }

        if ($request->isEmergency()) {
            $payload = is_array($request->payload_json) ? $request->payload_json : [];
            $tType = (string) ($payload['target_type'] ?? ($request->target_diversion_airport_id ? 'diversion' : 'hub'));
            $tId = (int) ($payload['target_id'] ?? ($request->target_diversion_airport_id ?: $request->target_match_airport_id));
            if ($tId > 0) {
                $cooldowns["emergency:{$tType}:{$tId}"] = $now->copy()->addMinutes(5)->getTimestamp();
                $changed = true;
            }
        }

        if ($changed) {
            $flight->update(['atc_cooldowns_json' => $cooldowns]);
        }
    }

    /**
     * Resolves the flight's true current target airport (respecting RETURNING and DIVERTING).
     *
     * @return array{0: ?MatchAirport, 1: ?DiversionAirport, 2: float, 3: float, 4: string, 5: string}
     */
    private function resolveActiveFlightTarget(Flight $flight): array
    {
        $flight->loadMissing([
            'originAirport.airport',
            'destinationAirport.airport',
            'divertedToMatchAirport.airport',
            'divertedToDiversionAirport',
        ]);

        if ($flight->status === FlightStatusEnum::RETURNING && $flight->originAirport?->airport) {
            $hub = $flight->originAirport;

            return [
                $hub,
                null,
                (float) $hub->airport->latitude,
                (float) $hub->airport->longitude,
                (string) $hub->airport->iata_code,
                (string) $hub->airport->city_fa,
            ];
        }

        if (
            ($flight->status === FlightStatusEnum::DIVERTING || $flight->diverted_from_match_airport_id !== null)
            && $flight->divertedToDiversionAirport
        ) {
            $div = $flight->divertedToDiversionAirport;

            return [
                null,
                $div,
                (float) $div->latitude,
                (float) $div->longitude,
                (string) $div->iata_code,
                (string) $div->city_fa,
            ];
        }

        if (
            ($flight->status === FlightStatusEnum::DIVERTING || $flight->diverted_from_match_airport_id !== null)
            && $flight->divertedToMatchAirport?->airport
        ) {
            $hub = $flight->divertedToMatchAirport;

            return [
                $hub,
                null,
                (float) $hub->airport->latitude,
                (float) $hub->airport->longitude,
                (string) $hub->airport->iata_code,
                (string) $hub->airport->city_fa,
            ];
        }

        $dest = $flight->destinationAirport;

        return [
            $dest,
            null,
            (float) $dest->airport->latitude,
            (float) $dest->airport->longitude,
            (string) $dest->airport->iata_code,
            (string) $dest->airport->city_fa,
        ];
    }

    /**
     * Returns actual remaining waypoints AHEAD of the aircraft (never passed legs behind it!).
     *
     * @param  array<string, mixed>  $live
     * @return array<int, array{0: float, 1: float}>
     */
    private function resolveRemainingWaypoints(Flight $flight, array $live): array
    {
        if (is_array($live['remaining_waypoints'] ?? null) && count($live['remaining_waypoints']) >= 2) {
            return $live['remaining_waypoints'];
        }

        [, , $destLat, $destLng] = $this->resolveActiveFlightTarget($flight);

        return $this->sliceStoredWaypointsAhead($flight, $live, $destLat, $destLng);
    }

    /**
     * Slices the flight's stored navigational waypoints_json strictly forward from live position.
     *
     * @param  array<string, mixed>  $live
     * @return array<int, array{0: float, 1: float}>
     */
    private function sliceStoredWaypointsAhead(Flight $flight, array $live, float $destLat, float $destLng): array
    {
        $liveLat = (float) ($live['lat'] ?? 0.0);
        $liveLng = (float) ($live['lng'] ?? 0.0);

        $wps = $this->airspace->flightWaypoints($flight);
        if (count($wps) <= 2) {
            return [
                [round($liveLng, 5), round($liveLat, 5)],
                [round($destLng, 5), round($destLat, 5)],
            ];
        }

        $bestIdx = 0;
        $bestDist = PHP_FLOAT_MAX;
        $n = count($wps);
        for ($i = 0; $i < $n - 1; $i++) {
            $d = $this->pointToSegmentDistanceKm($liveLat, $liveLng, (float) $wps[$i][1], (float) $wps[$i][0], (float) $wps[$i + 1][1], (float) $wps[$i + 1][0]);
            if ($d < $bestDist) {
                $bestDist = $d;
                $bestIdx = $i;
            }
        }

        $rem = [[round($liveLng, 5), round($liveLat, 5)]];
        for ($i = $bestIdx + 1; $i < $n; $i++) {
            $rem[] = [round((float) $wps[$i][0], 5), round((float) $wps[$i][1], 5)];
        }

        return count($rem) >= 2
            ? $rem
            : [[round($liveLng, 5), round($liveLat, 5)], [round($destLng, 5), round($destLat, 5)]];
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $polyline
     * @param  array<string, mixed>  $storm
     */
    private function stormIntersectsPolyline(array $polyline, array $storm): bool
    {
        if (count($polyline) < 2 || ! isset($storm['lat'], $storm['lng'])) {
            return false;
        }
        $sLat = (float) $storm['lat'];
        $sLng = (float) $storm['lng'];
        $radiusKm = max(50.0, (float) ($storm['radius_km'] ?? 140.0)) * 1.15;

        for ($i = 0; $i < count($polyline) - 1; $i++) {
            $d = $this->pointToSegmentDistanceKm(
                $sLat,
                $sLng,
                (float) $polyline[$i][1],
                (float) $polyline[$i][0],
                (float) $polyline[$i + 1][1],
                (float) $polyline[$i + 1][0]
            );
            if ($d <= $radiusKm) {
                return true;
            }
        }

        return false;
    }

    private function pointToSegmentDistanceKm(float $pLat, float $pLng, float $aLat, float $aLng, float $bLat, float $bLng): float
    {
        $cosLat = max(0.2, cos(deg2rad(($aLat + $bLat) * 0.5)));
        $ax = $aLng * $cosLat;
        $ay = $aLat;
        $bx = $bLng * $cosLat;
        $by = $bLat;
        $px = $pLng * $cosLat;
        $py = $pLat;

        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lenSq = ($dx * $dx) + ($dy * $dy);
        $t = $lenSq > 1e-10 ? max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $lenSq)) : 0.0;

        $closestLat = $aLat + (($bLat - $aLat) * $t);
        $closestLng = $aLng + (($bLng - $aLng) * $t);

        return TrajectoryEvaluator::haversineKm($pLat, $pLng, $closestLat, $closestLng);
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

        return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'qnh_hpa' => 1013, 'visibility_m' => 10000, 'surface' => 'DRY'];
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
     * Geometric fallback storm bypass waypoint around convective cell.
     *
     * @param  array<string, mixed>  $live
     * @param  array<string, mixed>  $storm
     * @return array<int, array{0: float, 1: float}>
     */
    private function computeGeometricStormBypass(array $live, float $destLat, float $destLng, array $storm): array
    {
        $sLat = (float) ($storm['lat'] ?? $live['lat']);
        $sLng = (float) ($storm['lng'] ?? $live['lng']);
        $radKm = max(120.0, (float) ($storm['radius_km'] ?? 180.0)) + 90.0;

        $dLat = $destLat - (float) $live['lat'];
        $dLng = $destLng - (float) $live['lng'];
        $norm = max(1e-5, hypot($dLat, $dLng));
        // Perpendicular offset (~1 deg ≈ 111 km)
        $degOffset = $radKm / 111.0;
        $bypassLat = max(-80.0, min(80.0, $sLat + (-$dLng / $norm) * $degOffset));
        $bypassLng = $sLng + ($dLat / $norm) * $degOffset;
        if ($bypassLng > 180.0) {
            $bypassLng -= 360.0;
        } elseif ($bypassLng < -180.0) {
            $bypassLng += 360.0;
        }

        return [
            [round((float) $live['lng'], 5), round((float) $live['lat'], 5)],
            [round($bypassLng, 5), round($bypassLat, 5)],
            [round($destLng, 5), round($destLat, 5)],
        ];
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $waypoints
     * @return array<string, mixed>|null
     */
    private function safeStormIntersection(GameMatch $match, array $waypoints): ?array
    {
        try {
            if (method_exists($this->weather, 'checkStormIntersection')) {
                return $this->weather->checkStormIntersection($match, $waypoints);
            }
        } catch (\Throwable) {
        }

        return null;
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

        return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'qnh_hpa' => 1013, 'visibility_m' => 10000, 'surface' => 'DRY'];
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
    private function safeSelectHubRunway(string $iata, array $metar): array
    {
        try {
            if (method_exists($this->runways, 'selectActiveRunway')) {
                return $this->runways->selectActiveRunway($iata, $metar);
            }
        } catch (\Throwable) {
        }

        return $this->runways->forIata($iata) ?? ['runway_id' => '09', 'heading_deg' => 90, 'length_m' => 3500];
    }

    private function safeDurationGameMinutes(int $distKm, Airplane $plane, float $windKts): int
    {
        try {
            if (method_exists($this->geo, 'estimateFlightDurationGameMinutes')) {
                return (int) $this->geo->estimateFlightDurationGameMinutes((float) $distKm, (float) $plane->speed_kmh, $windKts, $plane);
            }
        } catch (\Throwable) {
        }

        return $this->geo->durationGameMinutes($distKm, $plane);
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
}
