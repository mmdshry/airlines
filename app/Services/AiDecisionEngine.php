<?php

namespace App\Services;

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AirplaneEraEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FlightTypeEnum;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\FlightSchedule;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchMessage;
use App\Models\RouteContract;
use App\Models\Sanction;
use App\Services\Ai\MatchAiContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AiDecisionEngine
{
    /** Cap heavy strategic bursts per tick so 19 AI rivals at 4x speed stay smooth while keeping Grandmaster cadence brisk. */
    private const MAX_STRATEGIC_AIS_PER_TICK = 4;

    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly ContractNegotiationService $contracts,
        private readonly FlightOperationsService $flights,
        private readonly FleetManagementService $fleet,
        private readonly AirportUpgradeService $airports,
        private readonly DiplomacyService $diplomacy,
        private readonly AiDialogueService $dialogue,
        private readonly AirspaceRoutingService $airspace,
        private readonly NotamService $notams,
        private readonly DemandAndCompetitionEngine $competition,
    ) {}

    /**
     * Executes staggered, 100% offline, human-paced AI decisions for all AI airlines in a match.
     * Uses a single read-optimized MatchAiContext snapshot (~95% fewer SQL queries) and caps heavy
     * strategic bursts to max 4 overdue AIs per tick while running lightweight survival/response checks for all.
     * Defers repeated leaderboard recalculations across nested purchases/upgrades to a single pass.
     */
    public function processMatchAiTick(GameMatch $match): void
    {
        if (method_exists($this->finance, 'withDeferredLeaderboard')) {
            $this->finance->withDeferredLeaderboard($match, function () use ($match): void {
                $this->executeMatchAiTick($match);
            });

            return;
        }

        $this->executeMatchAiTick($match);
    }

    private function executeMatchAiTick(GameMatch $match): void
    {
        $now = now();
        $ctx = MatchAiContext::build($match, $now);

        if ($ctx->aiAirlines->isEmpty()) {
            return;
        }

        $speedScale = max(0.5, min(4.0, (float) ($match->speed_multiplier ?: 1.0)));

        // Fast lightweight pass 1: Human chat detection & organic delayed replies (zero DB-ID bias!)
        $this->processChatQueues($ctx, $speedScale, $now);

        // Fast lightweight pass 2: Urgent checks for ALL AI airlines (O(1) via $ctx, zero wasted queries)
        $overdueStrategic = [];

        foreach ($ctx->aiAirlines as $ai) {
            try {
                $difficulty = $ai->ai_difficulty ?? AiDifficultyEnum::PROFESSIONAL;
                $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;

                // 2a. Incoming contract negotiations (only if this AI actually has pending inbox items)
                if (! empty($ctx->pendingInboxFor($ai->id))) {
                    $this->processContractInbox($ctx, $ai, $difficulty, $persona, $speedScale, $now);
                }

                // 2b. Grounded emergency diversion recovery (repair/refuel & dispatch Ferry back to hub)
                $this->handleDivertedGroundedAircraft($ctx, $ai);

                // 2c. Bankruptcy grace survival (pause losing routes, borrow or liquidate before default)
                if ($ai->is_bankrupt_grace || $this->aiCash($ai) < 0) {
                    $this->handleBankruptcySurvival($ctx, $ai, $difficulty);
                }

                // 2d. Early NOTAM cancellation when rival threat clears
                if ($ctx->activeNotamByIssuer($ai->id) !== null) {
                    $this->maybeCancelUnneededNotam($ctx, $ai);
                }

                // 2e. Check whether this AI is due for a strategic burst
                $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
                $nextAt = ! empty($memory['next_action_at']) ? Carbon::parse($memory['next_action_at']) : null;
                if (! $nextAt || $nextAt->lte($now)) {
                    $overdueStrategic[] = [
                        'ai' => $ai,
                        'due_ts' => $nextAt ? $nextAt->getTimestamp() : 0,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $match->id,
                    'airline_id' => $ai->id,
                    'action' => 'lightweight_tick',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (empty($overdueStrategic)) {
            return;
        }

        // Prioritize oldest overdue AIs first and cap heavy strategic bursts to MAX_STRATEGIC_AIS_PER_TICK
        usort($overdueStrategic, static fn (array $a, array $b): int => $a['due_ts'] <=> $b['due_ts']);
        $batch = array_slice($overdueStrategic, 0, self::MAX_STRATEGIC_AIS_PER_TICK);

        foreach ($batch as $entry) {
            /** @var Airline $ai */
            $ai = $entry['ai'];
            try {
                $this->runStrategicBurst($ctx, $ai, $speedScale, $now);
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $match->id,
                    'airline_id' => $ai->id,
                    'action' => 'strategic_burst',
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Shifts all AI memory wall-clock timers forward when a Singleplayer match resumes from Pause
     * so pausing never expires contract think-timers, queued replies, or AI action cadences.
     */
    public function shiftAiMemoryTimers(GameMatch $match, int $pausedSeconds): void
    {
        if ($pausedSeconds <= 0) {
            return;
        }

        $aiAirlines = $match->airlines()->where('is_ai', true)->get();

        foreach ($aiAirlines as $ai) {
            $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
            if (empty($memory)) {
                continue;
            }

            $changed = false;

            foreach (['next_action_at', 'last_public_chat_at', 'last_tariff_tune_at'] as $key) {
                if (! empty($memory[$key]) && is_string($memory[$key])) {
                    try {
                        $memory[$key] = Carbon::parse($memory[$key])->addSeconds($pausedSeconds)->toIso8601String();
                        $changed = true;
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $match->id,
                            'airline_id' => $ai->id,
                            'action' => "shift_timer_{$key}",
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            if (isset($memory['pending_contracts']) && is_array($memory['pending_contracts'])) {
                foreach ($memory['pending_contracts'] as $cKey => $entry) {
                    if (is_array($entry) && ! empty($entry['ready_at']) && is_string($entry['ready_at'])) {
                        try {
                            $memory['pending_contracts'][$cKey]['ready_at'] = Carbon::parse($entry['ready_at'])
                                ->addSeconds($pausedSeconds)
                                ->toIso8601String();
                            $changed = true;
                        } catch (\Throwable $e) {
                            Log::warning('AI action skipped', [
                                'match_id' => $match->id,
                                'airline_id' => $ai->id,
                                'action' => 'shift_pending_contract_timer',
                                'error' => $e->getMessage(),
                            ]);
                        }
                    } elseif (is_string($entry) && $entry !== '') {
                        try {
                            $memory['pending_contracts'][$cKey] = Carbon::parse($entry)
                                ->addSeconds($pausedSeconds)
                                ->toIso8601String();
                            $changed = true;
                        } catch (\Throwable $e) {
                            Log::warning('AI action skipped', [
                                'match_id' => $match->id,
                                'airline_id' => $ai->id,
                                'action' => 'shift_pending_contract_timer',
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }

            if (isset($memory['pending_replies']) && is_array($memory['pending_replies'])) {
                foreach ($memory['pending_replies'] as $idx => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    foreach (['ready_at', 'reply_after'] as $rKey) {
                        if (! empty($item[$rKey]) && is_string($item[$rKey])) {
                            try {
                                $memory['pending_replies'][$idx][$rKey] = Carbon::parse($item[$rKey])
                                    ->addSeconds($pausedSeconds)
                                    ->toIso8601String();
                                $changed = true;
                            } catch (\Throwable $e) {
                                Log::warning('AI action skipped', [
                                    'match_id' => $match->id,
                                    'airline_id' => $ai->id,
                                    'action' => 'shift_pending_reply_timer',
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    }
                }
            }

            if ($changed) {
                $ai->update(['ai_memory' => $memory]);
            }
        }
    }

    /**
     * Intelligent 100% offline AI Tower controller decision engine for interactive ATC requests.
     * Honors ICAO MAYDAY humanitarian law except physical hazards (volcanic ash, insufficient runway)
     * or rare ruthless sanctioned-rival denials on Grandmaster/Shrewd Diplomat weighing diplomatic cost.
     *
     * @return array{decision: string, reason_en: string, reason_fa: string, payload: array<string, mixed>}
     */
    public function decideAiTowerResponse(Airline $towerOwner, AtcRequest $request): array
    {
        $request->loadMissing([
            'gameMatch.weatherState',
            'flight.airline',
            'flight.airlineAirplane.airplane',
            'flight.originAirport.airport',
            'flight.destinationAirport.airport',
            'targetMatchAirport.airport',
        ]);

        $match = $request->gameMatch;
        $flight = $request->flight;
        $airport = $request->targetMatchAirport ?? $towerOwner->homeAirport?->loadMissing('airport');
        $requester = $flight?->airline;
        $aircraft = $flight?->airlineAirplane;
        $planeModel = $aircraft?->airplane;

        $type = $request->request_type;
        $payload = is_array($request->payload_json) ? $request->payload_json : [];
        $difficulty = $towerOwner->ai_difficulty ?? AiDifficultyEnum::PROFESSIONAL;
        $persona = $towerOwner->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;

        $memory = is_array($towerOwner->ai_memory) ? $towerOwner->ai_memory : [];
        $relation = $requester ? (int) ($memory['relations'][$requester->id] ?? 0) : 0;
        $isAlly = $requester && $towerOwner->alliance_id !== null && $towerOwner->alliance_id === $requester->alliance_id;
        $isSanctioned = ($match && $requester && $requester->id !== $towerOwner->id)
            ? $this->contracts->isSanctionedBetween($match, $towerOwner->id, $requester->id)
            : false;

        $iata = $airport?->airport?->iata_code ?? 'HUB';
        $activeNotam = $airport?->activeNotam();
        $metar = ($match?->weatherState && $iata !== 'HUB') ? $match->weatherState->metarFor($iata) : null;
        $surface = strtoupper((string) ($metar['surface'] ?? 'DRY'));
        $visibilityM = (int) ($metar['visibility_m'] ?? 9999);
        $phenomenon = strtoupper((string) ($metar['phenomenon'] ?? 'CAVOK'));
        $isStormMetar = (bool) ($metar['is_storm'] ?? false) || ($airport?->isUnderStorm() ?? false);
        $minVisM = $airport ? $airport->minVisibilityMeters() : 800;

        $slotStats = $airport
            ? $this->flights->liveOperationalSlotStats($airport)
            : ['occupied' => 0, 'max' => 6, 'available' => 6, 'ratio' => 0.0, 'status' => 'ok'];
        $isSaturated = $slotStats['occupied'] >= $slotStats['max'];

        $fuelPct = $this->estimateFlightRemainingFuelPct($flight);
        $isLowFuel = $fuelPct !== null && $fuelPct <= 15.0;

        // 1. EMERGENCY REQUESTS (MAYDAY_DIVERSION / PAN_PAN_DIVERSION)
        if ($type === AtcRequestTypeEnum::MAYDAY_DIVERSION || $type === AtcRequestTypeEnum::PAN_PAN_DIVERSION) {
            $isMayday = $type === AtcRequestTypeEnum::MAYDAY_DIVERSION;

            // Physical Hazard 1: Volcanic ash / severe physical runway closure NOTAM
            if ($activeNotam && $activeNotam->reason_code === 'volcanic_weather') {
                return [
                    'decision' => 'deny',
                    'reason_en' => "Unable {$iata} diversion — runway closed due to volcanic ash / severe atmospheric hazard.",
                    'reason_fa' => "فرود در {$iata} به علت خطر فیزیکی خاکستر آتشفشانی و شرایط بحرانی باند غیرممکن است؛ فوراً فرودگاه جایگزین بعدی را انتخاب کنید.",
                    'payload' => ['hazard' => 'volcanic_weather'],
                ];
            }

            // Physical Hazard 2: Insufficient runway length in meters (elevation + surface + emergency fault factor)
            if ($airport && $planeModel) {
                $elevFt = (int) ($airport->airport?->elevation_ft ?? 0);
                $surfMult = match ($surface) {
                    'CONTAMINATED' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
                    'WET' => (float) config('game.emergency.wet_runway_factor', 1.15),
                    default => 1.0,
                };
                $emgType = $flight?->emergency_type;
                $faultMult = $emgType ? $emgType->runwayLengthMultiplier() : 1.0;
                $requiredLandingM = $planeModel->requiredLandingRunwayM($elevFt, $surfMult, $faultMult);
                $availRunwayM = $airport->runwayLengthM();
                $minSafeM = (int) floor($requiredLandingM * (float) config('game.emergency.excursion_margin_ratio', 0.88));

                if ($availRunwayM < $minSafeM) {
                    return [
                        'decision' => 'deny',
                        'reason_en' => "Unable emergency landing at {$iata} — runway {$availRunwayM}m insufficient for required {$requiredLandingM}m.",
                        'reason_fa' => "طول باند {$iata} ({$availRunwayM} متر) برای فرود ایمن این هواپیما (نیازمند {$requiredLandingM} متر) کافی نیست؛ به باند بلندتر منحرف شوید.",
                        'payload' => ['available_runway_m' => $availRunwayM, 'required_landing_m' => $requiredLandingM],
                    ];
                }
            }

            // Physical Hazard 3: Severe sub-ILS visibility for non-MAYDAY PAN-PAN
            if (! $isMayday && $visibilityM < $minVisM && $phenomenon === 'TSRA') {
                return [
                    'decision' => 'deny',
                    'reason_en' => "Unable PAN-PAN diversion — {$iata} below ILS minima ({$visibilityM}m vs {$minVisM}m) in thunderstorm.",
                    'reason_fa' => "دید افقی {$iata} ({$visibilityM} متر) زیر حداقل ILS در طوفان تندری است؛ فرودگاه جایگزین با دید بهتر انتخاب کنید.",
                    'payload' => ['visibility_m' => $visibilityM, 'min_visibility_m' => $minVisM],
                ];
            }

            // Ruthless political MAYDAY denial ONLY for sanctioned bitter rivals on Grandmaster / Elite Shrewd Diplomat
            // weighing diplomatic penalty (-25 diplomacy, -15 rep) vs humanitarian ICAO obligation
            if ($isMayday && $isSanctioned && $requester) {
                $isCriticalFire = $flight?->emergency_type === EmergencyTypeEnum::ONBOARD_FIRE;
                $canAbsorbPenalty = (float) $towerOwner->diplomatic_score >= 55.0;
                $isRuthlessProfile = $difficulty === AiDifficultyEnum::GRANDMASTER
                    || ($difficulty === AiDifficultyEnum::ELITE && $persona === AiPersonaEnum::SHREWD_DIPLOMAT);

                if ($isRuthlessProfile && $canAbsorbPenalty && ! $isCriticalFire && $relation <= -40) {
                    $ruthlessTrigger = $relation <= -65 || (random_int(1, 100) <= (int) round($difficulty->towerRuthlessness() * 100));
                    if ($ruthlessTrigger) {
                        $this->adjustRelation($towerOwner, $requester->id, -25);

                        return [
                            'decision' => 'deny',
                            'reason_en' => "Airspace denied to sanctioned operator by {$iata} Tower; proceed to alternate.",
                            'reason_fa' => "برج مراقبت {$iata} به دلیل تحریم فعال و تنش شدید دیپلماتیک، مجوز فرود اضطراری را رد کرد؛ به نزدیک‌ترین فرودگاه جایگزین بعدی بروید.",
                            'payload' => ['deliberate_mayday_denial' => true],
                        ];
                    }
                }
            }

            // Non-MAYDAY PAN-PAN from sanctioned rival may be denied by Elite/Grandmaster unless low fuel
            if (! $isMayday && $isSanctioned && ! $isLowFuel && $difficulty->canUseTacticalSanctions()) {
                return [
                    'decision' => 'deny',
                    'reason_en' => "PAN-PAN diversion to {$iata} declined due to active airspace sanction; divert to neutral alternate.",
                    'reason_fa' => "به علت تحریم فعال هوایی و غیربحرانی بودن وضعیت، برج {$iata} فرود را رد کرد؛ به فرودگاه جایگزین بی‌طرف بروید.",
                    'payload' => ['sanction_denied' => true],
                ];
            }

            // ICAO Humanitarian Approval (standard law: save lives first!)
            if ($requester && $requester->id !== $towerOwner->id) {
                $this->adjustRelation($towerOwner, $requester->id, $isMayday ? 10 : 5);
            }

            return [
                'decision' => 'approve',
                'reason_en' => $isMayday
                    ? "MAYDAY roger! {$iata} Tower clearing priority emergency runway immediately; crash rescue standing by."
                    : "PAN-PAN roger! {$iata} Tower approves priority diversion approach; expect immediate vectors.",
                'reason_fa' => $isMayday
                    ? "پیام MAYDAY دریافت شد! برج {$iata} طبق قانون ICAO باند را با اولویت مطلق خالی کرد و تیم امداد مستقر شد."
                    : "پیام PAN-PAN دریافت شد! برج {$iata} مجوز فرود اضطراری با اولویت را صادر کرد.",
                'payload' => [
                    'priority_clearance' => true,
                    'active_runway' => $metar['active_runway_id'] ?? $airport?->active_runway_id,
                    'icao_humanitarian' => $isMayday,
                ],
            ];
        }

        // 2. GO_AROUND — ALWAYS approved for aviation safety
        if ($type === AtcRequestTypeEnum::GO_AROUND) {
            return [
                'decision' => 'approve',
                'reason_en' => "Roger go-around, climb runway heading to 4,000 ft and expect vectors for re-approach at {$iata}.",
                'reason_fa' => "انصراف از فرود تأیید شد؛ روی محور باند تا ۴۰۰۰ فوت اوج بگیرید و منتظر بردار تقرب مجدد در {$iata} بمانید.",
                'payload' => ['missed_approach_alt_ft' => 4000],
            ];
        }

        // 3. WEATHER_DEVIATION — always approved unless deviating straight into volcanic hazard
        if ($type === AtcRequestTypeEnum::WEATHER_DEVIATION) {
            return [
                'decision' => 'approve',
                'reason_en' => 'Weather deviation approved as requested; report clear of convective cell to resume own navigation.',
                'reason_fa' => 'مجوز انحراف از سلول طوفان صادر شد؛ پس از خروج از توده هوای ناپایدار به مسیر اصلی بازگردید.',
                'payload' => ['deviation_approved' => true],
            ];
        }

        // 4. EN-ROUTE REQUESTS (STEP_CLIMB_FL, DIRECT_TO, SPEED_CHANGE)
        if ($type === AtcRequestTypeEnum::STEP_CLIMB_FL) {
            $requestedAlt = (int) ($payload['target_alt_ft'] ?? ($payload['target_fl'] ?? 350) * 100);
            $maxCeiling = (int) (($planeModel?->cruise_altitude_ft ?? 39000) + 2000);

            if ($requestedAlt < 8000 || $requestedAlt > $maxCeiling) {
                return [
                    'decision' => 'deny',
                    'reason_en' => 'Unable FL'.(int) round($requestedAlt / 100).' — outside certified aircraft performance envelope.',
                    'reason_fa' => 'تغییر سطح پروازی درخواستی خارج از سقف عملیاتی مجاز این هواپیما است.',
                    'payload' => ['max_alt_ft' => $maxCeiling],
                ];
            }

            // Check nearby traffic RVSM separation (within 10 NM & 1000 ft)
            $hasTrafficConflict = $this->hasRvsmTrafficConflict($match, $flight, $requestedAlt);
            if ($hasTrafficConflict) {
                $altSuggestion = min($maxCeiling, $requestedAlt + 2000);

                return [
                    'decision' => 'deny',
                    'reason_en' => 'Unable requested flight level due to RVSM traffic; maintain present altitude or request FL'.(int) round($altSuggestion / 100).'.',
                    'reason_fa' => 'به دلیل ترافیک هم‌سطح RVSM، ارتفاع درخواستی آزاد نیست؛ سطح فعلی را حفظ کنید.',
                    'payload' => ['suggested_alt_ft' => $altSuggestion],
                ];
            }

            return [
                'decision' => 'approve',
                'reason_en' => 'Climb/descend and maintain FL'.(int) round($requestedAlt / 100).', traffic clear.',
                'reason_fa' => 'تغییر ارتفاع به سطح پروازی FL'.(int) round($requestedAlt / 100).' تأیید شد؛ مسیر ایمن است.',
                'payload' => ['cleared_alt_ft' => $requestedAlt],
            ];
        }

        if ($type === AtcRequestTypeEnum::DIRECT_TO) {
            if ($match && $flight && $requester && $flight->destinationAirport && $planeModel) {
                $pos = $this->airspace->interpolateFlightPosition($flight);
                $zones = $this->airspace->activeNoFlyZonesForAirline($match, $requester);
                $destAp = $flight->destinationAirport->airport;
                $startPt = [$pos['lng'], $pos['lat']];
                $endPt = [(float) $destAp->longitude, (float) $destAp->latitude];

                if (! empty($zones) && ! $this->airspace->segmentIsStrictlyClear($startPt, $endPt, $zones)) {
                    return [
                        'decision' => 'deny',
                        'reason_en' => 'Unable direct routing — conflicts with active NOTAM or restricted sovereign airspace.',
                        'reason_fa' => 'مسیر مستقیم (Direct-To) به دلیل تداخل با حریم هوایی بسته یا نوتام فعال رد شد.',
                        'payload' => ['blocked_by_airspace' => true],
                    ];
                }
            }

            return [
                'decision' => 'approve',
                'reason_en' => 'Cleared direct destination waypoint; airspace clear.',
                'reason_fa' => 'مجوز پرواز مستقیم (Direct-To) به سمت مقصد صادر شد؛ مسیر آزاد است.',
                'payload' => ['direct_approved' => true],
            ];
        }

        if ($type === AtcRequestTypeEnum::SPEED_CHANGE) {
            $mode = (string) ($payload['speed_mode'] ?? 'normal');

            return [
                'decision' => 'approve',
                'reason_en' => "Speed adjustment ({$mode}) approved; maintain separation.",
                'reason_fa' => "تغییر رژیم سرعت کروز ({$mode}) تأیید شد.",
                'payload' => ['speed_mode' => $mode],
            ];
        }

        // 5. GROUND, RUNWAY, HOLDING & PRIORITY APPROACH CLEARANCES
        if ($activeNotam) {
            return [
                'decision' => 'deny',
                'reason_en' => "Unable — {$iata} airspace closed under NOTAM {$activeNotam->notam_code}.",
                'reason_fa' => "حریم هوایی {$iata} تحت نوتام {$activeNotam->notam_code} بسته است.",
                'payload' => ['notam_code' => $activeNotam->notam_code],
            ];
        }

        if ($isSanctioned && ! $isLowFuel) {
            return [
                'decision' => 'deny',
                'reason_en' => "Clearance denied — active airspace sanction in effect at {$iata}.",
                'reason_fa' => "به علت تحریم فعال هوایی در {$iata}، مجوز صادر نشد.",
                'payload' => ['sanctioned' => true],
            ];
        }

        $belowIlsMinima = $visibilityM < $minVisM || ($isStormMetar && $visibilityM < 1200 && ($airport?->ils_level ?? 1) < 3);

        if ($type === AtcRequestTypeEnum::PRIORITY_APPROACH) {
            if ($isLowFuel || $flight?->hasActiveEmergency() || $isAlly || ($relation >= 15 && ! $isSaturated)) {
                return [
                    'decision' => 'approve',
                    'reason_en' => "Priority approach approved for {$iata}; number one for active runway.",
                    'reason_fa' => "اولویت تقرب و فرود در {$iata} تأیید شد؛ شما نفر اول باند هستید.",
                    'payload' => ['priority' => true],
                ];
            }

            if ($isSaturated || $belowIlsMinima) {
                $holdMins = (int) config('game.atc_requests.holding_pattern_game_minutes', 10);

                return [
                    'decision' => 'hold',
                    'reason_en' => "Unable priority — {$iata} approach saturated. Enter holding pattern for {$holdMins} minutes.",
                    'reason_fa' => "صف تقرب {$iata} تکمیل است؛ به مدت {$holdMins} دقیقه در مدار انتظار (Holding) بمانید.",
                    'payload' => ['hold_game_minutes' => $holdMins],
                ];
            }

            return [
                'decision' => 'approve',
                'reason_en' => "Cleared straight-in approach {$iata}.",
                'reason_fa' => "مسیر تقرب مستقیم برای فرود در {$iata} تأیید شد.",
                'payload' => ['priority' => true],
            ];
        }

        if ($type === AtcRequestTypeEnum::LANDING_CLEARANCE || $type === AtcRequestTypeEnum::HOLDING_RELEASE) {
            if ($isLowFuel || $flight?->hasActiveEmergency()) {
                return [
                    'decision' => 'approve',
                    'reason_en' => "Cleared to land {$iata} immediately — priority fuel/emergency handling.",
                    'reason_fa' => "مجوز فرود فوری در {$iata} به دلیل اولویت سوخت/اضطرار صادر شد.",
                    'payload' => ['priority_landing' => true],
                ];
            }

            if ($belowIlsMinima || $isSaturated) {
                $holdMins = (int) config('game.atc_requests.holding_pattern_game_minutes', 10);

                return [
                    'decision' => 'hold',
                    'reason_en' => $belowIlsMinima
                        ? "Weather below {$iata} ILS minima; hold as published for {$holdMins} minutes."
                        : "Runway traffic saturated at {$iata} ({$slotStats['occupied']}/{$slotStats['max']}); hold for {$holdMins} minutes.",
                    'reason_fa' => $belowIlsMinima
                        ? "دید و شرایط جوی {$iata} زیر حد مجاز ILS است؛ {$holdMins} دقیقه در مدار انتظار بمانید."
                        : "ترافیک باند {$iata} اشباع است؛ {$holdMins} دقیقه در مدار انتظار بمانید.",
                    'payload' => ['hold_game_minutes' => $holdMins],
                ];
            }

            return [
                'decision' => 'approve',
                'reason_en' => 'Cleared to land runway '.($metar['active_runway_id'] ?? $airport?->active_runway_id ?? 'active')." at {$iata}.",
                'reason_fa' => "مجوز فرود روی باند فعال {$iata} صادر شد.",
                'payload' => ['cleared' => true],
            ];
        }

        // PUSHBACK / TAXI / TAKEOFF clearances
        if ($belowIlsMinima && $type === AtcRequestTypeEnum::TAKEOFF_CLEARANCE) {
            return [
                'decision' => 'hold',
                'reason_en' => "Hold short at {$iata} — temporary severe weather cell over departure corridor.",
                'reason_fa' => "پشت باند {$iata} توقف کنید؛ سلول جوی شدید موقتاً مانع تیک‌آف است.",
                'payload' => ['hold_game_minutes' => 5],
            ];
        }

        if ($isSaturated && ! $isAlly && $type === AtcRequestTypeEnum::TAKEOFF_CLEARANCE) {
            return [
                'decision' => 'hold',
                'reason_en' => "Hold short runway at {$iata} for arriving traffic sequence.",
                'reason_fa' => "به دلیل صف پروازهای ورودی، موقتاً پشت باند {$iata} منتظر بمانید.",
                'payload' => ['hold_game_minutes' => 4],
            ];
        }

        return [
            'decision' => 'approve',
            'reason_en' => "{$type->value} approved by {$iata} Tower.",
            'reason_fa' => "{$type->labelFa()} توسط برج مراقبت {$iata} تأیید شد.",
            'payload' => ['cleared' => true],
        ];
    }

    /**
     * Executes one full strategic decision cycle for a single overdue AI airline.
     */
    private function runStrategicBurst(MatchAiContext $ctx, Airline $ai, float $speedScale, Carbon $now): void
    {
        $difficulty = $ai->ai_difficulty ?? AiDifficultyEnum::PROFESSIONAL;
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;

        // Schedule next staggered decision window cleanly
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        [$minCadence, $maxCadence] = $difficulty->decisionCadenceSeconds();
        $nextDelay = max(4, (int) round(random_int($minCadence, $maxCadence) / $speedScale));
        $memory['next_action_at'] = $now->copy()->addSeconds($nextDelay)->toIso8601String();
        $ai->update(['ai_memory' => $memory]);
        $ai->ai_memory = $memory;

        $budget = $difficulty->maxActionsPerCycle();

        // Priority 1: Finance (loans) & Proactive FH+FC Maintenance
        $this->handleFinanceAndMaintenance($ctx, $ai, $difficulty);

        // Priority 1.5: Proactive Runway/ATC & Slot Expansion BEFORE buying excess aircraft!
        if ($budget > 0 && $this->tryUpgradeRunwayUrgently($ctx, $ai, $difficulty)) {
            $budget--;
        }

        // Priority 2: Smart Role-Aligned Charter Claiming (Cargo freighters vs VIP Private/ALL_VIP + Ferry/Opportunistic)
        if ($budget > 0 && $this->tryClaimFreightOrVipCharter($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 2.5: NPV-Ranked Route Scheduling for Idle Aircraft (with TCAS departure staggering)
        if ($budget > 0 && $this->tryScheduleIdleAircraft($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 2.8: Ferry Stranded Idle Aircraft back to Home Hub
        if ($budget > 0 && $this->tryFerryStrandedAircraft($ctx, $ai)) {
            $budget--;
        }

        // Priority 3: NPV-Ranked New Route Contract Proposals (strict 2-mode rights, catalog-range fallback for SYD/GRU)
        if ($budget > 0 && $this->tryProposeNewContract($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 4: Bidirectional Multi-Class Dynamic Pricing & Loss-Making Route Pruning
        if ($budget > 0 && $difficulty->canDynamicReprice() && $this->tryDynamicReprice($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 5: Fleet Growth (profitability-gated, DSCR lease cap, P2F conversion, deadweight liquidation)
        if ($budget > 0 && $this->tryGrowFleet($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 5.5: ROI-Gated Hub Upgrades (4 real modules) & Continuous Tariff Optimization
        if ($budget > 0 && $this->tryUpgradeAirport($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }
        if ($budget > 0 && $difficulty->canOptimizeTariffs() && $this->tryOptimizeHubTariffs($ctx, $ai, $persona, $now, $speedScale)) {
            $budget--;
        }

        // Priority 6: Alliances (respects action budget), Diplomatic Relations, Proactive Sanctions & Smart NOTAMs
        $this->handleDiplomacy($ctx, $ai, $difficulty, $persona, $budget);
    }

    /**
     * Scans recent human messages from $ctx and schedules organic delayed replies.
     * Eliminates DB-ID-order bias by ranking contextually relevant/random eligible rivals per public message.
     */
    private function processChatQueues(MatchAiContext $ctx, float $speedScale, Carbon $now): void
    {
        if ($ctx->humanAirlines->isEmpty() || $ctx->recentHumanMessages->isEmpty()) {
            // Still deliver any pending replies even if no new human message arrived
            foreach ($ctx->aiAirlines as $ai) {
                $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
                if (! empty($memory['pending_replies'])) {
                    $this->deliverDueReplies($ctx, $ai, $now);
                }
            }

            return;
        }

        // Pre-pick at most 1 organic non-mentioned public responder per public message WITHOUT DB-ID bias!
        $selectedPublicResponderByMsgId = [];
        foreach ($ctx->recentHumanMessages as $msg) {
            if ($msg->recipient_airline_id !== null) {
                continue;
            }
            $eligible = [];
            $bodyLower = mb_strtolower($msg->body);
            foreach ($ctx->aiAirlines as $ai) {
                $mem = is_array($ai->ai_memory) ? $ai->ai_memory : [];
                $lastSeen = (int) ($mem['last_processed_message_id'] ?? 0);
                if ($msg->id <= $lastSeen) {
                    continue;
                }
                if ($this->messageMentionsAi($bodyLower, $ai)) {
                    // Explicitly mentioned AIs always reply on their own; don't add random duplicate
                    $selectedPublicResponderByMsgId[$msg->id] = -1;
                    $eligible = [];
                    break;
                }
                $weight = $this->publicReplyRelevanceWeight($ctx, $ai, $msg, $bodyLower);
                $eligible[] = ['id' => $ai->id, 'weight' => $weight];
            }

            if (! empty($eligible) && random_int(1, 100) <= 68) {
                $selectedPublicResponderByMsgId[$msg->id] = $this->weightedPickAirlineId($eligible);
            }
        }

        foreach ($ctx->aiAirlines as $ai) {
            $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
            $lastSeenId = (int) ($memory['last_processed_message_id'] ?? 0);
            $pending = is_array($memory['pending_replies'] ?? null) ? $memory['pending_replies'] : [];
            $dirty = false;

            foreach ($ctx->recentHumanMessages as $msg) {
                if ($msg->id <= $lastSeenId) {
                    continue;
                }
                $lastSeenId = $msg->id;
                $dirty = true;

                $isDirectToMe = $msg->recipient_airline_id === $ai->id;
                $isPublic = $msg->recipient_airline_id === null;

                $shouldReply = false;
                if ($isDirectToMe) {
                    $shouldReply = true;
                } elseif ($isPublic) {
                    $bodyLower = mb_strtolower($msg->body);
                    if ($this->messageMentionsAi($bodyLower, $ai)) {
                        $shouldReply = true;
                    } elseif (($selectedPublicResponderByMsgId[$msg->id] ?? null) === $ai->id) {
                        $shouldReply = true;
                    }
                }

                if ($shouldReply) {
                    $delaySec = max(3, (int) round(random_int(6, 18) / $speedScale));
                    $readyIso = $now->copy()->addSeconds($delaySec)->toIso8601String();
                    $pending[] = [
                        'message_id' => $msg->id,
                        'sender_id' => $msg->sender_airline_id,
                        'is_private' => $isDirectToMe,
                        'body' => $msg->body,
                        'ready_at' => $readyIso,
                        'reply_after' => $readyIso,
                    ];
                }
            }

            if ($dirty) {
                $memory['last_processed_message_id'] = $lastSeenId;
                $memory['pending_replies'] = array_slice($pending, -6);
                $ai->update(['ai_memory' => $memory]);
                $ai->ai_memory = $memory;
            }

            if (! empty($memory['pending_replies'])) {
                $this->deliverDueReplies($ctx, $ai, $now);
            }
        }
    }

    private function deliverDueReplies(MatchAiContext $ctx, Airline $ai, Carbon $now): void
    {
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $pending = is_array($memory['pending_replies'] ?? null) ? $memory['pending_replies'] : [];
        if (empty($pending)) {
            return;
        }

        $remaining = [];
        $deliveredAny = false;

        foreach ($pending as $item) {
            if (! is_array($item)) {
                continue;
            }
            $dueAt = $this->resolvePendingReplyDueAt($item, $now);
            if ($dueAt->lte($now)) {
                $sender = $ctx->humanAirlines->get((int) ($item['sender_id'] ?? 0));
                if ($sender) {
                    $telemetry = $this->buildDialogueTelemetry($ctx, $ai);
                    $this->dialogue->replyToPlayerMessage(
                        $ctx->match,
                        $ai->fresh(),
                        $sender->fresh(),
                        (string) ($item['body'] ?? ''),
                        (bool) ($item['is_private'] ?? false),
                        $telemetry,
                    );
                }
                $deliveredAny = true;
            } else {
                $remaining[] = $item;
            }
        }

        if ($deliveredAny) {
            $freshMem = is_array($ai->fresh()->ai_memory) ? $ai->fresh()->ai_memory : [];
            $freshMem['pending_replies'] = array_slice($remaining, -6);
            $ai->update(['ai_memory' => $freshMem]);
            $ai->ai_memory = $freshMem;
        }
    }

    private function resolvePendingReplyDueAt(array $item, Carbon $fallback): Carbon
    {
        $candidates = [];
        foreach (['ready_at', 'reply_after'] as $k) {
            if (! empty($item[$k]) && is_string($item[$k])) {
                try {
                    $candidates[] = Carbon::parse($item[$k]);
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'action' => 'parse_pending_reply_due_at',
                        'field' => $k,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
        if (empty($candidates)) {
            return $fallback;
        }
        usort($candidates, static fn (Carbon $a, Carbon $b): int => $a->getTimestamp() <=> $b->getTimestamp());

        return $candidates[0];
    }

    private function messageMentionsAi(string $bodyLower, Airline $ai): bool
    {
        if (str_contains($bodyLower, mb_strtolower($ai->name))) {
            return true;
        }
        if (strlen((string) $ai->iata_code) >= 2 && preg_match('/\b'.preg_quote(mb_strtolower($ai->iata_code), '/').'\b/u', $bodyLower)) {
            return true;
        }
        $city = $ai->homeAirport?->airport?->city_fa;

        return $city && str_contains($bodyLower, mb_strtolower($city));
    }

    private function publicReplyRelevanceWeight(MatchAiContext $ctx, Airline $ai, MatchMessage $msg, string $bodyLower): int
    {
        $weight = 10;
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;

        if ($ai->alliance_id && ($sender = $ctx->allAirlines->get($msg->sender_airline_id)) && $sender->alliance_id === $ai->alliance_id) {
            $weight += 20;
        }
        if (preg_match('/بار|کارگو|cargo|فریتر/u', $bodyLower) && $persona === AiPersonaEnum::CARGO_BARON) {
            $weight += 35;
        } elseif (preg_match('/vip|لوکس|بیزنس|چارت/u', $bodyLower) && $persona === AiPersonaEnum::LUXURY_FLAGSHIP) {
            $weight += 30;
        } elseif (preg_match('/اتحاد|ترانزیت|کدشیر|هاب/u', $bodyLower) && in_array($persona, [AiPersonaEnum::HUB_MASTER, AiPersonaEnum::SHREWD_DIPLOMAT], true)) {
            $weight += 28;
        } elseif (preg_match('/قیمت|ارزون|اکونومی|بلیط/u', $bodyLower) && $persona === AiPersonaEnum::LCC_SHARK) {
            $weight += 25;
        }

        return $weight;
    }

    /** @param  array<int, array{id: int, weight: int}>  $items */
    private function weightedPickAirlineId(array $items): int
    {
        $total = array_sum(array_column($items, 'weight'));
        $roll = random_int(1, max(1, $total));
        $acc = 0;
        foreach ($items as $it) {
            $acc += $it['weight'];
            if ($roll <= $acc) {
                return $it['id'];
            }
        }

        return $items[array_rand($items)]['id'];
    }

    /**
     * Evaluates incoming pending/countered contracts using natural think-delay + projected NPV.
     */
    private function processContractInbox(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
        float $speedScale,
        Carbon $now,
    ): void {
        $incoming = $ctx->pendingInboxFor($ai->id);
        if (empty($incoming)) {
            return;
        }

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $pendingTimers = is_array($memory['pending_contracts'] ?? null) ? $memory['pending_contracts'] : [];
        $changedMemory = false;

        foreach ($incoming as $contract) {
            $key = $contract->id.'_r'.$contract->negotiation_round;
            if (! isset($pendingTimers[$key])) {
                [$minD, $maxD] = $difficulty->contractDelaySeconds();
                $delay = max(4, (int) round(random_int($minD, $maxD) / $speedScale));
                $pendingTimers[$key] = ['ready_at' => $now->copy()->addSeconds($delay)->toIso8601String()];
                $changedMemory = true;

                continue;
            }

            $rawEntry = $pendingTimers[$key];
            $readyAtStr = is_array($rawEntry) ? ($rawEntry['ready_at'] ?? null) : (is_string($rawEntry) ? $rawEntry : null);
            if ($readyAtStr && Carbon::parse($readyAtStr)->isFuture()) {
                continue;
            }

            unset($pendingTimers[$key]);
            $changedMemory = true;

            $this->decideOnContract($ctx, $ai, $contract, $difficulty, $persona, $memory);
        }

        if ($changedMemory) {
            $freshMem = is_array($ai->fresh()->ai_memory) ? $ai->fresh()->ai_memory : [];
            $freshMem['pending_contracts'] = array_slice($pendingTimers, -16, null, true);
            $ai->update(['ai_memory' => $freshMem]);
            $ai->ai_memory = $freshMem;
        }
    }

    /**
     * Evaluates an incoming contract offer by true projected NPV over its duration (real tariffs, zero revenue share)
     * plus role alignment and diplomatic relations. Preserves one-way vs reciprocal intent on counter-offers!
     */
    private function decideOnContract(
        MatchAiContext $ctx,
        Airline $ai,
        RouteContract $contract,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
        array $memory,
    ): void {
        $match = $ctx->match;
        $otherId = $contract->proposer_airline_id === $ai->id
            ? $contract->target_airline_id
            : $contract->proposer_airline_id;
        $other = $otherId ? $ctx->allAirlines->get($otherId) : null;
        $isSellerOfSlot = $contract->target_airline_id === $ai->id;
        $relation = (int) ($memory['relations'][$otherId] ?? 0);
        $toughness = $difficulty->negotiationToughness();

        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? $ai->homeAirport;
        $orig = $contract->originAirport ?? $ctx->matchAirports->get($contract->origin_match_airport_id);
        $dest = $contract->destinationAirport ?? $ctx->matchAirports->get($contract->destination_match_airport_id);

        // Strict role check for CARGO_BARON:
        // - Never accepts passenger-only contracts as buyer/proposer.
        // - Never accepts RECIPROCAL passenger-only contracts as seller (refuses to fly passenger flights!);
        //   either counters to one-way passenger slot sale or rejects cleanly.
        if ($persona->isPureCargo() && ! $contract->allowsCargo()) {
            if (! $isSellerOfSlot) {
                try {
                    $this->contracts->reject($ai->fresh(), $contract);
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', ['match_id' => $match->id, 'airline_id' => $ai->id, 'action' => 'reject_wrong_mode_contract', 'error' => $e->getMessage()]);
                }

                return;
            }

            if ($contract->is_reciprocal) {
                $isGenerousHumanOffer = $other !== null
                    && ! $other->is_ai
                    && (int) $contract->contract_price >= (int) config('game.neutral_airport.contract_price', 350_000)
                    && (int) $contract->landing_fee_per_ton >= ((int) ($home?->default_landing_fee_per_ton ?? 14) + 2);

                if (! $isGenerousHumanOffer) {
                    $homeFresh = $home?->fresh();
                    if ($contract->negotiation_round < 3 && $homeFresh && $this->airportHasModeSlots($homeFresh, true, false)) {
                        $gTmp = config('game.guardrails', []);
                        $minL = (int) ($gTmp['landing_fee_min_per_ton'] ?? 8);
                        $maxL = (int) ($gTmp['landing_fee_max_per_ton'] ?? 32);
                        $baseL = max($minL, (int) ($homeFresh->default_landing_fee_per_ton ?? 14));
                        $newL = max($minL, min($maxL, max((int) $contract->landing_fee_per_ton, $baseL + 1)));
                        $note = $this->dialogue->buildCounterOfferNote($ai, $contract, (int) $contract->contract_price, 0.0, $newL, [
                            'relation' => $relation,
                        ]);
                        try {
                            $this->callCounterOffer(
                                actor: $ai->fresh(),
                                contract: $contract,
                                contractPrice: (int) $contract->contract_price,
                                landingFeePerTon: $newL,
                                isExclusive: (bool) $contract->is_exclusive,
                                isReciprocal: false,
                                durationGameDays: max(30, min(120, (int) $contract->duration_game_days)),
                                notes: $note,
                                passengerRights: true,
                                cargoRights: false,
                                discountPct: 0.0,
                            );

                            return;
                        } catch (\Throwable) {
                            // Fall through to clean rejection
                        }
                    }

                    try {
                        $this->contracts->reject($ai->fresh(), $contract);
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', ['match_id' => $match->id, 'airline_id' => $ai->id, 'action' => 'reject_reciprocal_pax_for_cargo_baron', 'error' => $e->getMessage()]);
                    }

                    return;
                }
            }
        }

        $g = config('game.guardrails', []);
        $minLanding = (int) ($g['landing_fee_min_per_ton'] ?? 8);
        $maxLanding = (int) ($g['landing_fee_max_per_ton'] ?? 32);
        $neutralPrice = (int) config('game.neutral_airport.contract_price', 350_000);
        $baseLanding = max($minLanding, (int) ($home?->default_landing_fee_per_ton ?? 14));

        // Estimate corridor traffic & projected NPV over contract duration
        $projectedNpv = $this->estimateContractNpv($ctx, $ai, $orig, $dest, $contract, $isSellerOfSlot, $persona);

        $score = 50.0 + ($relation * 0.22);
        if ($isSellerOfSlot) {
            // Seller evaluates upfront price + recurring landing/terminal tariff income vs slot opportunity cost
            $expectedPrice = $contract->is_exclusive ? (int) round($neutralPrice * 2.8) : $neutralPrice;
            $priceRatio = ($contract->contract_price - $expectedPrice) / max(1, $expectedPrice);
            $score += max(-30.0, min(28.0, $priceRatio * 28.0));
            $score += ($contract->landing_fee_per_ton - $baseLanding) * 1.8;

            // Penalize excessive fee discounts requested from seller
            $avgDisc = ((float) $contract->pax_fee_discount_pct + (float) $contract->cargo_fee_discount_pct + (float) $contract->landing_fee_discount_pct) / 3.0;
            $score -= $avgDisc * 0.45;

            if ($contract->is_reciprocal) {
                $score += $persona === AiPersonaEnum::HUB_MASTER ? 16.0 : 9.0;
            }
            if ($contract->is_exclusive && $contract->contract_price < ($neutralPrice * 2)) {
                $score -= 32.0;
            }
            if ($projectedNpv > 0) {
                $score += min(18.0, $projectedNpv / 500_000.0);
            }
        } else {
            // Buyer (proposer reviewing counter-offer) evaluates true projected flight NPV minus upfront cost!
            if ($projectedNpv > 0) {
                $score += min(32.0, ($projectedNpv / max(1, $contract->contract_price + 250_000)) * 22.0);
            } else {
                $score -= 28.0;
            }
            $score += ($baseLanding - $contract->landing_fee_per_ton) * 1.8;
            if ($contract->contract_price > ($ai->balanceInt * 0.35)) {
                $score -= 32.0;
            }
        }

        if ($other && $ai->alliance_id && $ai->alliance_id === $other->alliance_id) {
            $score += 18.0;
        }

        $acceptThreshold = 42.0 + ($toughness * 22.0);
        $rejectThreshold = 16.0 + ($toughness * 14.0);

        try {
            if ($score >= $acceptThreshold) {
                $paxRights = (bool) $contract->passenger_rights;
                $cargoRights = (bool) $contract->cargo_rights;
                $destFresh = $dest?->fresh();
                $origFresh = $orig?->fresh();

                // Proactive Mode-Specific Slot Foresight: upgrade runway if MY home hub lacks pax/cargo slots!
                $myHubMissingSlots = ($isSellerOfSlot && $destFresh && ! $this->airportHasModeSlots($destFresh, $paxRights, $cargoRights))
                    || (! $isSellerOfSlot && $contract->is_reciprocal && $origFresh && ! $this->airportHasModeSlots($origFresh, $paxRights, $cargoRights));

                if ($myHubMissingSlots) {
                    $this->tryUpgradeRunwayUrgently($ctx, $ai->fresh(), $difficulty, forceForIncomingContract: true);
                    $destFresh = $dest?->fresh();
                    $origFresh = $orig?->fresh();
                }

                // Re-verify mode-specific slots on destination (and origin if reciprocal) BEFORE accepting to guarantee 0 runtime warnings!
                $destSlotsOk = $destFresh !== null && $this->airportHasModeSlots($destFresh, $paxRights, $cargoRights);
                $origSlotsOk = ! $contract->is_reciprocal || ($origFresh !== null && $this->airportHasModeSlots($origFresh, $paxRights, $cargoRights));

                // Also verify proposer can cover upfront contract price before accepting
                $proposerFresh = $contract->contract_price > 0 ? $contract->proposerAirline?->fresh() : null;
                $proposerCanPay = ! $proposerFresh || $proposerFresh->balanceInt >= (int) $contract->contract_price;

                if (! $destSlotsOk || ! $origSlotsOk || ! $proposerCanPay) {
                    // If ONLY origin lacks slots on a reciprocal contract, downgrade to one-way counter-offer instead of throwing!
                    if ($destSlotsOk && $proposerCanPay && $contract->is_reciprocal && ! $origSlotsOk && $contract->negotiation_round < 3) {
                        $note = $this->dialogue->buildCounterOfferNote($ai, $contract, (int) $contract->contract_price, 0.0, (int) $contract->landing_fee_per_ton, [
                            'relation' => $relation,
                        ]);
                        $this->callCounterOffer(
                            actor: $ai->fresh(),
                            contract: $contract,
                            contractPrice: (int) $contract->contract_price,
                            landingFeePerTon: (int) $contract->landing_fee_per_ton,
                            isExclusive: (bool) $contract->is_exclusive,
                            isReciprocal: false,
                            durationGameDays: max(30, min(120, (int) $contract->duration_game_days)),
                            notes: $note,
                            passengerRights: $paxRights,
                            cargoRights: $cargoRights,
                            discountPct: 0.0,
                        );

                        return;
                    }

                    $this->contracts->reject($ai->fresh(), $contract);

                    return;
                }

                $accepted = $this->contracts->accept($ai->fresh(), $contract);
                $ctx->recordNewContract($accepted);
                if ($destFresh) {
                    $ctx->recordAirportRefresh($destFresh->fresh());
                }
                if ($contract->is_reciprocal && $origFresh) {
                    $ctx->recordAirportRefresh($origFresh->fresh());
                }
                if ($other) {
                    $this->adjustRelation($ai, $other->id, 8);
                    if (! $other->is_ai) {
                        $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'contract_accepted', [
                            'target_name' => $other->name,
                            'route' => $accepted->code,
                        ]);
                    }
                }
            } elseif ($contract->negotiation_round < 3 && $score >= $rejectThreshold) {
                // Realistic tariff-based Counter-Offer (ZERO revenue share; PRESERVES one-way vs reciprocal when mode slots allow!)
                $paxRights = (bool) $contract->passenger_rights;
                $cargoRights = (bool) $contract->cargo_rights;
                $origFresh = $orig?->fresh();
                $preserveReciprocal = (bool) $contract->is_reciprocal
                    && ($origFresh === null || $this->airportHasModeSlots($origFresh, $paxRights, $cargoRights));

                if ($isSellerOfSlot) {
                    $targetPrice = $contract->is_exclusive ? (int) round($neutralPrice * 2.6) : $neutralPrice;
                    $newPrice = (int) (round((($contract->contract_price + $targetPrice) / 2) / 10_000) * 10_000);
                    $newLanding = max($minLanding, min($maxLanding, max($contract->landing_fee_per_ton, $baseLanding + 2)));
                    $newDiscount = $other && $ai->alliance_id && $ai->alliance_id === $other->alliance_id ? 10.0 : 0.0;
                } else {
                    $affordableCap = (int) max(100_000, min($ai->balanceInt * 0.20, $contract->contract_price * 0.80));
                    $newPrice = (int) (round($affordableCap / 10_000) * 10_000);
                    $newLanding = max($minLanding, min($maxLanding, $contract->landing_fee_per_ton - 2));
                    $newDiscount = $persona === AiPersonaEnum::SHREWD_DIPLOMAT ? 10.0 : 5.0;
                }

                $maxPrice = (int) ($g['contract_price_max'] ?? 5_000_000);
                $newPrice = max(0, min($maxPrice, $newPrice));

                $note = $this->dialogue->buildCounterOfferNote($ai, $contract, $newPrice, $newDiscount, $newLanding, [
                    'relation' => $relation,
                ]);

                $this->callCounterOffer(
                    actor: $ai->fresh(),
                    contract: $contract,
                    contractPrice: $newPrice,
                    landingFeePerTon: $newLanding,
                    isExclusive: $contract->is_exclusive && $newPrice >= ($neutralPrice * 2),
                    isReciprocal: $preserveReciprocal,
                    durationGameDays: max(30, min(120, (int) $contract->duration_game_days)),
                    notes: $note,
                    passengerRights: $paxRights,
                    cargoRights: $cargoRights,
                    discountPct: $newDiscount,
                );
            } else {
                $this->contracts->reject($ai->fresh(), $contract);
                if ($other) {
                    $this->adjustRelation($ai, $other->id, -8);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $match->id,
                'airline_id' => $ai->id,
                'action' => 'decide_on_contract',
                'contract_id' => $contract->id,
                'error' => $e->getMessage(),
            ]);
            try {
                $this->contracts->reject($ai->fresh(), $contract);
            } catch (\Throwable $re) {
                Log::warning('AI action skipped', [
                    'match_id' => $match->id,
                    'airline_id' => $ai->id,
                    'action' => 'fallback_reject_contract',
                    'contract_id' => $contract->id,
                    'error' => $re->getMessage(),
                ]);
            }
        }
    }

    /**
     * Recovers any AI aircraft grounded at an alternate diversion airport after an emergency landing:
     * repairs/inspects if severely damaged, then dispatches a physical Ferry flight back to home hub.
     */
    private function handleDivertedGroundedAircraft(MatchAiContext $ctx, Airline $ai): void
    {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home || $ctx->isAirportUnderNotam($home->id)) {
            return;
        }

        $homeMetar = $home->airport ? $ctx->metarFor($home->airport->iata_code) : null;
        $homeReadyForFerryArrival = $home->airport !== null
            && ! $home->isUnderStorm()
            && (int) ($homeMetar['visibility_m'] ?? 10000) >= $home->minVisibilityMeters();

        foreach ($ctx->fleetFor($ai->id) as $plane) {
            if (! $plane->isGroundedAtDiversion()) {
                continue;
            }

            // Cleanly recover legacy/already-home DIVERTED_GROUNDED aircraft without throwing a ferry error loop
            if ($plane->current_diversion_airport_id === null && (int) $plane->current_match_airport_id === (int) $home->id) {
                $plane->update([
                    'status' => AirlineAirplaneStatusEnum::IDLE,
                    'current_diversion_airport_id' => null,
                ]);
                $plane->status = AirlineAirplaneStatusEnum::IDLE;

                if ($plane->condition < 45.0) {
                    try {
                        $this->fleet->startMaintenance($ai->fresh(), $plane->fresh(), 'check_a');
                        $plane->status = AirlineAirplaneStatusEnum::MAINTENANCE;
                    } catch (\Throwable) {
                        // Keep IDLE if airline lacks cash for Check A right now
                    }
                }

                continue;
            }

            if ($plane->condition < 45.0) {
                try {
                    $this->fleet->startMaintenance($ai->fresh(), $plane, 'check_a');

                    continue;
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => 'repair_diverted_aircraft',
                        'aircraft_id' => $plane->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Pre-check home hub fog/ILS visibility, storm, and wet/contaminated landing runway before ferry dispatch!
            if (! $homeReadyForFerryArrival) {
                continue;
            }

            if ($plane->airplane && ! $this->flights->validateRunwayLengthForAirport($plane->airplane, $home, false, $homeMetar)['ok']) {
                continue;
            }

            if (method_exists($this->flights, 'dispatchFerryFromDiversion')) {
                try {
                    $divCode = $plane->currentDiversionAirport?->iata_code ?? 'ALT';
                    $this->flights->dispatchFerryFromDiversion($ai->fresh(), $plane, $home);
                    $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'emergency_diversion', [
                        'callsign' => $plane->callsign,
                        'airport' => $divCode,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => 'dispatch_ferry_from_diversion',
                        'aircraft_id' => $plane->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Bankruptcy Survival Shield: if an AI enters negative cash / bankrupt grace period,
     * pause losing schedules, draw emergency loan if available, and liquidate excess/high-cost aircraft via instant sell.
     */
    private function handleBankruptcySurvival(MatchAiContext $ctx, Airline $ai, AiDifficultyEnum $difficulty): void
    {
        $ai->refresh();
        if (! $ai->is_bankrupt_grace && $ai->balanceInt >= 0) {
            return;
        }

        // 1. Pause losing schedules immediately to stop cash bleed
        foreach ($ctx->schedulesFor($ai->id) as $sc) {
            $recent = $ctx->recentFlightsBySchedule[$sc->id] ?? [];
            if (count($recent) >= 2) {
                $avgNet = array_sum(array_map(static fn (Flight $f): int => (int) $f->net_profit, $recent)) / count($recent);
                if ($avgNet < 0) {
                    try {
                        $this->flights->stopSchedule($ai->fresh(), $sc);
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $ctx->match->id,
                            'airline_id' => $ai->id,
                            'action' => 'bankruptcy_stop_losing_schedule',
                            'schedule_id' => $sc->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // 2. Try emergency bank loan (real-world 7.5% APR) — strictly floor-rounded to never overshoot cap!
        $ai->refresh();
        if ($ai->balanceInt < 1_000_000) {
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $avail = max(0, $maxCap - (int) $ai->loan_balance);
            if ($avail >= 500_000) {
                $borrow = min($avail, max(1_500_000, abs(min(0, $ai->balanceInt)) + 2_500_000));
                $loanAmount = min($avail, (int) (floor($borrow / 100_000) * 100_000));
                if ($loanAmount >= 50_000) {
                    try {
                        $this->finance->takeEmergencyLoan($ai->fresh(), $loanAmount);
                        $ai->refresh();
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $ctx->match->id,
                            'airline_id' => $ai->id,
                            'action' => 'bankruptcy_emergency_loan',
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // 3. If still in bankrupt grace / negative balance, liquidate excess non-starter owned aircraft!
        $ai->refresh();
        if (! $ai->is_bankrupt_grace && $ai->balanceInt >= 0) {
            return;
        }

        $owned = $ctx->ownedFleetFor($ai->id);
        if (count($owned) <= 1) {
            return;
        }

        $candidates = array_values(array_filter(
            $owned,
            fn (AirlineAirplane $p): bool => ! $p->is_starter
                && ! $this->isLeasedAircraft($p)
                && $p->operator_airline_id === $ai->id
                && in_array($p->status, [AirlineAirplaneStatusEnum::IDLE, AirlineAirplaneStatusEnum::SCHEDULED, AirlineAirplaneStatusEnum::FOR_SALE], true)
        ));

        // Prefer selling idle or highest operating-cost / lowest-utilization excess aircraft first
        usort($candidates, static function (AirlineAirplane $a, AirlineAirplane $b): int {
            $aIdle = $a->status === AirlineAirplaneStatusEnum::IDLE ? 0 : 1;
            $bIdle = $b->status === AirlineAirplaneStatusEnum::IDLE ? 0 : 1;
            if ($aIdle !== $bIdle) {
                return $aIdle <=> $bIdle;
            }

            return $b->depreciatedValue() <=> $a->depreciatedValue();
        });

        foreach ($candidates as $sellable) {
            $ai->refresh();
            if ($ai->balanceInt >= 1_500_000 && ! $ai->is_bankrupt_grace) {
                break;
            }
            try {
                if ($sellable->status === AirlineAirplaneStatusEnum::SCHEDULED) {
                    $activeSc = null;
                    foreach ($ctx->schedulesFor($ai->id) as $sc) {
                        if ($sc->airline_airplane_id === $sellable->id) {
                            $activeSc = $sc;
                            break;
                        }
                    }
                    if ($activeSc) {
                        $this->flights->stopSchedule($ai->fresh(), $activeSc);
                        $sellable->refresh();
                    }
                }
                if ($sellable->status === AirlineAirplaneStatusEnum::IDLE || $sellable->status === AirlineAirplaneStatusEnum::FOR_SALE) {
                    $this->fleet->sellInstantToMarket($ai->fresh(), $sellable);
                    $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'bankruptcy_restructure');
                    break;
                }
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'bankruptcy_liquidate_aircraft',
                    'aircraft_id' => $sellable->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Handles real-world solvency loans, debt repayment, and FH+FC / condition proactive maintenance.
     */
    private function handleFinanceAndMaintenance(MatchAiContext $ctx, Airline $ai, AiDifficultyEnum $difficulty): void
    {
        if ($ai->balanceInt < 2_000_000 || $ai->is_bankrupt_grace) {
            $ai->refresh();
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $avail = max(0, $maxCap - (int) $ai->loan_balance);
            if ($avail >= 500_000) {
                $borrow = min($avail, max(2_000_000, abs(min(0, $ai->balanceInt)) + 3_500_000));
                $loanAmount = min($avail, (int) (floor($borrow / 100_000) * 100_000));
                if ($loanAmount >= 50_000) {
                    try {
                        $this->finance->takeEmergencyLoan($ai->fresh(), $loanAmount);
                        $ai->refresh();
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $ctx->match->id,
                            'airline_id' => $ai->id,
                            'action' => 'take_emergency_loan',
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        } elseif ($ai->loan_balance > 0 && $ai->balanceInt > 18_000_000 && $difficulty !== AiDifficultyEnum::AMATEUR) {
            try {
                $this->finance->repayLoan($ai, min((int) $ai->loan_balance, 2_500_000));
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'repay_loan',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Dynamic maintenance thresholds (>=70% Pro+, >=58% Amateur) + FH/FC Check A / Check C intervals!
        $maintThreshold = $difficulty->maintenanceThreshold();
        foreach ($ctx->fleetFor($ai->id) as $plane) {
            if (! in_array($plane->status, [AirlineAirplaneStatusEnum::IDLE, AirlineAirplaneStatusEnum::SCHEDULED], true)) {
                continue;
            }

            $needsCheckC = $plane->condition < 54.0 || $plane->needsCheckC();
            $needsCheckA = $plane->condition < $maintThreshold || $plane->needsCheckA();

            if (! $needsCheckA && ! $needsCheckC) {
                continue;
            }

            try {
                $this->fleet->startMaintenance($ai, $plane, $needsCheckC ? 'check_c' : 'check_a');
                $plane->status = AirlineAirplaneStatusEnum::MAINTENANCE;
                break;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'start_maintenance',
                    'aircraft_id' => $plane->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Active Freight & VIP Charter Claiming:
     * - Enforces strict 2-mode operating permits (`passenger_rights` / `cargo_rights`) in O(1) via MatchAiContext.
     * - Strictly matches Cargo orders ONLY to canCarryCargo() aircraft & VIP charters ONLY to canFlyVipCharter() aircraft.
     * - Path A: Claims directly with eligible IDLE aircraft at order origin.
     * - Path B (Pro+): Opportunistically stops a ground-between-legs SCHEDULED aircraft at order origin when net margin > $80,000.
     * - Path C (Pro+): Dispatches a short physical Ferry (<= 3,500 km, zero teleport) for an IDLE freighter/VIP plane when net after ferry > $80,000.
     */
    private function tryClaimFreightOrVipCharter(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        if ($ctx->openFreightOrders->isEmpty()) {
            return false;
        }

        $snipeChance = match ($difficulty) {
            AiDifficultyEnum::AMATEUR => 35,
            AiDifficultyEnum::PROFESSIONAL => 68,
            AiDifficultyEnum::ELITE => 86,
            AiDifficultyEnum::GRANDMASTER => 95,
        };
        if (in_array($persona, [AiPersonaEnum::CARGO_BARON, AiPersonaEnum::LUXURY_FLAGSHIP], true)) {
            $snipeChance = min(98, $snipeChance + 10);
        }
        if (random_int(1, 100) > $snipeChance) {
            return false;
        }

        $fleet = $ctx->fleetFor($ai->id);
        $idle = collect(array_values(array_filter(
            $fleet,
            static fn (AirlineAirplane $p): bool => $p->status === AirlineAirplaneStatusEnum::IDLE
                && ! $p->isGroundedAtDiversion()
                && $p->condition >= 42.0
                && ($p->canCarryCargo() || $p->canFlyVipCharter())
        )));

        $scheduledOnGround = $difficulty !== AiDifficultyEnum::AMATEUR
            ? collect(array_values(array_filter(
                $fleet,
                static fn (AirlineAirplane $p): bool => $p->status === AirlineAirplaneStatusEnum::SCHEDULED
                    && ! $p->isGroundedAtDiversion()
                    && $p->condition >= 45.0
                    && ($p->canCarryCargo() || $p->canFlyVipCharter())
            )))
            : collect();

        if ($idle->isEmpty() && $scheduledOnGround->isEmpty()) {
            return false;
        }

        $bestOrder = null;
        $bestPlane = null;
        $bestNetProfit = 0;
        $bestNeedsScheduleStop = false;

        $bestFerryOrder = null;
        $bestFerryPlane = null;
        $bestFerryNet = 0;

        $zones = null;
        $minMargin = $difficulty === AiDifficultyEnum::AMATEUR ? -10_000 : 12_000;

        foreach ($ctx->openFreightOrders as $order) {
            if ($ctx->isOrderClaimed($order->id) || ! $order->originAirport || ! $order->destinationAirport) {
                continue;
            }

            if ($persona->isPureCargo() && ! $order->isCargo()) {
                continue;
            }

            // O(1) strict 2-mode operating permit check from snapshot!
            $requiredMode = $order->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
            if (! $ctx->hasOperatingPermit($ai, $order->originAirport, $requiredMode)
                || ! $ctx->hasOperatingPermit($ai, $order->destinationAirport, $requiredMode)) {
                continue;
            }

            $origMetar = $order->originAirport->airport ? $ctx->metarFor($order->originAirport->airport->iata_code) : null;
            $destMetar = $order->destinationAirport->airport ? $ctx->metarFor($order->destinationAirport->airport->iata_code) : null;
            if ((int) ($origMetar['visibility_m'] ?? 10000) < $order->originAirport->minVisibilityMeters()
                || (int) ($destMetar['visibility_m'] ?? 10000) < $order->destinationAirport->minVisibilityMeters()) {
                continue;
            }

            $matchesOrder = function (AirlineAirplane $p) use ($ctx, $order): bool {
                if (! $p->airplane) {
                    return false;
                }
                if ($order->isCargo()) {
                    if (! $p->canCarryCargo() || $p->effectiveCargoCapacityKg() < (int) $order->weight_kg) {
                        return false;
                    }
                } else {
                    if (! $p->canFlyVipCharter() || (int) $p->vip_seats < (int) $order->vip_pax_count) {
                        return false;
                    }
                }

                return $this->aircraftFitsRunways($ctx, $p->airplane, $order->originAirport, $order->destinationAirport);
            };

            // Path A: Direct ready IDLE aircraft physically at origin
            $readyIdle = $idle
                ->filter(fn (AirlineAirplane $p): bool => $p->current_match_airport_id === $order->origin_match_airport_id && $matchesOrder($p))
                ->sortBy(static fn (AirlineAirplane $p): float => (float) ($p->airplane?->fuel_burn_kg_per_km ?? 9.0) * 100.0 + (float) ($p->airplane?->mtow_tons ?? 100))
                ->values();

            /** @var AirlineAirplane|null $candidate */
            $candidate = $readyIdle->first();
            $needsStop = false;

            // Path B: Opportunistic claim with SCHEDULED aircraft currently on the ground at origin (net margin > $80,000)
            if (! $candidate && $scheduledOnGround->isNotEmpty()) {
                $readySched = $scheduledOnGround
                    ->filter(fn (AirlineAirplane $p): bool => $p->current_match_airport_id === $order->origin_match_airport_id && $matchesOrder($p))
                    ->sortBy(static fn (AirlineAirplane $p): float => (float) ($p->airplane?->fuel_burn_kg_per_km ?? 9.0) * 100.0 + (float) ($p->airplane?->mtow_tons ?? 100))
                    ->values();
                $candidate = $readySched->first();
                $needsStop = $candidate !== null;
            }

            if ($candidate && $candidate->airplane) {
                $zones ??= $ctx->noFlyZonesFor($ai->id, fn () => $this->airspace->activeNoFlyZonesForAirline($ctx->match, $ai));
                $route = $this->airspace->planRoute($ctx->match, $ai, $order->originAirport, $order->destinationAirport, $candidate->airplane, $zones);
                if (! $route['path_blocked'] && $route['within_range']) {
                    $netProfit = $this->estimateCharterNetProfit($ctx, $ai, $order, $candidate, (int) $route['detour_distance_km']);
                    $threshold = $needsStop ? 80_000 : $minMargin;
                    if ($netProfit > $threshold && $netProfit > $bestNetProfit) {
                        $bestNetProfit = $netProfit;
                        $bestOrder = $order;
                        $bestPlane = $candidate;
                        $bestNeedsScheduleStop = $needsStop;
                    }
                }

                continue;
            }

            // Path C: Physical Ferry positioning for an IDLE capable plane when net margin after ferry is strong!
            if ($difficulty !== AiDifficultyEnum::AMATEUR && $idle->isNotEmpty() && ! $order->originAirport->isUnderStorm()) {
                $ferryCandidates = $idle
                    ->filter(function (AirlineAirplane $p) use ($ctx, $order, $matchesOrder): bool {
                        if ($p->current_match_airport_id === $order->origin_match_airport_id || ! $matchesOrder($p)) {
                            return false;
                        }
                        $curAp = $p->currentAirport ?? $ctx->matchAirports->get($p->current_match_airport_id);
                        if (! $curAp?->airport || $ctx->isAirportUnderNotam($curAp->id) || $curAp->isUnderStorm()) {
                            return false;
                        }
                        $curMetar = $ctx->metarFor($curAp->airport->iata_code);
                        if ((int) ($curMetar['visibility_m'] ?? 10000) < $curAp->minVisibilityMeters()) {
                            return false;
                        }
                        $maxFerryKm = ($p->airplane->isPrivateJet() && (int) $p->airplane->range_km >= 8000) ? 5500 : 4200;
                        $ferryDist = $this->geo->distanceKm($curAp->airport, $order->originAirport->airport);
                        if ($ferryDist > $maxFerryKm || $ferryDist > (int) $p->airplane->range_km) {
                            return false;
                        }

                        return $this->aircraftFitsRunways($ctx, $p->airplane, $curAp, $order->originAirport);
                    })
                    ->values();

                /** @var AirlineAirplane|null $ferryPlane */
                $ferryPlane = $ferryCandidates->first();
                if ($ferryPlane && $ferryPlane->airplane) {
                    $curAp = $ferryPlane->currentAirport ?? $ctx->matchAirports->get($ferryPlane->current_match_airport_id);
                    $zones ??= $ctx->noFlyZonesFor($ai->id, fn () => $this->airspace->activeNoFlyZonesForAirline($ctx->match, $ai));
                    $ferryRoute = $this->airspace->planRoute($ctx->match, $ai, $curAp, $order->originAirport, $ferryPlane->airplane, $zones);
                    $orderRoute = $this->airspace->planRoute($ctx->match, $ai, $order->originAirport, $order->destinationAirport, $ferryPlane->airplane, $zones);

                    if (! $ferryRoute['path_blocked'] && $ferryRoute['within_range']
                        && ! $orderRoute['path_blocked'] && $orderRoute['within_range']) {
                        $effectiveScale = max(1.0, (float) $ctx->match->effectiveTimeScale());
                        $ferryRealSec = (int) ceil(((float) ($ferryRoute['duration_game_minutes'] ?: 120) * 60.0) / $effectiveScale);
                        $secsLeft = $order->deadline_at ? $ctx->now->diffInSeconds($order->deadline_at, false) : 0;

                        if ($secsLeft > ($ferryRealSec + 30)) {
                            $ferryFuel = $this->geo->estimateFuelCost((int) $ferryRoute['actual_distance_km'], $ferryPlane->airplane, (float) $ctx->match->global_fuel_index);
                            $orderNet = $this->estimateCharterNetProfit($ctx, $ai, $order, $ferryPlane, (int) $orderRoute['detour_distance_km']);
                            $netAfterFerry = $orderNet - $ferryFuel - 10_000;
                            $minFerryMargin = $order->isVipCharter() ? 30_000 : 55_000;
                            if ($netAfterFerry > $minFerryMargin && $netAfterFerry > $bestFerryNet) {
                                $bestFerryNet = $netAfterFerry;
                                $bestFerryOrder = $order;
                                $bestFerryPlane = $ferryPlane;
                            }
                        }
                    }
                }
            }
        }

        if ($bestOrder && $bestPlane) {
            try {
                if ($bestNeedsScheduleStop) {
                    $activeSc = null;
                    foreach ($ctx->schedulesFor($ai->id) as $sc) {
                        if ($sc->airline_airplane_id === $bestPlane->id) {
                            $activeSc = $sc;
                            break;
                        }
                    }
                    if (! $activeSc) {
                        return false;
                    }
                    $this->flights->stopSchedule($ai->fresh(), $activeSc);
                    $bestPlane->refresh();
                    if ($bestPlane->status !== AirlineAirplaneStatusEnum::IDLE) {
                        return false;
                    }
                }

                $this->flights->claimAndDispatchFreightOrder($ai->fresh(), $bestOrder, $bestPlane);
                $ctx->markOrderClaimed($bestOrder->id);
                $bestPlane->status = AirlineAirplaneStatusEnum::FLYING;

                if ($bestNetProfit >= 80_000) {
                    $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'freight_sniped', [
                        'route' => ($bestOrder->originAirport?->airport?->iata_code ?? '').'-'.($bestOrder->destinationAirport?->airport?->iata_code ?? ''),
                        'is_vip' => $bestOrder->isVipCharter(),
                        'net_profit' => $bestNetProfit,
                    ]);
                }

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'claim_charter_order',
                    'order_id' => $bestOrder->id,
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        }

        if ($bestFerryOrder && $bestFerryPlane) {
            try {
                $this->flights->dispatchFerryFlight($ai->fresh(), $bestFerryPlane, $bestFerryOrder->originAirport);
                $bestFerryPlane->status = AirlineAirplaneStatusEnum::FLYING;

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'ferry_for_charter_order',
                    'order_id' => $bestFerryOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    /**
     * Assigns idle aircraft to the highest projected NPV active route contract (strict 2-mode separation,
     * real runway meters validation, and Hub-and-Spoke transit synergy bonus for HUB_MASTER).
     */
    private function tryScheduleIdleAircraft(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $idleList = array_values(array_filter(
            $ctx->fleetFor($ai->id),
            static fn (AirlineAirplane $p): bool => $p->status === AirlineAirplaneStatusEnum::IDLE && $p->condition >= 42.0
        ));

        if (empty($idleList)) {
            return false;
        }

        $contracts = $ctx->activeContractsFor($ai->id);
        if (empty($contracts)) {
            return false;
        }

        $zones = $ctx->noFlyZonesFor($ai->id, fn () => $this->airspace->activeNoFlyZonesForAirline($ctx->match, $ai));
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        $existingSchedulesCount = count($ctx->schedulesFor($ai->id));

        // Specialist charter reserve: LUXURY_FLAGSHIP keeps 1 Private Jet unscheduled for VIP Charter sniping
        // once it has >= 1 active schedule; CARGO_BARON (Pro+) keeps 1 spare freighter unscheduled when >= 2 active
        // cargo schedules exist and open cargo charters are on the board.
        $reservedVipJetId = null;
        if ($persona === AiPersonaEnum::LUXURY_FLAGSHIP && $existingSchedulesCount >= 1) {
            foreach ($idleList as $cand) {
                if ($cand->airplane?->isPrivateJet() && $home && $cand->current_match_airport_id === $home->id) {
                    $reservedVipJetId = $cand->id;
                    break;
                }
            }
        }

        $reservedCargoCharterId = null;
        if ($persona->isPureCargo() && $difficulty !== AiDifficultyEnum::AMATEUR && $existingSchedulesCount >= 2 && $ctx->openFreightOrders->isNotEmpty()) {
            foreach ($idleList as $cand) {
                if ($cand->canCarryCargo() && $home && $cand->current_match_airport_id === $home->id) {
                    $reservedCargoCharterId = $cand->id;
                    break;
                }
            }
        }

        foreach ($idleList as $idle) {
            $plane = $idle->airplane;
            if (! $plane) {
                continue;
            }
            if ($idle->id === $reservedVipJetId || $idle->id === $reservedCargoCharterId) {
                continue;
            }

            $planeMode = $idle->effectiveFlightMode();

            // Strict pure role enforcement: CARGO_BARON never schedules passenger aircraft!
            if ($persona->isPureCargo() && $planeMode !== FlightModeEnum::CARGO) {
                continue;
            }

            $bestContract = null;
            $bestPricing = null;
            $bestOrig = null;
            $bestDest = null;
            $bestScore = -INF;

            foreach ($contracts as $c) {
                // Strict 2-Mode Contract Rights check!
                if (! $c->allowsFlightMode($planeMode)) {
                    continue;
                }

                $orig = $c->proposer_airline_id === $ai->id ? $c->originAirport : $c->destinationAirport;
                $dest = $c->proposer_airline_id === $ai->id ? $c->destinationAirport : $c->originAirport;
                if (! $orig || ! $dest) {
                    continue;
                }

                // Zero-cheat anti-teleportation: plane MUST physically be at $orig or $dest
                if ($idle->current_match_airport_id !== $orig->id && $idle->current_match_airport_id !== $dest->id) {
                    continue;
                }

                if ($dest->owner_airline_id && $ctx->isSanctionedBetween($ai->id, $dest->owner_airline_id)) {
                    continue;
                }

                if (! $this->aircraftFitsRunways($ctx, $plane, $orig, $dest)) {
                    continue;
                }

                $route = $this->airspace->planRoute($ctx->match, $ai, $orig, $dest, $plane, $zones);
                if ($route['path_blocked'] || ! $route['within_range']) {
                    continue;
                }

                $pricing = $this->buildInitialSchedulePricing($route['direct_distance_km'], $idle, $persona, $difficulty, $ctx->match->global_fuel_index);
                $econ = $this->callPreviewScheduleEconomics($ctx->match, $ai, $idle, $orig, $dest, $pricing, $c);

                $durationHrs = max(0.8, ((float) ($route['duration_game_minutes'] ?: 120)) / 60.0);
                $estNetPerHour = ((float) ($econ['est_net_profit'] ?? 0)) / $durationHrs;

                $existingOnContract = $ctx->scheduleCountByContract[$c->id] ?? 0;
                $rivalsOnCorridor = $ctx->competitorCountOnCorridor($ai->id, $orig->id, $dest->id, $planeMode->value);
                $demandScore = $this->corridorDemandBonus($ctx, $orig, $dest, $planeMode);
                $hubTransitBonus = ($persona === AiPersonaEnum::HUB_MASTER && $home)
                    ? $this->hubSpokeSynergyBonus($ctx, $ai, $home, $dest)
                    : 0.0;

                $score = $estNetPerHour
                    + ($demandScore * 1_500.0)
                    + $hubTransitBonus
                    - ($existingOnContract * 18_000.0)
                    - ($rivalsOnCorridor * 5_500.0)
                    - ($route['detour_distance_km'] * 8.0);

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestContract = $c;
                    $bestPricing = $pricing;
                    $bestOrig = $orig;
                    $bestDest = $dest;
                }
            }

            if (! $bestContract || ! $bestPricing) {
                continue;
            }

            try {
                $schedule = $this->flights->createRecurringSchedule(
                    $ai,
                    $bestContract,
                    $idle,
                    $bestPricing['eco_price'],
                    $bestPricing['biz_price'],
                    $bestPricing['vip_price'],
                    $bestPricing['general_cargo_rate'],
                    $bestPricing['express_cargo_rate'],
                    $this->chooseFuelReservePct($difficulty, $ctx->match->global_fuel_index),
                );

                // Departure Staggering: when scheduling a 2nd+ aircraft on the same corridor, stagger
                // next_departure_at by +12..18 game minutes (and >= 12s real tick separation) to prevent
                // self-inflicted same-tick TCAS II RA alerts!
                if ($bestOrig && $bestDest) {
                    $sameCorridorOwnCount = 0;
                    foreach ($ctx->corridorSchedules($bestOrig->id, $bestDest->id) as $existingSc) {
                        if ($existingSc->airline_id === $ai->id && $existingSc->id !== $schedule->id) {
                            $sameCorridorOwnCount++;
                        }
                    }
                    if ($sameCorridorOwnCount > 0) {
                        $staggerGameMins = random_int(12, 18) * $sameCorridorOwnCount;
                        $effectiveScale = max(1.0, (float) $ctx->match->effectiveTimeScale());
                        $staggerRealSec = max(
                            12 * $sameCorridorOwnCount,
                            (int) round(($staggerGameMins * 60.0) / $effectiveScale)
                        );
                        $baseDep = $schedule->next_departure_at ?? now()->addSeconds(12);
                        $schedule->update(['next_departure_at' => $baseDep->copy()->addSeconds($staggerRealSec)]);
                    }
                }

                $idle->status = AirlineAirplaneStatusEnum::SCHEDULED;
                $ctx->recordNewSchedule($schedule);

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'create_recurring_schedule',
                    'contract_id' => $bestContract->id,
                    'aircraft_id' => $idle->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    /**
     * Dispatches a physical Ferry Flight when an idle aircraft is stranded away from its home hub,
     * pre-checking airspace blockades, range, runways & ILS visibility to prevent runtime warnings.
     */
    private function tryFerryStrandedAircraft(MatchAiContext $ctx, Airline $ai): bool
    {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home?->airport || $ctx->isAirportUnderNotam($home->id) || $home->isUnderStorm()) {
            return false;
        }

        $homeMetar = $ctx->metarFor($home->airport->iata_code);
        if ((int) ($homeMetar['visibility_m'] ?? 10000) < $home->minVisibilityMeters()) {
            return false;
        }

        $zones = null;

        foreach ($ctx->fleetFor($ai->id) as $plane) {
            if ($plane->status !== AirlineAirplaneStatusEnum::IDLE
                || $plane->condition < 42.0
                || $plane->current_match_airport_id === $home->id
                || $plane->isGroundedAtDiversion()) {
                continue;
            }

            $curAp = $plane->currentAirport ?? $ctx->matchAirports->get($plane->current_match_airport_id);
            if (! $curAp?->airport || $ctx->isAirportUnderNotam($curAp->id) || $curAp->isUnderStorm()) {
                continue;
            }

            $curMetar = $ctx->metarFor($curAp->airport->iata_code);
            if ((int) ($curMetar['visibility_m'] ?? 10000) < $curAp->minVisibilityMeters()) {
                continue;
            }

            if ($plane->airplane) {
                if (! $this->aircraftFitsRunways($ctx, $plane->airplane, $curAp, $home)) {
                    continue;
                }
                $zones ??= $ctx->noFlyZonesFor($ai->id, fn () => $this->airspace->activeNoFlyZonesForAirline($ctx->match, $ai));
                $route = $this->airspace->planRoute($ctx->match, $ai, $curAp, $home, $plane->airplane, $zones);
                if ($route['path_blocked'] || ! $route['within_range']) {
                    continue;
                }
            }

            try {
                $this->flights->dispatchFerryFlight($ai, $plane, $home);
                $plane->status = AirlineAirplaneStatusEnum::FLYING;

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'dispatch_ferry_stranded',
                    'aircraft_id' => $plane->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    /**
     * Proposes new NPV-ranked bilateral or neutral route contracts:
     * - Mode-specific home slot checks (`availableCargoSlots`/`availablePaxSlots`) BEFORE setting `$wantsReciprocal = true`!
     * - When current fleet cannot reach any hub (e.g. SYD/GRU with 5,570km B737-700, or CARGO_BARON before acquiring freighter),
     *   evaluates reachable target hubs using affordable catalog aircraft range so deadlocks never occur!
     * - Enforces strict 2-mode rights and zero revenue share.
     */
    private function tryProposeNewContract(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home || ! $home->airport) {
            return false;
        }

        $fleet = $ctx->fleetFor($ai->id);
        $hasCargoFleet = false;
        $hasPaxFleet = false;
        $playableMinRange = 14000;
        $playableMaxRange = 0;

        foreach ($fleet as $p) {
            if ($p->canCarryCargo()) {
                $hasCargoFleet = true;
            } else {
                $hasPaxFleet = true;
            }
        }

        $desiredMode = $persona->isPureCargo()
            ? FlightModeEnum::CARGO
            : ($hasPaxFleet ? FlightModeEnum::PASSENGER : FlightModeEnum::CARGO);

        $minDistToAnyHub = $this->minHubDistanceFrom($ctx, $home);

        // Compute range ONLY from fleet aircraft matching desiredMode that can actually reach at least one hub!
        foreach ($fleet as $p) {
            if (! $p->airplane || $p->effectiveFlightMode() !== $desiredMode) {
                continue;
            }
            if (! $this->canAircraftReachAnyHub($ctx, $p->airplane, $home)) {
                continue;
            }
            $r = (int) $p->airplane->range_km;
            $playableMinRange = min($playableMinRange, $r);
            $playableMaxRange = max($playableMaxRange, $r);
        }

        $activeOrPendingCount = $ctx->totalContractCountByAirline[$ai->id] ?? 0;
        $desiredContracts = min(max(3, $home->max_slots + 2), max(2, count($fleet) + 2));
        $neutralBasePrice = (int) config('game.neutral_airport.contract_price', 350_000);
        if ($activeOrPendingCount >= $desiredContracts || $ai->balanceInt < ($neutralBasePrice + 1_000_000)) {
            return false;
        }

        // Determine strict 2-mode contract rights UP FRONT so mode-specific slot checks are exact!
        $passengerRights = $persona->wantsPassengerRights();
        $cargoRights = $persona->wantsCargoRights($hasCargoFleet);
        if (! $passengerRights && ! $cargoRights) {
            $cargoRights = true;
        }

        // Strict mode-specific home hub slot check BEFORE deciding reciprocal!
        $homeHasModeSlots = $this->airportHasModeSlots($home, $passengerRights, $cargoRights);

        $connectedIds = $ctx->connectedAirportIdsByAirline[$ai->id] ?? [];
        $hasAnyActive = ! empty($ctx->activeContractsFor($ai->id));
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $relations = is_array($memory['relations'] ?? null) ? $memory['relations'] : [];

        // Representative aircraft for NPV & runway length validation (strict mode + reachable check!)
        $sampleAc = null;
        foreach ($fleet as $p) {
            if ($p->airplane && $p->effectiveFlightMode() === $desiredMode && $this->canAircraftReachAnyHub($ctx, $p->airplane, $home)) {
                $sampleAc = $p;
                break;
            }
        }
        $sampleMatchesMode = $sampleAc !== null;
        $sampleCatalogModel = $sampleAc?->airplane;

        $maxRange = $playableMaxRange;
        $minRange = $playableMinRange;

        $usingCatalogFallback = false;

        // Deadlock breaker for SYD/GRU (5,570km starter vs 6,306/7,685km nearest hub) and CARGO_BARON without freighter yet:
        // evaluate target hubs reachable by affordable catalog aircraft (buyable or Pro+ leasable)!
        if ($maxRange <= 0) {
            $affordableCatalog = $this->findAffordableCatalogSample($ctx, $ai, $home, $difficulty, $persona, $desiredMode, $minDistToAnyHub);
            if (! $affordableCatalog) {
                return false;
            }
            $sampleCatalogModel = $affordableCatalog;
            $maxRange = (int) $affordableCatalog->range_km;
            $minRange = min(2000, $maxRange);
            $usingCatalogFallback = true;
        }

        $minDist = $minRange < 2800 ? 450 : 600;

        $scored = [];
        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || isset($connectedIds[$ma->id]) || ! $ma->airport) {
                continue;
            }
            if ($ctx->isAirportUnderNotam($ma->id)) {
                continue;
            }
            if (! $this->airportHasModeSlots($ma, $passengerRights, $cargoRights)) {
                continue;
            }
            if ($ctx->isExclusiveBlockedFor($ai->id, $home->id, $ma->id)) {
                continue;
            }
            if ($ma->owner_airline_id && $ctx->isSanctionedBetween($ai->id, $ma->owner_airline_id)) {
                continue;
            }

            // Never propose reciprocal if home hub lacks mode-specific (pax/cargo) slots!
            $wantsReciprocal = ! $ma->isNeutral() && $homeHasModeSlots;
            $dist = $this->geo->distanceKm($home->airport, $ma->airport);
            if ($dist < $minDist || $dist > $maxRange) {
                continue;
            }

            if ($sampleCatalogModel) {
                if (! $this->aircraftFitsRunways($ctx, $sampleCatalogModel, $home, $ma)) {
                    continue;
                }
                $icaoFuel = $this->geo->estimateIcaoFuelRequirementKg($sampleCatalogModel, (float) $dist);
                if ($icaoFuel['total_required_kg'] > (int) $sampleCatalogModel->max_fuel_kg) {
                    continue;
                }
            }

            // Compute NPV-driven route attractiveness score
            $demandMult = $this->corridorDemandBonus($ctx, $home, $ma, $desiredMode);
            $rivals = $ctx->competitorCountOnCorridor($ai->id, $home->id, $ma->id, $desiredMode->value);
            $idealDistBonus = ($dist >= 1200 && $dist <= ($maxRange * 0.85)) ? 1.18 : 0.92;
            $tariffCostPenalty = ((int) $ma->default_landing_fee_per_ton * 18.0)
                + ($desiredMode === FlightModeEnum::CARGO
                    ? ((int) $ma->cargo_handling_fee * 4.5)
                    : ((int) $ma->pax_terminal_fee * 12.0));

            $npvScore = ($demandMult * 4000.0 * $idealDistBonus)
                - ($rivals * 850.0)
                - $tariffCostPenalty;

            // When breaking a SYD/GRU starter deadlock via catalog range, favor nearest reachable hubs first
            // so the airline's first acquired long-range plane immediately flies its initial contract!
            if ($usingCatalogFallback && $dist <= ($minDistToAnyHub + 2500)) {
                $npvScore += 2200.0;
            }

            // HUB_MASTER actively seeks opposing geographic directions to synthesize 1-stop transit pairs!
            if ($persona === AiPersonaEnum::HUB_MASTER) {
                $npvScore += $this->hubSpokeSynergyBonus($ctx, $ai, $home, $ma) / 8.0;
            }

            // Relation & Alliance diplomacy weighting
            if ($ma->owner_airline_id) {
                $rel = (int) ($relations[$ma->owner_airline_id] ?? 0);
                $npvScore += $rel * 12.0;
                $owner = $ma->ownerAirline;
                if ($owner && $ai->alliance_id && $owner->alliance_id === $ai->alliance_id) {
                    $npvScore += 1800.0;
                }
                // Give human player's hub an engagement nudge once AI already has 1 active route
                if ($hasAnyActive && $owner && ! $owner->is_ai && $rel >= -20) {
                    $npvScore += 1100.0;
                }
            } elseif (! $hasAnyActive) {
                // First route prefers instant neutral airport approval so fleet gets airborne immediately!
                $npvScore += 2600.0;
            }

            $scored[] = [
                'airport' => $ma,
                'dist' => $dist,
                'score' => $npvScore,
                'reciprocal' => $wantsReciprocal,
            ];
        }

        if (empty($scored)) {
            return false;
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        // Refine top finalists with full previewScheduleEconomics() NPV check (saves ~35 SQL queries per AI!)
        $previewLimit = $difficulty->canUseAggressiveRepricing() ? 2 : 1;
        $topSlice = array_slice($scored, 0, min(3, count($scored)));
        if ($sampleAc && $sampleMatchesMode) {
            foreach (array_slice($topSlice, 0, $previewLimit, true) as $idx => $entry) {
                $pricing = $this->buildInitialSchedulePricing((int) $entry['dist'], $sampleAc, $persona, $difficulty, $ctx->match->global_fuel_index);
                $econ = $this->callPreviewScheduleEconomics($ctx->match, $ai, $sampleAc, $home, $entry['airport'], $pricing, null);
                $topSlice[$idx]['score'] += ((float) ($econ['est_net_profit'] ?? 0)) / 18.0;
            }
            usort($topSlice, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        }

        $picked = $difficulty === AiDifficultyEnum::GRANDMASTER ? $topSlice[0] : $topSlice[array_rand($topSlice)];

        /** @var MatchAirport $target */
        $target = $picked['airport'];
        if (! $this->airportHasModeSlots($target, $passengerRights, $cargoRights)) {
            return false;
        }

        $reciprocal = (bool) $picked['reciprocal']
            && $this->airportHasModeSlots($home, $passengerRights, $cargoRights);

        $price = $target->isNeutral()
            ? $neutralBasePrice
            : (int) (round((random_int(26, 44) * 10_000)));
        if ($ai->balanceInt < ($price + 750_000)) {
            return false;
        }

        $g = config('game.guardrails', []);
        $minLanding = (int) ($g['landing_fee_min_per_ton'] ?? 8);
        $maxLanding = (int) ($g['landing_fee_max_per_ton'] ?? 32);
        $landing = max($minLanding, min($maxLanding, (int) ($target->default_landing_fee_per_ton ?: 14)));

        $discountPct = ($persona === AiPersonaEnum::SHREWD_DIPLOMAT && ! $target->isNeutral())
            ? 8.0
            : 0.0;

        $relation = $target->owner_airline_id ? (int) ($relations[$target->owner_airline_id] ?? 0) : 0;
        $note = $this->dialogue->buildProposalNote($ai, $target->airport->city_fa, $price, $discountPct, $reciprocal, [
            'landing_fee' => $landing,
            'passenger_rights' => $passengerRights,
            'cargo_rights' => $cargoRights,
            'discount_pct' => $discountPct,
            'relation' => $relation,
        ]);

        try {
            $created = $this->callProposeContract(
                proposer: $ai,
                destinationAirport: $target,
                contractPrice: $price,
                landingFeePerTon: $landing,
                isExclusive: false,
                isReciprocal: $reciprocal,
                durationGameDays: 60,
                notes: $note,
                passengerRights: $passengerRights,
                cargoRights: $cargoRights,
                discountPct: $discountPct,
            );
            $ctx->recordNewContract($created);
            if ($target->isNeutral()) {
                $target->used_pax_slots = (int) $target->used_pax_slots + ($passengerRights ? 1 : 0);
                $target->used_cargo_slots = (int) $target->used_cargo_slots + ($cargoRights ? 1 : 0);
                $target->used_slots = max((int) $target->used_slots + ($passengerRights ? 1 : 0) + ($cargoRights ? 1 : 0), (int) $target->used_pax_slots + (int) $target->used_cargo_slots);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $ctx->match->id,
                'airline_id' => $ai->id,
                'action' => 'propose_new_contract',
                'target_airport_id' => $target->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Bidirectional Multi-Class Dynamic Pricing + Chronic Loss-Making Schedule Pruning:
     * - Raises prices (+4%..+12%) when recent LF > 88%, monopolized (> 75% LF), or fuel spikes (>= 1.25x).
     * - Cuts prices (-4%..-10%) when recent LF < 55% or undercut by rivals.
     * - Operates across Eco/Biz/VIP (Passenger schedules) AND Gen/Exp Cargo (Cargo schedules).
     * - Pauses & frees aircraft on chronically loss-making routes (>= 3 consecutive losing flights).
     */
    private function tryDynamicReprice(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $mySchedules = $ctx->schedulesFor($ai->id);
        if (empty($mySchedules)) {
            return false;
        }

        $fuelIdx = (float) $ctx->match->global_fuel_index;
        $fuelSurchargeActive = $fuelIdx >= 1.25;
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $lossStreaks = is_array($memory['schedule_loss_streaks'] ?? null) ? $memory['schedule_loss_streaks'] : [];

        foreach ($mySchedules as $schedule) {
            $orig = $schedule->outboundOrigin ?? $ctx->matchAirports->get($schedule->outbound_origin_id);
            $dest = $schedule->outboundDestination ?? $ctx->matchAirports->get($schedule->outbound_destination_id);
            if (! $orig?->airport || ! $dest?->airport) {
                continue;
            }

            $recentFlights = $ctx->recentFlightsBySchedule[$schedule->id] ?? [];
            $isCargo = $schedule->isCargo();

            // 1. Check chronic loss-making route pruning
            if ($difficulty->canReassignLosingRoutes() && count($recentFlights) >= 3) {
                $consecutiveLosses = 0;
                foreach ($recentFlights as $rf) {
                    if ((int) $rf->net_profit < 0) {
                        $consecutiveLosses++;
                    } else {
                        break;
                    }
                }
                $lossStreaks[$schedule->id] = $consecutiveLosses;

                if ($consecutiveLosses >= 3) {
                    try {
                        $this->flights->stopSchedule($ai->fresh(), $schedule);
                        $memory['schedule_loss_streaks'] = $lossStreaks;
                        $ai->update(['ai_memory' => $memory]);
                        $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'route_paused_loss', [
                            'route' => $orig->airport->iata_code.'-'.$dest->airport->iata_code,
                        ]);

                        return true;
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $ctx->match->id,
                            'airline_id' => $ai->id,
                            'action' => 'stop_losing_schedule',
                            'schedule_id' => $schedule->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $dist = $this->geo->distanceKm($orig->airport, $dest->airport);
            $ref = $this->geo->referencePrices($dist);

            // Rivals on same corridor & same flight mode
            $rivals = array_values(array_filter(
                $ctx->corridorSchedules($orig->id, $dest->id),
                static fn (FlightSchedule $s): bool => $s->airline_id !== $ai->id && $s->isCargo() === $isCargo
            ));
            $isMonopoly = empty($rivals);

            // Compute average recent load factor on this schedule
            $avgLf = $this->computeRecentScheduleLoadFactor($schedule, $recentFlights);
            $direction = null;

            $newEco = (float) $schedule->eco_price;
            $newBiz = (float) $schedule->biz_price;
            $newVip = (float) $schedule->vip_price;
            $newGen = (float) $schedule->general_cargo_rate_per_kg;
            $newExp = (float) $schedule->express_cargo_rate_per_kg;
            $changed = false;
            $undercutRivalId = null;

            if ($isCargo) {
                $newEco = 0.0;
                $newBiz = 0.0;
                $newVip = 0.0;

                $minRivalGen = ! $isMonopoly ? min(array_map(static fn (FlightSchedule $s): float => (float) $s->general_cargo_rate_per_kg, $rivals)) : null;
                $minRivalExp = ! $isMonopoly ? min(array_map(static fn (FlightSchedule $s): float => (float) $s->express_cargo_rate_per_kg, $rivals)) : null;

                $genCap = $ref['general_cargo'] * (float) config('game.competition.segments.general_cargo.max_price_ratio', 1.30) * 0.96;
                $expCap = $ref['express_cargo'] * (float) config('game.competition.segments.express_cargo.max_price_ratio', 1.85) * 0.95;
                $genFloor = $ref['general_cargo'] * ($persona === AiPersonaEnum::CARGO_BARON ? 0.80 : 0.86);
                $expFloor = $ref['express_cargo'] * ($persona === AiPersonaEnum::CARGO_BARON ? 0.82 : 0.88);

                if (($avgLf !== null && $avgLf > 0.88) || ($isMonopoly && ($avgLf === null || $avgLf > 0.75)) || $fuelSurchargeActive) {
                    $bump = $fuelSurchargeActive ? 1.07 : 1.06;
                    $candGen = round(min($genCap, max($genFloor, $newGen * $bump)), 2);
                    $candExp = round(min($expCap, max($expFloor, $newExp * $bump)), 2);
                    if (abs($candGen - $newGen) >= 0.06 || abs($candExp - $newExp) >= 0.12) {
                        $newGen = $candGen;
                        $newExp = $candExp;
                        $changed = true;
                        $direction = 'up';
                    }
                } elseif (($avgLf !== null && $avgLf < 0.55) || ($minRivalGen !== null && $minRivalGen > 0 && $minRivalGen < $newGen * 0.94)) {
                    $targetGen = $minRivalGen !== null && $minRivalGen < $newGen ? $minRivalGen * 0.97 : $newGen * 0.93;
                    $targetExp = $minRivalExp !== null && $minRivalExp < $newExp ? $minRivalExp * 0.97 : $newExp * 0.94;
                    $candGen = round(max($genFloor, $targetGen), 2);
                    $candExp = round(max($expFloor, $targetExp), 2);
                    if (abs($candGen - $newGen) >= 0.06 || abs($candExp - $newExp) >= 0.12) {
                        $newGen = $candGen;
                        $newExp = $candExp;
                        $changed = true;
                        $direction = 'down';
                        $undercutRivalId = ! empty($rivals) ? $rivals[0]->airline_id : null;
                    }
                }
            } else {
                // PASSENGER multi-class bidirectional repricing (Eco + Biz + VIP, zero cargo rates!)
                $newGen = 0.0;
                $newExp = 0.0;

                $ecoCap = $ref['economy'] * (float) config('game.competition.segments.economy.max_price_ratio', 1.35) * 0.96;
                $bizCap = $ref['business'] * (float) config('game.competition.segments.business.max_price_ratio', 1.60) * 0.95;
                $vipCap = $ref['vip'] * (float) config('game.competition.segments.vip.max_price_ratio', 2.20) * 0.92;

                $ecoFloor = $ref['economy'] * ($persona === AiPersonaEnum::LCC_SHARK ? 0.78 : 0.86);
                $bizFloor = $ref['business'] * ($persona === AiPersonaEnum::LUXURY_FLAGSHIP ? 0.95 : 0.86);
                $vipFloor = $ref['vip'] * ($persona === AiPersonaEnum::LUXURY_FLAGSHIP ? 0.98 : 0.88);

                $minRivalEco = ! $isMonopoly
                    ? min(array_filter(array_map(static fn (FlightSchedule $s): float => (float) $s->eco_price, $rivals), static fn (float $v): bool => $v > 0) ?: [INF])
                    : null;
                $minRivalBiz = ! $isMonopoly
                    ? min(array_filter(array_map(static fn (FlightSchedule $s): float => (float) $s->biz_price, $rivals), static fn (float $v): bool => $v > 0) ?: [INF])
                    : null;
                $minRivalVip = ! $isMonopoly
                    ? min(array_filter(array_map(static fn (FlightSchedule $s): float => (float) $s->vip_price, $rivals), static fn (float $v): bool => $v > 0) ?: [INF])
                    : null;

                if (($avgLf !== null && $avgLf > 0.88) || ($isMonopoly && $avgLf !== null && $avgLf > 0.76) || $fuelSurchargeActive) {
                    $bump = ($avgLf !== null && $avgLf > 0.92) ? 1.08 : 1.055;
                    $candEco = $newEco > 0 ? round(min($ecoCap, max($ecoFloor, $newEco * $bump))) : 0.0;
                    $candBiz = $newBiz > 0 ? round(min($bizCap, max($bizFloor, $newBiz * $bump))) : 0.0;
                    $candVip = $newVip > 0 ? round(min($vipCap, max($vipFloor, $newVip * ($bump + 0.01)))) : 0.0;

                    if (abs($candEco - $newEco) >= 8 || abs($candBiz - $newBiz) >= 15 || abs($candVip - $newVip) >= 30) {
                        $newEco = $candEco;
                        $newBiz = $candBiz;
                        $newVip = $candVip;
                        $changed = true;
                        $direction = 'up';
                    }
                } elseif (
                    ($avgLf !== null && $avgLf < 0.55)
                    || ($difficulty->canUseAggressiveRepricing() && (
                        ($minRivalEco !== null && $minRivalEco < INF && $newEco > 0 && $minRivalEco < $newEco * 0.94)
                        || ($minRivalBiz !== null && $minRivalBiz < INF && $newBiz > 0 && $minRivalBiz < $newBiz * 0.94)
                        || ($minRivalVip !== null && $minRivalVip < INF && $newVip > 0 && $minRivalVip < $newVip * 0.94)
                    ))
                ) {
                    $candEco = $newEco > 0
                        ? round(max($ecoFloor, ($minRivalEco !== null && $minRivalEco < $newEco) ? $minRivalEco * 0.97 : $newEco * 0.92))
                        : 0.0;
                    $candBiz = $newBiz > 0
                        ? round(max($bizFloor, ($minRivalBiz !== null && $minRivalBiz < $newBiz) ? $minRivalBiz * 0.97 : $newBiz * 0.93))
                        : 0.0;
                    $candVip = $newVip > 0
                        ? round(max($vipFloor, ($minRivalVip !== null && $minRivalVip < $newVip) ? $minRivalVip * 0.97 : $newVip * 0.94))
                        : 0.0;

                    if (abs($candEco - $newEco) >= 8 || abs($candBiz - $newBiz) >= 15 || abs($candVip - $newVip) >= 30) {
                        $newEco = $candEco;
                        $newBiz = $candBiz;
                        $newVip = $candVip;
                        $changed = true;
                        $direction = 'down';
                        $undercutRivalId = ! empty($rivals) ? $rivals[0]->airline_id : null;
                    }
                }
            }

            if (! $changed) {
                continue;
            }

            try {
                $this->flights->updateSchedulePricing(
                    $ai,
                    $schedule,
                    $newEco,
                    $newBiz,
                    $newVip,
                    $newGen,
                    $newExp,
                );
                if ($undercutRivalId !== null) {
                    $this->adjustRelation($ai, $undercutRivalId, -8);
                }
                $this->dialogue->maybeEmitEventChatter($ctx->match, $ai, 'price_war', [
                    'route' => $orig->airport->iata_code.'-'.$dest->airport->iata_code,
                    'direction' => $direction,
                    'load_factor' => $avgLf,
                ]);

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'dynamic_reprice',
                    'schedule_id' => $schedule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    /**
     * Fleet Growth, P2F Conversion, Deadweight Liquidation & DSCR-Capped Leasing:
     * - Excludes unreachable aircraft (`range_km < minDistToAnyHub` or ICAO fuel impossible) from `$schedulableIdleAtHome`
     *   to permanently eliminate SYD & GRU geographic deadlocks!
     * - Removes legacy `min_runway_level` filter in favor of real meter runway checks (`requiredTakeoffRunwayM` / `requiredLandingRunwayM`).
     * - Enforces pure role categories (`CARGO_BARON` => `['cargo']` ONLY) and adds widebody fallback on isolated hubs (>6,500km).
     * - Requires positive projected `est_net_profit / duration_hours` (0-SQL exact economics on a real target route)
     *   and bans slow vintage/piston props (`speed_kmh < 450` or classic small props) on long routes (>1,200 km).
     * - Liquidates idle unreachable, unconvertible wrong-mode, or chronically losing stopped aircraft!
     * - Triggers P2F conversion for `CARGO_BARON` (Pro+/Elite/GM) when MRO >= L2 and holding a reachable P2F passenger aircraft.
     */
    private function tryGrowFleet(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? $ai->homeAirport;
        if (! $home || ! $home->airport) {
            return false;
        }

        $fleet = $ctx->fleetFor($ai->id);

        // 1. P2F Conversion for CARGO_BARON (Pro+/Elite/GM) when holding a reachable P2F-convertible idle passenger aircraft
        $canP2f = $difficulty->canUseP2fConversion() || ($persona->isPureCargo() && $difficulty === AiDifficultyEnum::PROFESSIONAL);
        if ($persona->isPureCargo()
            && $canP2f
            && $home->supportsP2fConversion()
            && method_exists($this->fleet, 'convertPassengerToFreighter')) {
            foreach ($fleet as $ac) {
                if ($ac->status === AirlineAirplaneStatusEnum::IDLE
                    && $ac->effectiveFlightMode() === FlightModeEnum::PASSENGER
                    && $ac->airplane?->isP2fConvertible()
                    && $ac->current_match_airport_id === $home->id
                    && $this->canAircraftReachAnyHub($ctx, $ac->airplane, $home)) {
                    $p2fCost = (int) $ac->airplane->p2f_conversion_cost;
                    if ($p2fCost > 0 && $ai->balanceInt >= ($p2fCost + 3_000_000)) {
                        try {
                            $this->fleet->convertPassengerToFreighter($ai->fresh(), $ac);
                            $ac->status = AirlineAirplaneStatusEnum::P2F_CONVERTING;
                            $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'p2f_completed');

                            return true;
                        } catch (\Throwable $e) {
                            Log::warning('AI action skipped', [
                                'match_id' => $ctx->match->id,
                                'airline_id' => $ai->id,
                                'action' => 'convert_p2f',
                                'aircraft_id' => $ac->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }
        }

        // 2. Liquidate idle deadweight (unreachable starter at SYD/GRU once >=2 owned, unconvertible wrong-mode,
        //    or stopped aircraft that repeatedly lost money!)
        if ($this->tryLiquidateDeadweightAircraft($ctx, $ai, $home, $difficulty, $persona)) {
            return true;
        }

        // 3. FIX PERMANENT GEOGRAPHIC & ROLE FLEET-GROWTH DEADLOCK:
        // Count ONLY schedulable idle aircraft at home hub that match this persona's flight mode
        // AND can actually reach at least one other world hub (range + runway meters + ICAO fuel)!
        $schedulableIdleAtHome = 0;
        $hasReachablePlayableAircraft = false;
        $hasPrivateJet = false;
        foreach ($fleet as $ac) {
            if ($ac->airplane?->isPrivateJet()) {
                $hasPrivateJet = true;
            }
            $matchesPersonaRole = ! $persona->isPureCargo() || $ac->canCarryCargo();
            $canReachAnyHub = $ac->airplane !== null && $this->canAircraftReachAnyHub($ctx, $ac->airplane, $home);
            if ($matchesPersonaRole && $canReachAnyHub) {
                $hasReachablePlayableAircraft = true;
            }
            if ($ac->status === AirlineAirplaneStatusEnum::IDLE
                && ! $ac->isGroundedAtDiversion()
                && $ac->current_match_airport_id === $home->id
                && $ac->condition >= 45.0
                && $matchesPersonaRole
                && $canReachAnyHub) {
                $schedulableIdleAtHome++;
            }
        }

        $activeContractsCount = count($ctx->activeContractsFor($ai->id));
        if ($schedulableIdleAtHome >= 2 || ($schedulableIdleAtHome >= 1 && $activeContractsCount === 0)) {
            return false;
        }

        $safetyReserve = $difficulty->fleetSafetyReserveUsd();
        // If airline has ZERO reachable playable aircraft & ZERO active schedules (e.g. SYD/GRU/CARGO_BARON start),
        // relax cash reserve so it can immediately break out of deadlock!
        $isDeadlockedStart = ! $hasReachablePlayableAircraft && empty($ctx->schedulesFor($ai->id));
        if ($isDeadlockedStart) {
            $safetyReserve = min($safetyReserve, 3_000_000);
        }

        $spendable = $ai->balanceInt - $safetyReserve;
        if ($spendable < 1_000_000) {
            return false;
        }

        $minDistToAnyHub = $this->minHubDistanceFrom($ctx, $home);
        $categories = $persona->preferredCategories();

        // Isolated long-haul hubs (SYD 6,306km, GRU 7,685km): ensure non-cargo personas like LCC_SHARK can also
        // acquire widebodies when nearest hub exceeds narrowbody sweet spot!
        if (! $persona->isPureCargo() && $minDistToAnyHub > 6500 && ! in_array('widebody', $categories, true)) {
            $categories[] = 'widebody';
        }

        // LUXURY_FLAGSHIP actively acquires at least 1 Private Jet (buy or lease) for VIP charters once established
        $seekingPrivateJet = $persona === AiPersonaEnum::LUXURY_FLAGSHIP
            && ! $hasPrivateJet
            && count($fleet) >= 2
            && ($spendable >= 14_000_000 || ($difficulty !== AiDifficultyEnum::AMATEUR && $spendable >= 1_500_000));
        if ($seekingPrivateJet) {
            $categories = ['private'];
        }

        $homeElevFt = (int) ($home->airport->elevation_ft ?? 0);
        $homeRunwayM = $home->runwayLengthM();
        $minRangeKm = max($minDistToAnyHub, in_array('regional', $categories, true) ? 900 : 1800);

        // Precompute reachable candidate destination hubs (O(20) in memory, real meters only — NO legacy min_runway_level!)
        $reachableHubs = [];
        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || ! $ma->airport) {
                continue;
            }
            $reachableHubs[] = [
                'airport' => $ma,
                'dist' => $this->geo->distanceKm($home->airport, $ma->airport),
                'runway_m' => $ma->runwayLengthM(),
                'elev_ft' => (int) ($ma->airport->elevation_ft ?? 0),
                'demand' => (float) ($ma->airport->demand_weight ?? 1.0),
            ];
        }

        // Filter static in-memory Airplane catalog (0 DB queries; real runway meters & ICAO fuel verified!)
        $catalog = MatchAiContext::airplaneCatalog()->filter(function (Airplane $ap) use (
            $categories,
            $minRangeKm,
            $homeElevFt,
            $homeRunwayM,
            $reachableHubs,
            $persona,
        ): bool {
            if (! in_array($ap->category->value, $categories, true)) {
                return false;
            }
            if ($persona->isPureCargo() && ! $ap->isCargoOnly()) {
                return false;
            }
            if ((int) $ap->range_km < $minRangeKm) {
                return false;
            }
            // Validate real runway length in meters at home hub (no legacy min_runway_level!)
            if ($ap->requiredTakeoffRunwayM($homeElevFt) > $homeRunwayM
                || $ap->requiredLandingRunwayM($homeElevFt) > $homeRunwayM) {
                return false;
            }

            // Ban slow WWII/piston props (< 450 km/h) or tiny classic/vintage props (< 50 seats) on long routes (> 1,200 km)
            $isProp = ($ap->icon_class === 'prop') || ((int) $ap->speed_kmh < 560);
            $isSlowVintageProp = (int) $ap->speed_kmh < 450
                || ($isProp && in_array($ap->era, [AirplaneEraEnum::VINTAGE, AirplaneEraEnum::CLASSIC], true) && (int) $ap->base_seats < 50);

            foreach ($reachableHubs as $h) {
                if ($h['dist'] > (int) $ap->range_km) {
                    continue;
                }
                if ($isSlowVintageProp && $h['dist'] > 1200) {
                    continue;
                }
                if ($ap->requiredTakeoffRunwayM($h['elev_ft']) > $h['runway_m']
                    || $ap->requiredLandingRunwayM($h['elev_ft']) > $h['runway_m']) {
                    continue;
                }
                $icaoFuel = $this->geo->estimateIcaoFuelRequirementKg($ap, (float) $h['dist']);
                if ($icaoFuel['total_required_kg'] <= (int) $ap->max_fuel_kg) {
                    return true;
                }
            }

            return false;
        });

        if ($catalog->isEmpty()) {
            return false;
        }

        // Pre-select best real target hub for profitability validation per model (active + pending contracts preferred!)
        $activeTargets = [];
        foreach ($ctx->openContracts as $c) {
            if ($c->proposer_airline_id !== $ai->id && ! ($c->target_airline_id === $ai->id && $c->is_reciprocal)) {
                continue;
            }
            if ($persona->isPureCargo() && ! $c->allowsCargo()) {
                continue;
            }
            if (! $persona->isPureCargo() && ! $c->allowsPassenger()) {
                continue;
            }
            $otherAp = $c->origin_match_airport_id === $home->id ? $c->destinationAirport : $c->originAirport;
            if ($otherAp?->airport && $otherAp->id !== $home->id) {
                $activeTargets[$otherAp->id] = [
                    'airport' => $otherAp,
                    'dist' => $this->geo->distanceKm($home->airport, $otherAp->airport),
                    'runway_m' => $otherAp->runwayLengthM(),
                    'elev_ft' => (int) ($otherAp->airport->elevation_ft ?? 0),
                    'demand' => (float) ($otherAp->airport->demand_weight ?? 1.0),
                ];
            }
        }

        $fuelIndex = (float) $ctx->match->global_fuel_index;
        $preferClassic = $fuelIndex <= 0.96 || ($persona === AiPersonaEnum::LCC_SHARK && $fuelIndex < 1.08);

        // Evaluate affordable BUY candidates with strict positive projected net_profit / duration_hours!
        $bestBuy = null;
        $bestBuyLayout = null;
        $bestBuyScore = -INF;

        foreach ([$preferClassic, ! $preferClassic] as $classicFlag) {
            $affordableModels = $catalog->filter(static function (Airplane $ap) use ($classicFlag, $spendable): bool {
                return (bool) $ap->is_used_market_only === $classicFlag
                    && (int) $ap->purchase_price <= $spendable;
            });

            foreach ($affordableModels as $ap) {
                $preferAllVip = $persona === AiPersonaEnum::LUXURY_FLAGSHIP && count($fleet) >= 2 && ! $ap->isPrivateJet() && $ap->category->supportsCabinConfig() && random_int(1, 100) <= 30;
                $layout = $persona->cabinLayoutForAirplane($ap, $preferAllVip);

                // Special case: Private Jet bought specifically for VIP charter market
                if ($seekingPrivateJet && $ap->isPrivateJet()) {
                    $score = (float) $ap->range_km * 10.0 + ((float) $ap->base_seats * 500.0) - ((float) $ap->fuel_burn_kg_per_km * 2000.0);
                    if ($score > $bestBuyScore) {
                        $bestBuyScore = $score;
                        $bestBuy = $ap;
                        $bestBuyLayout = $layout;
                    }

                    continue;
                }

                $econ = $this->evaluateCatalogCandidateEconomics(
                    $ctx,
                    $ai,
                    $ap,
                    $layout,
                    $home,
                    $activeTargets,
                    $reachableHubs,
                    $persona,
                    $difficulty
                );

                // STRICT PROFITABILITY GATE: never buy unprofitable vintage props or money-bleeding models!
                if (! $econ['feasible'] || $econ['est_net_profit'] <= 1_500 || $econ['net_per_hour'] <= 800.0) {
                    continue;
                }

                // Era quality multiplier: strongly favor modern & classic jets over vintage gas-guzzlers / slow props
                $eraMult = match ($ap->era) {
                    AirplaneEraEnum::MODERN => 1.25,
                    AirplaneEraEnum::CLASSIC => 1.00,
                    AirplaneEraEnum::SUPERSONIC => $persona === AiPersonaEnum::LUXURY_FLAGSHIP ? 1.15 : 0.90,
                    AirplaneEraEnum::VINTAGE => ((int) $ap->speed_kmh < 500) ? 0.35 : 0.72,
                };

                $capitalEfficiency = $econ['net_per_hour'] / max(1.0, sqrt(((float) $ap->purchase_price) / 15_000_000.0));
                $score = ($persona === AiPersonaEnum::LCC_SHARK ? $capitalEfficiency : $econ['net_per_hour']) * $eraMult;

                // Strongly prefer models that can immediately fly our active/pending contracts over uncontracted routes!
                if (! empty($activeTargets)) {
                    $score *= $econ['matches_contract'] ? 2.8 : 0.30;
                }

                if ($score > $bestBuyScore) {
                    $bestBuyScore = $score;
                    $bestBuy = $ap;
                    $bestBuyLayout = $layout;
                }
            }

            if ($bestBuy !== null) {
                break;
            }
        }

        if ($bestBuy && $bestBuyLayout) {
            try {
                $newPlane = $this->fleet->buyNewOrClassicFromMarket($ai, $bestBuy, $bestBuyLayout);
                $ctx->recordNewAircraft($newPlane);

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'buy_aircraft',
                    'airplane_slug' => $bestBuy->slug,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 4. Smart LRF Market Dry-Lease fallback with active lease cap + cash-flow DSCR cap (< 35% of hourly operating profit)!
        return $this->tryLeaseAircraft(
            $ctx,
            $ai,
            $home,
            $catalog,
            $activeTargets,
            $reachableHubs,
            $spendable,
            $difficulty,
            $persona,
            $activeContractsCount,
            $isDeadlockedStart,
        );
    }

    /**
     * DSCR-Capped & Contract-Capped Market Aircraft Leasing:
     * - Caps active leases to `min(max(2, activeContractsCount), max(2, ceil(max_slots * 0.75)))` (no 40-lease spam!).
     * - Enforces cash-flow Debt-Service Coverage Ratio: projected hourly lease payments < 35% of realized hourly operating profit!
     * - Requires positive projected net profit per hour AFTER subtracting hourly lease rate.
     *
     * @param  Collection<int, Airplane>  $catalog
     * @param  array<int, array<string, mixed>>  $activeTargets
     * @param  array<int, array<string, mixed>>  $reachableHubs
     */
    private function tryLeaseAircraft(
        MatchAiContext $ctx,
        Airline $ai,
        MatchAirport $home,
        Collection $catalog,
        array $activeTargets,
        array $reachableHubs,
        int $spendable,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
        int $activeContractsCount,
        bool $isDeadlockedStart = false,
    ): bool {
        if ($difficulty === AiDifficultyEnum::AMATEUR) {
            return false;
        }

        $activeLeaseCount = $ctx->activeLeaseCountFor($ai->id);
        $ownedCount = count($ctx->ownedFleetFor($ai->id));
        $maxLeases = min(
            max(2, $activeContractsCount),
            max(2, (int) floor($home->max_slots / 3)),
            $isDeadlockedStart ? 1 : max(1, $ownedCount)
        );
        if ($activeLeaseCount >= $maxLeases) {
            return false;
        }

        $currentHourlyLease = $ctx->hourlyLeaseCostFor($ai->id);
        $hourlyOperatingProfit = $this->estimateAirlineHourlyOperatingProfit($ctx, $ai);

        // Unless breaking a 0-playable-aircraft start deadlock on the very first lease, require realized positive operating cash flow!
        $allowFirstDeadlockLease = $isDeadlockedStart && $activeLeaseCount === 0;
        if (! $allowFirstDeadlockLease && $hourlyOperatingProfit <= 0.0) {
            return false;
        }

        $bestLeaseModel = null;
        $bestLeaseLayout = null;
        $bestLeaseScore = -INF;

        foreach ($catalog as $ap) {
            if ($ap->is_used_market_only) {
                continue;
            }
            $terms = $this->fleet->calculateLeaseTerms((int) $ap->purchase_price);
            if ($terms['deposit_amount'] > $spendable) {
                continue;
            }

            $layout = $persona->cabinLayoutForAirplane($ap);

            // Private Jets for LUXURY_FLAGSHIP VIP charter operations: gate by DSCR against realized profit!
            if ($persona === AiPersonaEnum::LUXURY_FLAGSHIP && $ap->isPrivateJet()) {
                $projectedHourlyLease = (float) ($currentHourlyLease + $terms['hourly_rate']);
                if ($hourlyOperatingProfit > 0.0 && $projectedHourlyLease < ($hourlyOperatingProfit * 0.35)) {
                    $pScore = (float) $ap->range_km * 10.0 + ((float) $ap->base_seats * 500.0) - ((float) $terms['hourly_rate'] * 5.0);
                    if ($pScore > $bestLeaseScore) {
                        $bestLeaseScore = $pScore;
                        $bestLeaseModel = $ap;
                        $bestLeaseLayout = $layout;
                    }
                }

                continue;
            }

            $econ = $this->evaluateCatalogCandidateEconomics(
                $ctx,
                $ai,
                $ap,
                $layout,
                $home,
                $activeTargets,
                $reachableHubs,
                $persona,
                $difficulty
            );

            if (! $econ['feasible'] || $econ['est_net_profit'] <= 2_000) {
                continue;
            }

            $netAfterLeasePerHr = $econ['net_per_hour'] - (float) $terms['hourly_rate'];
            if ($netAfterLeasePerHr <= 1_000.0) {
                continue;
            }

            // Cash-flow DSCR cap: total hourly lease payments MUST stay strictly below 35% of hourly operating profit
            // (and tighten to 25% once already holding >= 2 active leases)!
            $dscrCapRatio = $activeLeaseCount >= 2 ? 0.25 : 0.35;
            $projectedHourlyLease = (float) ($currentHourlyLease + $terms['hourly_rate']);
            $dscrBasisProfit = $allowFirstDeadlockLease
                ? $econ['net_per_hour']
                : $hourlyOperatingProfit;

            if ($projectedHourlyLease >= ($dscrBasisProfit * $dscrCapRatio)) {
                continue;
            }

            $leaseScore = $netAfterLeasePerHr * (! empty($activeTargets) ? ($econ['matches_contract'] ? 2.5 : 0.35) : 1.0);
            if ($leaseScore > $bestLeaseScore) {
                $bestLeaseScore = $leaseScore;
                $bestLeaseModel = $ap;
                $bestLeaseLayout = $layout;
            }
        }

        if (! $bestLeaseModel || ! $bestLeaseLayout) {
            return false;
        }

        try {
            $lease = $this->fleet->leaseFromMarket($ai, $bestLeaseModel, 30, $bestLeaseLayout);
            $ctx->recordNewLease($lease);
            if ($lease->airlineAirplane) {
                $ctx->recordNewAircraft($lease->airlineAirplane);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $ctx->match->id,
                'airline_id' => $ai->id,
                'action' => 'lease_aircraft',
                'airplane_slug' => $bestLeaseModel->slug,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Liquidates owned idle deadweight aircraft to recover cash:
     * 1. Unreachable starter/aircraft that cannot reach ANY hub from home (e.g. SYD/GRU B737-700 once 2nd plane owned).
     * 2. Unconvertible wrong-mode passenger starter held by CARGO_BARON (when Amateur or unreachable for P2F).
     * 3. Stopped idle aircraft (e.g. vintage props) that repeatedly lost money across recent flights.
     */
    private function tryLiquidateDeadweightAircraft(
        MatchAiContext $ctx,
        Airline $ai,
        MatchAirport $home,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $owned = $ctx->ownedFleetFor($ai->id);
        $ownedCount = count($owned);
        if ($ownedCount === 0) {
            return false;
        }

        $canP2f = $difficulty->canUseP2fConversion() || ($persona->isPureCargo() && $difficulty === AiDifficultyEnum::PROFESSIONAL);

        foreach ($owned as $ac) {
            if ($ac->operator_airline_id !== $ai->id
                || $ac->status !== AirlineAirplaneStatusEnum::IDLE
                || $ac->isGroundedAtDiversion()
                || ! $ac->airplane
                || $this->isLeasedAircraft($ac)) {
                continue;
            }

            // FleetManagementService::sellInstantToMarket() forbids selling the sole starter aircraft
            if ($ac->is_starter && $ownedCount <= 1) {
                continue;
            }

            $canReachAnyHub = $this->canAircraftReachAnyHub($ctx, $ac->airplane, $home);
            $shouldSell = false;

            if (! $canReachAnyHub) {
                $shouldSell = true;
            } elseif ($persona->isPureCargo() && $ac->effectiveFlightMode() !== FlightModeEnum::CARGO) {
                // Keep reachable P2F-convertible passenger starter if this AI will convert it via MRO L2; otherwise liquidate!
                if (! $canP2f || ! $ac->airplane->isP2fConvertible()) {
                    $shouldSell = true;
                }
            } else {
                // Liquidate stopped idle aircraft that repeatedly lost money
                $recentAcFlights = $ctx->recentFlightsByAircraft[$ac->id] ?? [];
                if (count($recentAcFlights) >= 2) {
                    $avgNet = array_sum(array_map(static fn (Flight $f): int => (int) $f->net_profit, $recentAcFlights)) / count($recentAcFlights);
                    if ($avgNet < 0) {
                        $shouldSell = true;
                    }
                } elseif (count($recentAcFlights) >= 1
                    && (int) $recentAcFlights[0]->net_profit < 0
                    && (int) $ac->airplane->speed_kmh < 450) {
                    $shouldSell = true;
                }
            }

            if (! $shouldSell) {
                continue;
            }

            try {
                $this->fleet->sellInstantToMarket($ai->fresh(), $ac);
                $ctx->removeAircraft($ac);

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'liquidate_deadweight_aircraft',
                    'aircraft_id' => $ac->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    private function isLeasedAircraft(AirlineAirplane $aircraft): bool
    {
        if ((int) $aircraft->purchase_value <= 0) {
            return true;
        }

        if ($aircraft->relationLoaded('activeLease')) {
            return $aircraft->activeLease !== null;
        }

        return $aircraft->activeLease()->exists();
    }

    /**
     * Proactive Runway/ATC & Slot Expansion Intelligence:
     * Upgrades runway_atc (6 -> 12 -> 20 -> 32 slots + ILS CAT I..IIIc) BEFORE buying excess aircraft
     * or losing lucrative incoming contracts. Uses O(1) slot stats from MatchAiContext!
     */
    private function tryUpgradeRunwayUrgently(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        bool $forceForIncomingContract = false,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? $ai->homeAirport;
        if (! $home || $home->runway_level >= 4) {
            return false;
        }

        $nextLvl = $home->runway_level + 1;
        $cost = (int) config("game.airport_modules.runway_atc.{$nextLvl}.cost", config("game.airport_modules.runway.{$nextLvl}.cost", 0));
        if ($cost <= 0) {
            return false;
        }

        // ROI Guard: never sink $28M-$55M into L3+ runway expansion with 0 active schedules (unless 100% slot-saturated
        // or forced by an incoming contract) or < 16h remaining game time!
        $remainingGameHours = $this->remainingMatchGameHours($ctx->match);
        $activeScheduleCount = count($ctx->schedulesFor($ai->id));
        if ($remainingGameHours < 16.0 && ! $forceForIncomingContract) {
            return false;
        }
        if ($nextLvl >= 3 && $activeScheduleCount === 0 && ! $forceForIncomingContract && $home->availableSlots() > 0) {
            return false;
        }

        $availSlots = $home->availableSlots();
        $liveStats = $ctx->liveSlotStats($home);
        $fleetCount = count($ctx->fleetFor($ai->id));
        $hasBlockedIncomingContract = $forceForIncomingContract
            || ($availSlots <= 0 && ! empty($ctx->pendingInboxFor($ai->id)));

        $isCongested = $liveStats['occupied'] >= max(1, $home->max_slots - 1);
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $modeSlotTight = $persona->isPureCargo()
            ? $home->availableCargoSlots() <= 0
            : $home->availablePaxSlots() <= 0;
        $needsSlotHeadroom = $availSlots <= 1
            || $modeSlotTight
            || $hasBlockedIncomingContract
            || $isCongested
            || ($difficulty !== AiDifficultyEnum::AMATEUR && $activeScheduleCount >= max(3, $home->max_slots - 1));

        if (! $needsSlotHeadroom) {
            return false;
        }

        $minReserve = $difficulty === AiDifficultyEnum::AMATEUR ? 2_000_000 : 1_000_000;
        $neededTotal = $cost + $minReserve;

        // Smart Expansion Loan for Professional+ AIs if cash is slightly short for urgent runway expansion
        if ($ai->balanceInt < $neededTotal && $difficulty !== AiDifficultyEnum::AMATEUR) {
            $ai->refresh();
            $shortfall = max(0, $neededTotal - $ai->balanceInt);
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $loanRoom = max(0, $maxCap - (int) $ai->loan_balance);
            if ($shortfall > 0 && $loanRoom >= $shortfall && $shortfall <= ($cost * 0.85)) {
                $borrow = min($loanRoom, (int) (ceil($shortfall / 100_000) * 100_000));
                $loanAmount = min($loanRoom, (int) (floor($borrow / 100_000) * 100_000));
                if ($loanAmount >= 50_000) {
                    try {
                        $this->finance->takeEmergencyLoan($ai->fresh(), $loanAmount);
                        $ai->refresh();
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $ctx->match->id,
                            'airline_id' => $ai->id,
                            'action' => 'runway_expansion_loan',
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        if ($ai->balanceInt < ($cost + 500_000)) {
            return false;
        }

        $modKey = $this->resolveUpgradeModuleKey('runway_atc');
        try {
            $upgraded = $this->airports->upgradeModule($ai, $home, $modKey);
            $ctx->recordAirportRefresh($upgraded);
            $this->dialogue->maybeEmitEventChatter($ctx->match, $ai, 'runway_expanded', [
                'slots' => (string) $upgraded->max_slots,
                'city' => $upgraded->airport?->city_fa ?? 'هاب ما',
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $ctx->match->id,
                'airline_id' => $ai->id,
                'action' => 'upgrade_runway_urgent',
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * ROI-Gated Hub Upgrades (4 real modules: runway_atc, passenger_terminal, cargo_terminal, mro_hangar):
     * - Never sinks capex when remaining match game hours < 24h (cannot amortize capex).
     * - Never sinks $28M-$55M into L3+ upgrades when airline has 0 active flights/schedules!
     * - Prioritizes `mro_hangar` L2 ahead of L3+ terminal/runway upgrades for `CARGO_BARON` owning a reachable
     *   P2F-convertible passenger aircraft so P2F conversion actually unlocks and executes!
     * - Skips irrelevant terminal types (`passenger_terminal` for CARGO_BARON; `cargo_terminal` without cargo fleet).
     */
    private function tryUpgradeAirport(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? $ai->homeAirport;
        if (! $home) {
            return false;
        }

        // ROI Horizon Gate: do not sink non-amortizable hub capex with < 24 game hours remaining
        $remainingGameHours = $this->remainingMatchGameHours($ctx->match);
        if ($remainingGameHours < 24.0) {
            return false;
        }

        $schedules = $ctx->schedulesFor($ai->id);
        $activeScheduleCount = count($schedules);
        $activeFlightCount = 0;
        foreach ($ctx->activeFlights as $fl) {
            if ($fl->airline_id === $ai->id) {
                $activeFlightCount++;
            }
        }
        $hasActiveOps = $activeScheduleCount > 0 || $activeFlightCount > 0;

        $fleet = $ctx->fleetFor($ai->id);
        $hasCargoFleet = false;
        foreach ($fleet as $p) {
            if ($p->canCarryCargo()) {
                $hasCargoFleet = true;
                break;
            }
        }

        $prioritizeP2fMro = $persona->isPureCargo()
            && $difficulty !== AiDifficultyEnum::AMATEUR
            && $home->effectiveMroLevel() < 2
            && $this->hasReachableP2fCandidate($ctx, $ai, $home);

        $modulesCfg = config('game.airport_modules', []);
        $colMap = [
            'runway_atc' => 'runway_level',
            'passenger_terminal' => 'passenger_terminal_level',
            'cargo_terminal' => 'cargo_terminal_level',
            'mro_hangar' => 'mro_level',
        ];

        $safetyBuffer = $difficulty->airportSafetyReserveUsd();

        foreach ($persona->airportUpgradeOrder($prioritizeP2fMro) as $modKey) {
            $col = $colMap[$modKey] ?? null;
            if (! $col) {
                continue;
            }
            $nextLvl = ((int) $home->{$col}) + 1;
            $cost = (int) ($modulesCfg[$modKey][$nextLvl]['cost'] ?? 0);
            if ($cost <= 0 || $nextLvl > 4) {
                continue;
            }

            // Never invest in passenger_terminal for pure CARGO_BARON or cargo_terminal without cargo strategy/fleet
            if ($modKey === 'passenger_terminal' && $persona->isPureCargo()) {
                continue;
            }
            if ($modKey === 'cargo_terminal' && ! $persona->isPureCargo() && ! $hasCargoFleet) {
                continue;
            }

            // Strict ROI Gate: NEVER sink L3+ ($22M-$55M) capex with 0 active flights/schedules!
            if ($nextLvl >= 3 && ! $hasActiveOps) {
                continue;
            }

            // For runway_atc L3+ ($28M/$55M): require genuine slot utilization & >= 2 active schedules & >= 36h remaining
            if ($modKey === 'runway_atc' && $nextLvl >= 3) {
                $slotUtilization = $home->max_slots > 0 ? ($home->used_slots / $home->max_slots) : 0.0;
                if ($activeScheduleCount < 2 || ($home->availableSlots() > 2 && $slotUtilization < 0.70) || $remainingGameHours < 36.0) {
                    continue;
                }
            }

            // For passenger/cargo terminals L2+: require active operations (except CARGO_BARON MRO L2 for P2F!)
            if (in_array($modKey, ['passenger_terminal', 'cargo_terminal'], true) && ! $hasActiveOps) {
                continue;
            }

            // For mro_hangar L3+: require meaningful fleet size to amortize discount
            if ($modKey === 'mro_hangar' && $nextLvl >= 3 && (count($fleet) < 4 || $activeScheduleCount < 2)) {
                continue;
            }

            // Prioritize MRO L2 for CARGO_BARON holding a P2F-convertible passenger aircraft with relaxed reserve!
            $isPriorityP2fMro = $modKey === 'mro_hangar' && $nextLvl === 2 && $prioritizeP2fMro;
            $effectiveBuffer = $isPriorityP2fMro ? min($safetyBuffer, 4_500_000) : $safetyBuffer;
            $urgentRunway = $modKey === 'runway_atc' && $hasActiveOps && $home->availableSlots() <= 1 && $ai->balanceInt >= ($cost + 1_000_000);

            if ($urgentRunway || $ai->balanceInt >= ($cost + $effectiveBuffer)) {
                $serviceKey = $this->resolveUpgradeModuleKey($modKey);
                try {
                    $upgraded = $this->airports->upgradeModule($ai, $home, $serviceKey);
                    $ctx->recordAirportRefresh($upgraded);

                    return true;
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => "upgrade_airport_{$modKey}",
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return false;
    }

    /**
     * Optimizes hub airport tariffs (landing, pax terminal, cargo handling, transit fees — zero revenue share!)
     * with a tightened, continuous demand/utilization/terminal-level response so Grandmaster & Pro actively tune tariffs.
     */
    private function tryOptimizeHubTariffs(
        MatchAiContext $ctx,
        Airline $ai,
        AiPersonaEnum $persona,
        Carbon $now,
        float $speedScale = 1.0,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home || (int) $ctx->match->game_clock_minutes < 45) {
            return false;
        }

        $cooldownSec = max(45, (int) round(180 / max(0.5, $speedScale)));
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        if (! empty($memory['last_tariff_tune_at'])) {
            try {
                if (Carbon::parse($memory['last_tariff_tune_at'])->diffInSeconds($now, false) < $cooldownSec) {
                    return false;
                }
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'parse_last_tariff_tune_at',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $base = $persona->preferredHubTariffs();
        $slotRatio = $home->max_slots > 0 ? ($home->used_slots / $home->max_slots) : 0.0;
        $liveRatio = (float) ($ctx->liveSlotStats($home)['ratio'] ?? 0.0);
        $utilization = max($slotRatio, $liveRatio * 0.85);

        // Tightened smooth utilization curve (eliminates the flat 0.30..0.78 deadband!)
        if ($utilization >= 0.65) {
            $factor = 1.08 + min(0.16, ($utilization - 0.65) * 0.45);
        } elseif ($utilization <= 0.42) {
            $factor = 0.86 + ($utilization * 0.16);
        } else {
            // Mid-band (0.42..0.65): subtle live response around 0.94..1.06
            $factor = 0.94 + (($utilization - 0.42) / 0.23) * 0.12;
        }

        // Terminal quality premium: upgraded pax/cargo terminals justify slightly higher service tariffs
        $paxTermBonus = 1.0 + max(0, ((int) $home->passenger_terminal_level) - 1) * 0.05;
        $cargoTermBonus = 1.0 + max(0, ((int) $home->cargo_terminal_level) - 1) * 0.05;

        // Fuel shock relief on landing fees to keep partner traffic flowing
        $fuelLandingAdj = (float) $ctx->match->global_fuel_index >= 1.20 ? 0.94 : 1.0;

        if ($persona === AiPersonaEnum::HUB_MASTER) {
            // Hub Master keeps transit & landing fees aggressively attractive to pull connecting traffic!
            $factor = min($factor, 0.94);
        }

        $g = config('game.guardrails', []);
        $targetTariffs = [
            'landing_fee_per_ton' => max((int) ($g['landing_fee_min_per_ton'] ?? 8), min((int) ($g['landing_fee_max_per_ton'] ?? 32), (int) round($base['landing_fee_per_ton'] * $factor * $fuelLandingAdj))),
            'pax_terminal_fee' => max((int) ($g['pax_terminal_fee_min'] ?? 12), min((int) ($g['pax_terminal_fee_max'] ?? 65), (int) round($base['pax_terminal_fee'] * $factor * $paxTermBonus))),
            'cargo_handling_fee' => max((int) ($g['cargo_handling_fee_min'] ?? 50), min((int) ($g['cargo_handling_fee_max'] ?? 190), (int) round($base['cargo_handling_fee'] * $factor * $cargoTermBonus))),
            'transit_fee_per_pax' => max((int) ($g['transit_fee_min_per_pax'] ?? 12), min((int) ($g['transit_fee_max_per_pax'] ?? 65), (int) round($base['transit_fee_per_pax'] * $factor))),
        ];

        $delta = abs($targetTariffs['landing_fee_per_ton'] - (int) $home->default_landing_fee_per_ton)
            + abs($targetTariffs['pax_terminal_fee'] - (int) $home->pax_terminal_fee)
            + abs($targetTariffs['cargo_handling_fee'] - (int) $home->cargo_handling_fee)
            + abs($targetTariffs['transit_fee_per_pax'] - (int) $home->default_transit_fee_per_pax);

        if ($delta < 2) {
            return false;
        }

        try {
            $updated = $this->callUpdateTariffs($ai, $home, $targetTariffs);
            $ctx->recordAirportRefresh($updated);
            $memory['last_tariff_tune_at'] = $now->toIso8601String();
            $ai->update(['ai_memory' => $memory]);
            $ai->ai_memory = $memory;

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $ctx->match->id,
                'airline_id' => $ai->id,
                'action' => 'optimize_hub_tariffs',
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Handles Alliances (accept invites, form alliance, recruit up to alliance_max_members=4),
     * Sanctions (tactical retaliation & early lift), diplomatic relations memory, and net-positive NOTAMs.
     */
    private function handleDiplomacy(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
        int $budget = 1,
    ): void {
        $match = $ctx->match;
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $relations = is_array($memory['relations'] ?? null) ? $memory['relations'] : [];

        // 1. Accept pending alliance invites if no active sanction/grudge
        $pendingInvite = $ctx->pendingAllianceInviteByAirline[$ai->id] ?? null;
        if ($budget > 0 && $pendingInvite && ! $ai->alliance_id) {
            $leader = $pendingInvite->alliance?->leader;
            $leaderRel = $leader ? (int) ($relations[$leader->id] ?? 0) : 0;
            if ($leader && ! $ctx->isSanctionedBetween($ai->id, $leader->id) && $leaderRel >= -25) {
                try {
                    $this->diplomacy->acceptAllianceInvite($ai->fresh(), $pendingInvite->alliance);
                    $ai->alliance_id = $pendingInvite->alliance_id;
                    $ctx->allianceActiveMemberCounts[$pendingInvite->alliance_id] = ($ctx->allianceActiveMemberCounts[$pendingInvite->alliance_id] ?? 1) + 1;
                    $this->adjustRelation($ai, $leader->id, 15);

                    return;
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $match->id,
                        'airline_id' => $ai->id,
                        'action' => 'accept_alliance_invite',
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // 2. If already an alliance leader with room (< alliance_max_members), keep recruiting friendly partners!
        $maxMembers = (int) config('game.diplomacy.alliance_max_members', 4);
        if ($budget > 0 && $ai->alliance_id) {
            $alliance = $ctx->alliances->get($ai->alliance_id);
            $activeCount = $ctx->allianceActiveMemberCounts[$ai->alliance_id] ?? 1;
            if ($alliance && $alliance->leader_airline_id === $ai->id && $activeCount < $maxMembers && random_int(1, 100) <= 45) {
                $candidate = $this->pickBestAllianceCandidate($ctx, $ai, $alliance->id, $relations);
                if ($candidate) {
                    try {
                        $this->diplomacy->inviteToAlliance($ai->fresh(), $alliance, $candidate);
                        $ctx->allianceInvolvedAirlineIds[$alliance->id][$candidate->id] = true;
                        $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'alliance_invite', [
                            'target_name' => $candidate->name,
                            'private_to_airline_id' => $candidate->id,
                        ]);

                        return;
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $match->id,
                            'airline_id' => $ai->id,
                            'action' => 'recruit_alliance_member',
                            'candidate_id' => $candidate->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // 3. Hub Master / Shrewd Diplomat forms a new alliance and invites top compatible candidate
        $allianceCreationCost = (int) config('game.diplomacy.alliance_creation_cost', 2_500_000);
        if ($budget > 0
            && ! $ai->alliance_id
            && in_array($persona, [AiPersonaEnum::HUB_MASTER, AiPersonaEnum::SHREWD_DIPLOMAT], true)
            && $ai->balanceInt > ($allianceCreationCost + 8_000_000)
            && $ctx->alliances->count() < 4
            && random_int(1, 100) <= 35) {
            try {
                $tags = ['SKY', 'STAR', 'APEX', 'AERO', 'NOVA', 'WING', 'ATLAS', 'ORBIT'];
                $usedTags = $ctx->alliances->pluck('tag')->all();
                $tag = collect($tags)->first(fn ($t) => ! in_array($t, $usedTags, true)) ?? strtoupper(substr((string) $ai->icao_code, 0, 3));
                $alliance = $this->diplomacy->createAlliance($ai->fresh(), "اتحاد {$ai->name}", $tag, 20.0);
                $ctx->alliances->put($alliance->id, $alliance);
                $ctx->allianceActiveMemberCounts[$alliance->id] = 1;
                $ctx->allianceInvolvedAirlineIds[$alliance->id][$ai->id] = true;

                $candidate = $this->pickBestAllianceCandidate($ctx, $ai, $alliance->id, $relations);
                if ($candidate) {
                    $this->diplomacy->inviteToAlliance($ai->fresh(), $alliance, $candidate);
                    $ctx->allianceInvolvedAirlineIds[$alliance->id][$candidate->id] = true;
                    $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'alliance_invite', [
                        'target_name' => $candidate->name,
                        'private_to_airline_id' => $candidate->id,
                    ]);
                }

                return;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $match->id,
                    'airline_id' => $ai->id,
                    'action' => 'create_alliance',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 4. Tactical Sanctions — reactive retaliation, proactive rivalry/price-war sanctions (Pro/Elite/GM) & early lift
        if ($difficulty !== AiDifficultyEnum::AMATEUR) {
            $incomingList = $ctx->sanctionsByTarget[$ai->id] ?? [];
            $incomingSanction = $incomingList[0] ?? null;

            if ($incomingSanction && $incomingSanction->imposer) {
                $this->adjustRelation($ai, $incomingSanction->imposer->id, -20);
                if (random_int(1, 100) <= ($difficulty->canUseTacticalSanctions() ? 50 : 30)) {
                    $quote = $this->diplomacy->quoteImposeSanction($ai, $incomingSanction->imposer);
                    if ($quote['can_impose'] && $ai->balanceInt > ($quote['total_cost'] + 6_000_000)) {
                        try {
                            $sanction = $this->diplomacy->imposeSanction($ai->fresh(), $incomingSanction->imposer, 'پاسخ متقابل به تحریم حریم هوایی');
                            $ctx->recordNewSanction($sanction);
                            $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'sanction_imposed', [
                                'target_name' => $incomingSanction->imposer->name,
                            ]);

                            return;
                        } catch (\Throwable $e) {
                            Log::warning('AI action skipped', [
                                'match_id' => $match->id,
                                'airline_id' => $ai->id,
                                'action' => 'retaliate_sanction',
                                'target_id' => $incomingSanction->imposer->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }

            $myList = $ctx->sanctionsByImposer[$ai->id] ?? [];
            $mySanction = $myList[0] ?? null;

            // Proactive Sanction against bitter rival (relation <= -35), direct price-war leader, or overflying top rival
            // (calibrated to real Grandmaster/Pro operating cash levels: reserve $1.8M above sanction cost!)
            $totalMatchSanctions = count($ctx->sanctionPairs);
            $maxMatchSanctions = $difficulty->canUseTacticalSanctions() ? 4 : 2;
            if (! $mySanction
                && $totalMatchSanctions < $maxMatchSanctions
                && (int) $match->game_clock_minutes >= 240
                && (float) $ai->diplomatic_score >= 55.0
                && $ai->balanceInt >= 4_500_000) {
                $proactivePick = $this->pickProactiveSanctionTarget($ctx, $ai, $relations);
                if ($proactivePick !== null) {
                    $triggerChance = $proactivePick['is_bitter']
                        ? ($difficulty->canUseTacticalSanctions() ? 32 : 16)
                        : ($difficulty->canUseTacticalSanctions() ? 18 : 10);
                    if (random_int(1, 100) <= $triggerChance) {
                        /** @var Airline $rival */
                        $rival = $proactivePick['target'];
                        $quote = $this->diplomacy->quoteImposeSanction($ai, $rival);
                        if ($quote['can_impose']
                            && (int) $quote['active_contracts_count'] <= 2
                            && $ai->balanceInt >= ($quote['total_cost'] + 1_800_000)) {
                            try {
                                $reason = $proactivePick['is_bitter']
                                    ? 'تنش شدید دیپلماتیک و مسدودسازی حریم هوایی علیه رقیب متخاصم'
                                    : 'پاسخ تاکتیکی به رقابت تهاجمی و مسدودسازی مسیرهای رقیب';
                                $sanction = $this->diplomacy->imposeSanction($ai->fresh(), $rival, $reason);
                                $ctx->recordNewSanction($sanction);
                                $this->adjustRelation($ai, $rival->id, -15);
                                $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'sanction_imposed', [
                                    'target_name' => $rival->name,
                                ]);

                                return;
                            } catch (\Throwable $e) {
                                Log::warning('AI action skipped', [
                                    'match_id' => $match->id,
                                    'airline_id' => $ai->id,
                                    'action' => 'proactive_sanction',
                                    'target_id' => $rival->id,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    }
                }
            }

            if ($mySanction && $mySanction->target && $ai->diplomatic_score < 62 && random_int(1, 100) <= 22) {
                $lq = $this->diplomacy->quoteLiftSanction($ai, $mySanction);
                if ($lq['can_lift'] && $lq['remaining_ratio'] <= 0.42 && $ai->balanceInt > ($lq['total_cost'] + 4_500_000)) {
                    try {
                        $this->diplomacy->liftSanction($ai->fresh(), $mySanction);
                        $this->adjustRelation($ai, $mySanction->target->id, 10);
                        $this->dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'sanction_lifted', [
                            'target_name' => $mySanction->target->name,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('AI action skipped', [
                            'match_id' => $match->id,
                            'airline_id' => $ai->id,
                            'action' => 'lift_sanction',
                            'sanction_id' => $mySanction->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // 5. Net-positive Tactical Sovereign NOTAM (evaluates overflying rival traffic separately from own departures!)
        $notamRollChance = match ($difficulty) {
            AiDifficultyEnum::AMATEUR => 0,
            AiDifficultyEnum::PROFESSIONAL => 8,
            AiDifficultyEnum::ELITE => 12,
            AiDifficultyEnum::GRANDMASTER => 15,
        };
        if ($notamRollChance > 0
            && (int) $match->game_clock_minutes >= 300
            && $ai->diplomatic_score >= 52
            && $ctx->activeNotamByIssuer($ai->id) === null
            && count($ctx->activeNotamsByAirportId) < 2
            && random_int(1, 100) <= $notamRollChance) {
            $this->maybeIssueTacticalNotam($ctx, $ai);
        }
    }

    /**
     * Issues a sovereign NOTAM ONLY when overflying rival traffic is significant AND own airborne inbound
     * disruption is minimal — evaluating overflying rival flights separately from own ground departures
     * so realistic tactical NOTAMs occur occasionally without self-harm!
     */
    private function maybeIssueTacticalNotam(MatchAiContext $ctx, Airline $ai): void
    {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home?->airport || isset($ctx->notamCooldownAirportIds[$home->id])) {
            return;
        }

        $iata = $home->airport->iata_code;
        $rivalOverflying = 0;
        $rivalTouchingHub = 0;
        $ownAirborneDisrupted = 0;
        $ownHubDepartures = 0;

        foreach ($ctx->activeFlights as $fl) {
            $isOwn = $fl->airline_id === $ai->id;
            $isAlly = ! $isOwn && $ai->alliance_id !== null
                && ($ctx->allAirlines->get($fl->airline_id)?->alliance_id === $ai->alliance_id);
            if ($isAlly) {
                continue;
            }

            $departsHome = $fl->origin_match_airport_id === $home->id
                && in_array($fl->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true);
            $inboundHome = $fl->destination_match_airport_id === $home->id && $fl->status->isActiveAirborne();
            $touchesHub = $fl->origin_match_airport_id === $home->id || $fl->destination_match_airport_id === $home->id;

            if ($isOwn) {
                if ($departsHome) {
                    $ownHubDepartures++;
                } elseif ($inboundHome) {
                    $ownAirborneDisrupted++;
                }

                continue;
            }

            if ($touchesHub && $fl->status->isActiveAirborne()) {
                $rivalTouchingHub++;
            } elseif (! $touchesHub && $fl->status->isActiveAirborne()) {
                $pos = $this->airspace->interpolateFlightPosition($fl);
                if ($this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $iata)) {
                    $rivalOverflying++;
                }
            }
        }

        // Net-positive overflight gate: require >= 2 overflying rival airborne flights, minimal own inbound
        // airborne disruption (<= 2 and strictly less than rival overflights), and avoid stalling a huge departure wave!
        $rivalTotal = $rivalOverflying + $rivalTouchingHub;
        if ($rivalOverflying < 2 || $ownAirborneDisrupted > 2 || $ownHubDepartures >= 3 || $rivalTotal < ($ownAirborneDisrupted + 2)) {
            return;
        }

        $quote = $this->notams->quoteIssueNotam($ai, 15);
        if (! $quote['can_issue'] || $ai->balanceInt < ($quote['total_cost'] + 1_500_000)) {
            return;
        }

        try {
            $reasonCode = random_int(0, 1) === 0 ? 'military_exercise' : 'security_emergency';
            $notam = $this->notams->issueNotam($ai->fresh(), 15, $reasonCode, 'بستن موقت حریم هوایی بر اساس دستورالعمل امنیتی پرواز');
            $ctx->activeNotamsByAirportId[$home->id] = $notam;
            $ctx->activeNotamsByIssuerId[$ai->id] = $notam;

            $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'notam_issued', [
                'country' => $home->airport->country_fa,
                'notam_code' => $notam->notam_code,
            ]);
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $ctx->match->id,
                'airline_id' => $ai->id,
                'action' => 'issue_tactical_notam',
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Cancels an active AI-issued NOTAM early once rival traffic has cleared and own operations are stalled.
     */
    private function maybeCancelUnneededNotam(MatchAiContext $ctx, Airline $ai): void
    {
        $notam = $ctx->activeNotamByIssuer($ai->id);
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $notam || ! $home?->airport || ! $notam->isCurrentlyActive()) {
            return;
        }

        // Wait at least 3 minutes real elapsed before considering early cancel
        if ($notam->starts_at && $notam->starts_at->diffInSeconds($ctx->now, false) < 180) {
            return;
        }

        $iata = $home->airport->iata_code;
        $rivalCrossing = 0;
        foreach ($ctx->activeFlights as $fl) {
            if ($fl->airline_id === $ai->id || ! $fl->status->isActiveAirborne()) {
                continue;
            }
            $pos = $this->airspace->interpolateFlightPosition($fl);
            if ($this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $iata)) {
                $rivalCrossing++;
            }
        }

        // Threat cleared while we have active schedules waiting at our own hub -> reopen early!
        $ownSchedules = count($ctx->schedulesFor($ai->id));
        if ($rivalCrossing === 0 && $ownSchedules > 0) {
            $cancelQuote = $this->notams->quoteCancelNotam($ai, $notam);
            if ($cancelQuote['can_cancel'] && $ai->balanceInt >= ($cancelQuote['cancel_fee'] + 2_000_000)) {
                try {
                    $this->notams->cancelNotam($ai->fresh(), $notam);
                    unset($ctx->activeNotamsByAirportId[$home->id], $ctx->activeNotamsByIssuerId[$ai->id]);
                    $this->dialogue->maybeEmitEventChatter($ctx->match, $ai->fresh(), 'notam_cancelled', [
                        'country' => $home->airport->country_fa,
                        'notam_code' => $notam->notam_code,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => 'cancel_notam_early',
                        'notam_id' => $notam->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // Economics, Geometry, Relations & Cross-Worker Signature Adapters
    // -------------------------------------------------------------------------

    /**
     * Validates real physical runway length in meters (with elevation density altitude + METAR surface factor)
     * — legacy `min_runway_level` check removed so long-range aircraft operate cleanly from 3,700m+ L1 hubs (SYD/GRU).
     */
    private function aircraftFitsRunways(MatchAiContext $ctx, Airplane $plane, ?MatchAirport $orig, ?MatchAirport $dest): bool
    {
        if (! $orig?->airport || ! $dest?->airport) {
            return false;
        }

        $origMetar = $ctx->metarFor($orig->airport->iata_code);
        $destMetar = $ctx->metarFor($dest->airport->iata_code);
        $origSurf = $this->surfaceMultiplier($origMetar);
        $destSurf = $this->surfaceMultiplier($destMetar);

        $origElev = (int) ($orig->airport->elevation_ft ?? 0);
        $destElev = (int) ($dest->airport->elevation_ft ?? 0);
        $origLen = $orig->runwayLengthM();
        $destLen = $dest->runwayLengthM();

        return $plane->requiredTakeoffRunwayM($origElev, $origSurf) <= $origLen
            && $plane->requiredLandingRunwayM($origElev, $origSurf) <= $origLen
            && $plane->requiredTakeoffRunwayM($destElev, $destSurf) <= $destLen
            && $plane->requiredLandingRunwayM($destElev, $destSurf) <= $destLen;
    }

    /**
     * Mirrors ContractNegotiationService::assertAirportHasModeSlots() strictly in O(1).
     */
    private function airportHasModeSlots(MatchAirport $airport, bool $paxRights, bool $cargoRights): bool
    {
        if ($paxRights && $airport->availablePaxSlots() < 1) {
            return false;
        }
        if ($cargoRights && $airport->availableCargoSlots() < 1) {
            return false;
        }
        $needed = ($paxRights ? 1 : 0) + ($cargoRights ? 1 : 0);

        return $airport->availableSlots() >= $needed;
    }

    /**
     * Minimum great-circle distance (km) from `$home` to any other world hub in this match.
     */
    private function minHubDistanceFrom(MatchAiContext $ctx, MatchAirport $home): int
    {
        if (! $home->airport) {
            return 1000;
        }

        $minDist = PHP_INT_MAX;
        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || ! $ma->airport) {
                continue;
            }
            $d = $this->geo->distanceKm($home->airport, $ma->airport);
            if ($d < $minDist) {
                $minDist = $d;
            }
        }

        return $minDist === PHP_INT_MAX ? 1000 : $minDist;
    }

    /**
     * Returns true iff `$plane` can physically reach & operate to at least one other world hub from `$home`
     * (checking distance <= range_km, physical runway meters at both ends, and ICAO fuel tank feasibility).
     */
    private function canAircraftReachAnyHub(MatchAiContext $ctx, Airplane $plane, MatchAirport $home): bool
    {
        if (! $home->airport) {
            return false;
        }

        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || ! $ma->airport) {
                continue;
            }
            $dist = $this->geo->distanceKm($home->airport, $ma->airport);
            if ($dist > (int) $plane->range_km) {
                continue;
            }
            if (! $this->aircraftFitsRunways($ctx, $plane, $home, $ma)) {
                continue;
            }
            $icaoFuel = $this->geo->estimateIcaoFuelRequirementKg($plane, (float) $dist);
            if ($icaoFuel['total_required_kg'] <= (int) $plane->max_fuel_kg) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finds the best affordable catalog aircraft (buyable or Pro+ leasable) that can reach at least one world hub
     * from `$home` in `$desiredMode`, breaking SYD/GRU & CARGO_BARON starter contract-proposal deadlocks.
     */
    private function findAffordableCatalogSample(
        MatchAiContext $ctx,
        Airline $ai,
        MatchAirport $home,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
        FlightModeEnum $desiredMode,
        int $minDistToAnyHub,
    ): ?Airplane {
        $categories = $desiredMode === FlightModeEnum::CARGO
            ? ['cargo']
            : $persona->preferredCategories();
        if ($desiredMode !== FlightModeEnum::CARGO && $minDistToAnyHub > 6500 && ! in_array('widebody', $categories, true)) {
            $categories[] = 'widebody';
        }

        $cash = $ai->balanceInt;
        $allowLease = $difficulty !== AiDifficultyEnum::AMATEUR;
        $best = null;
        $bestRange = 0;

        foreach (MatchAiContext::airplaneCatalog() as $ap) {
            if (! in_array($ap->category->value, $categories, true)) {
                continue;
            }
            if ($desiredMode === FlightModeEnum::CARGO && ! $ap->isCargoOnly()) {
                continue;
            }
            if ((int) $ap->range_km < $minDistToAnyHub || (int) $ap->speed_kmh < 450) {
                continue;
            }

            $canBuy = (int) $ap->purchase_price <= max(0, $cash - 2_000_000);
            $canLease = $allowLease && ! $ap->is_used_market_only
                && $this->fleet->calculateLeaseTerms((int) $ap->purchase_price)['deposit_amount'] <= max(0, $cash - 2_000_000);
            if (! $canBuy && ! $canLease) {
                continue;
            }

            if (! $this->canAircraftReachAnyHub($ctx, $ap, $home)) {
                continue;
            }

            if ((int) $ap->range_km > $bestRange) {
                $bestRange = (int) $ap->range_km;
                $best = $ap;
            }
        }

        return $best;
    }

    /**
     * Fast, 0-SQL-query projected route economics for a catalog Airplane candidate on a real target hub
     * (using exact FinanceLedgerService::calculateFlightCostBreakdown, ICAO fuel & Payload-Range physics).
     *
     * @param  array<int, array<string, mixed>>  $activeTargets
     * @param  array<int, array<string, mixed>>  $reachableHubs
     * @return array{feasible: bool, matches_contract: bool, est_net_profit: int, net_per_hour: float, duration_hours: float, distance_km: int}
     */
    private function evaluateCatalogCandidateEconomics(
        MatchAiContext $ctx,
        Airline $ai,
        Airplane $ap,
        CabinLayoutEnum $layout,
        MatchAirport $home,
        array $activeTargets,
        array $reachableHubs,
        AiPersonaEnum $persona,
        AiDifficultyEnum $difficulty,
    ): array {
        $homeElevFt = (int) ($home->airport?->elevation_ft ?? 0);
        $homeRunwayM = $home->runwayLengthM();
        if ($ap->requiredTakeoffRunwayM($homeElevFt) > $homeRunwayM
            || $ap->requiredLandingRunwayM($homeElevFt) > $homeRunwayM) {
            return ['feasible' => false, 'matches_contract' => false, 'est_net_profit' => -1, 'net_per_hour' => -INF, 'duration_hours' => 1.0, 'distance_km' => 0];
        }

        // Pick best realistic target hub (prefer active contracts first, else highest-demand reachable hub in sweet-spot distance)
        $targetEntry = null;
        $matchesContract = false;
        $bestTargetWeight = -INF;
        $pools = ! empty($activeTargets) ? [$activeTargets, $reachableHubs] : [$reachableHubs];
        $rangeKm = (int) $ap->range_km;

        foreach ($pools as $poolIdx => $pool) {
            foreach ($pool as $h) {
                $dist = (int) $h['dist'];
                if ($dist < 400 || $dist > $rangeKm) {
                    continue;
                }
                if ($ap->requiredTakeoffRunwayM((int) $h['elev_ft']) > (int) $h['runway_m']
                    || $ap->requiredLandingRunwayM((int) $h['elev_ft']) > (int) $h['runway_m']) {
                    continue;
                }
                $icaoFuel = $this->geo->estimateIcaoFuelRequirementKg($ap, (float) $dist);
                if ($icaoFuel['total_required_kg'] > (int) $ap->max_fuel_kg) {
                    continue;
                }
                $idealRatio = $rangeKm > 0 ? ($dist / $rangeKm) : 0.5;
                $sweetSpot = ($idealRatio >= 0.25 && $idealRatio <= 0.85) ? 1.25 : 0.90;
                $w = ((float) ($h['demand'] ?? 1.0)) * $sweetSpot * min(2.0, $dist / 1800.0);
                if ($w > $bestTargetWeight) {
                    $bestTargetWeight = $w;
                    $targetEntry = $h;
                    $matchesContract = (! empty($activeTargets) && $poolIdx === 0);
                }
            }
            if ($targetEntry !== null && $poolIdx === 0) {
                break;
            }
        }

        if (! $targetEntry) {
            return ['feasible' => false, 'matches_contract' => false, 'est_net_profit' => -1, 'net_per_hour' => -INF, 'duration_hours' => 1.0, 'distance_km' => 0];
        }

        /** @var MatchAirport $target */
        $target = $targetEntry['airport'];
        $dist = (int) $targetEntry['dist'];
        $fuelReq = $this->geo->estimateIcaoFuelRequirementKg($ap, (float) $dist);
        $tripFuelKg = (int) $fuelReq['trip_kg'];
        $loadedFuelKg = (int) $fuelReq['total_required_kg'];
        $payloadCapKg = max(0, $ap->maxPayloadAtFuelKg($loadedFuelKg));

        $seats = $this->computeCabinSeatsForCatalog($ap, $layout);
        $isCargo = $ap->isCargoOnly() || $layout === CabinLayoutEnum::CARGO_ONLY;
        $mode = $isCargo ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
        $tier = $layout->subMode();
        $cargoCapKg = $isCargo ? $ap->effectiveCargoKg() : 0;

        $virtualAc = new AirlineAirplane([
            'game_match_id' => $ctx->match->id,
            'owner_airline_id' => $ai->id,
            'operator_airline_id' => $ai->id,
            'airplane_id' => $ap->id,
            'cabin_layout' => $layout,
            'flight_mode' => $mode,
            'service_tier' => $tier,
            'eco_seats' => $seats['eco'],
            'biz_seats' => $seats['biz'],
            'vip_seats' => $seats['vip'],
            'cargo_capacity_kg' => $cargoCapKg,
            'condition' => $ap->is_used_market_only ? 82.0 : 100.0,
            'total_flight_hours' => $ap->is_used_market_only ? 3200.0 : 0.0,
            'purchase_value' => (int) $ap->purchase_price,
        ]);
        $virtualAc->setRelation('airplane', $ap);
        $virtualAc->setRelation('activeLease', null);

        $ref = $this->geo->referencePrices($dist);
        $mult = $persona->basePricingMultipliers();
        $fuelIdx = (float) $ctx->match->global_fuel_index;
        $fuelPass = $fuelIdx > 1.15 ? min(1.12, 1.0 + (($fuelIdx - 1.0) * 0.25)) : 1.0;

        // Conservative 76% projected load factor so marginal vintage props are strictly rejected
        $lf = 0.76;
        $estEco = 0;
        $estBiz = 0;
        $estVip = 0;
        $estGenKg = 0;
        $estExpKg = 0;
        $estGross = 0;

        if ($isCargo) {
            $effCap = min($cargoCapKg, $payloadCapKg);
            $estExpKg = (int) round($effCap * 0.24 * $lf);
            $estGenKg = (int) round(max(0, $effCap - $estExpKg) * $lf);
            $genRate = $ref['general_cargo'] * $mult['gen_cargo'] * $fuelPass;
            $expRate = $ref['express_cargo'] * $mult['exp_cargo'] * $fuelPass;
            $estGross = (int) round(($estGenKg * $genRate) + ($estExpKg * $expRate));
        } else {
            $maxPaxPayload = (int) floor($payloadCapKg / 95);
            $rem = $maxPaxPayload;
            if ($seats['vip'] > 0 && $rem > 0) {
                $estVip = min($seats['vip'], $rem, (int) round($seats['vip'] * 0.65));
                $rem -= $estVip;
            }
            if ($seats['biz'] > 0 && $rem > 0) {
                $estBiz = min($seats['biz'], $rem, (int) round($seats['biz'] * 0.72));
                $rem -= $estBiz;
            }
            if ($seats['eco'] > 0 && $rem > 0) {
                $estEco = min($seats['eco'], $rem, (int) round($seats['eco'] * $lf));
            }
            $ecoP = $ref['economy'] * $mult['eco'] * $fuelPass;
            $bizP = $ref['business'] * $mult['biz'] * $fuelPass;
            $vipP = $ref['vip'] * $mult['vip'] * $fuelPass;
            $estGross = (int) round(($estEco * $ecoP) + ($estBiz * $bizP) + ($estVip * $vipP));
        }

        $durationMins = $this->geo->durationGameMinutes($dist, $ap);
        $durationHrs = max(0.5, $durationMins / 60.0);
        $turnaroundHrs = max(0.35, ((int) ($ap->turnaround_minutes ?: 45)) / 60.0);

        $virtualFlight = new Flight([
            'game_match_id' => $ctx->match->id,
            'airline_id' => $ai->id,
            'origin_match_airport_id' => $home->id,
            'destination_match_airport_id' => $target->id,
            'flight_type' => $isCargo
                ? FlightTypeEnum::SCHEDULED_CARGO
                : ($tier === FlightSubModeEnum::VIP ? FlightTypeEnum::SCHEDULED_VIP : FlightTypeEnum::SCHEDULED_PASSENGER),
            'flight_mode' => $mode,
            'service_tier' => $tier,
            'booked_eco' => $estEco,
            'booked_biz' => $estBiz,
            'booked_vip' => $estVip,
            'booked_general_cargo_kg' => $estGenKg,
            'booked_express_cargo_kg' => $estExpKg,
        ]);
        $virtualFlight->setRelation('airline', $ai);
        $virtualFlight->setRelation('airlineAirplane', $virtualAc);

        $costs = $this->finance->calculateFlightCostBreakdown(
            flight: $virtualFlight,
            airplane: $ap,
            origin: $home,
            destination: $target,
            contract: null,
            durationHours: $durationHrs,
            distanceKm: (float) $dist,
            fuelBurnKg: $tripFuelKg,
            fuelIndex: $fuelIdx,
        );

        $estNet = $estGross - (int) $costs['operator_total_cost'];
        $netPerHr = $estNet / ($durationHrs + $turnaroundHrs);

        return [
            'feasible' => true,
            'matches_contract' => $matchesContract,
            'est_net_profit' => $estNet,
            'net_per_hour' => $netPerHr,
            'duration_hours' => $durationHrs,
            'distance_km' => $dist,
        ];
    }

    /**
     * Pure-PHP seat footprint computation matching MatchLifecycleService::computeCabinSeats() with 0 SQL queries.
     *
     * @return array{eco: int, biz: int, vip: int}
     */
    private function computeCabinSeatsForCatalog(Airplane $airplane, CabinLayoutEnum $layout): array
    {
        if ($airplane->isCargoOnly() || $layout === CabinLayoutEnum::CARGO_ONLY) {
            return ['eco' => 0, 'biz' => 0, 'vip' => 0];
        }

        $baseSeats = max(1, (int) $airplane->base_seats);
        $maxExit = (int) $airplane->max_exit_seats > 0 ? (int) $airplane->max_exit_seats : $baseSeats;

        if ($airplane->isPrivateJet() || $layout === CabinLayoutEnum::VIP_PRIVATE) {
            return ['eco' => 0, 'biz' => 0, 'vip' => min($baseSeats, $maxExit)];
        }

        $cfg = config("game.cabin_layouts.{$layout->value}", config('game.cabin_layouts.balanced'));
        $fp = $cfg['seat_footprint'] ?? ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0];
        $fpEco = max(0.5, (float) ($fp['eco'] ?? 1.0));
        $fpBiz = max(1.0, (float) ($fp['biz'] ?? 2.2));
        $fpVip = max(1.5, (float) ($fp['vip'] ?? 4.0));

        if (! empty($cfg['use_max_exit_seats']) || $layout === CabinLayoutEnum::LCC) {
            return ['eco' => $maxExit, 'biz' => 0, 'vip' => 0];
        }

        $areaBudget = max((float) $baseSeats, round($maxExit * 0.95, 2));
        if ($layout === CabinLayoutEnum::ALL_VIP) {
            $targetVip = (int) round($baseSeats * (float) ($cfg['vip_ratio'] ?? 0.28));
            $maxByArea = max(1, (int) floor($areaBudget / $fpVip));

            return ['eco' => 0, 'biz' => 0, 'vip' => min($maxExit, max(1, min($targetVip, $maxByArea)))];
        }

        $eco = (int) round($baseSeats * (float) ($cfg['eco_ratio'] ?? 0.68));
        $biz = (int) round($baseSeats * (float) ($cfg['biz_ratio'] ?? 0.14));
        $vip = (int) round($baseSeats * (float) ($cfg['vip_ratio'] ?? 0.02));
        $usedArea = ($eco * $fpEco) + ($biz * $fpBiz) + ($vip * $fpVip);

        if ($usedArea > $areaBudget && $usedArea > 0.0) {
            $scale = $areaBudget / $usedArea;
            $eco = (int) floor($eco * $scale);
            $biz = (int) floor($biz * $scale);
            $vip = (int) floor($vip * $scale);
        }

        return ['eco' => max(0, $eco), 'biz' => max(0, $biz), 'vip' => max(0, $vip)];
    }

    /**
     * Estimates an airline's realized hourly operating profit (USD / game-hour) from recent settled schedule flights
     * in O(1) via MatchAiContext for DSCR lease gating.
     */
    private function estimateAirlineHourlyOperatingProfit(MatchAiContext $ctx, Airline $ai): float
    {
        $totalHourlyProfit = 0.0;

        foreach ($ctx->schedulesFor($ai->id) as $sc) {
            $recent = $ctx->recentFlightsBySchedule[$sc->id] ?? [];
            if (empty($recent)) {
                continue;
            }
            $sumNet = 0.0;
            $sumCycleHrs = 0.0;
            foreach ($recent as $fl) {
                $sumNet += (float) $fl->net_profit;
                $sumCycleHrs += max(0.75, ((float) ($fl->duration_game_minutes ?: 120)) / 60.0) + 0.75;
            }
            if ($sumCycleHrs > 0.0) {
                $totalHourlyProfit += ($sumNet / $sumCycleHrs);
            }
        }

        return $totalHourlyProfit;
    }

    private function remainingMatchGameHours(GameMatch $match): float
    {
        if (! $match->ends_at) {
            return 999.0;
        }
        $remRealSec = $match->remainingRealSeconds();
        if ($remRealSec <= 0) {
            return 0.0;
        }
        $scale = max(1.0, (float) $match->effectiveTimeScale());

        return ($remRealSec * $scale) / 3600.0;
    }

    private function hasReachableP2fCandidate(MatchAiContext $ctx, Airline $ai, MatchAirport $home): bool
    {
        foreach ($ctx->ownedFleetFor($ai->id) as $ac) {
            if ($ac->operator_airline_id === $ai->id
                && $ac->status === AirlineAirplaneStatusEnum::IDLE
                && $ac->effectiveFlightMode() === FlightModeEnum::PASSENGER
                && $ac->current_match_airport_id === $home->id
                && $ac->airplane?->isP2fConvertible()
                && $this->canAircraftReachAnyHub($ctx, $ac->airplane, $home)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Picks the strongest rival target for a proactive tactical sanction:
     * 1. Bitter rival (`relation <= -35`),
     * 2. Direct price-war competitor on shared corridors (negative relation <= -12 or top-5 leader ahead of us), OR
     * 3. Top-3 leaderboard rival whose airborne flights currently overfly our sovereign airspace (zero contract loss!).
     *
     * @param  array<int|string, int>  $relations
     * @return array{target: Airline, is_bitter: bool}|null
     */
    private function pickProactiveSanctionTarget(MatchAiContext $ctx, Airline $ai, array $relations): ?array
    {
        $corridorRivalHits = [];
        foreach ($ctx->schedulesFor($ai->id) as $sc) {
            foreach ($ctx->corridorSchedules($sc->outbound_origin_id, $sc->outbound_destination_id) as $otherSc) {
                if ($otherSc->airline_id !== $ai->id && $otherSc->isCargo() === $sc->isCargo()) {
                    $corridorRivalHits[$otherSc->airline_id] = ($corridorRivalHits[$otherSc->airline_id] ?? 0) + 1;
                }
            }
        }

        // Count airborne rival flights currently crossing our country airspace (ideal high-impact sanction targets!)
        $overflyingRivalHits = [];
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        $homeIata = $home?->airport?->iata_code;
        if ($home && $homeIata) {
            foreach ($ctx->activeFlights as $fl) {
                if ($fl->airline_id === $ai->id || ! $fl->status->isActiveAirborne()) {
                    continue;
                }
                if ($fl->origin_match_airport_id === $home->id || $fl->destination_match_airport_id === $home->id) {
                    continue;
                }
                $pos = $this->airspace->interpolateFlightPosition($fl);
                if ($this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $homeIata)) {
                    $overflyingRivalHits[$fl->airline_id] = ($overflyingRivalHits[$fl->airline_id] ?? 0) + 1;
                }
            }
        }

        $best = null;
        $bestScore = -INF;
        $bestBitter = false;

        foreach ($ctx->allAirlines as $cand) {
            if ($cand->id === $ai->id) {
                continue;
            }
            if ($ai->alliance_id !== null && $cand->alliance_id === $ai->alliance_id) {
                continue;
            }
            if ($ctx->isSanctionedBetween($ai->id, $cand->id)) {
                continue;
            }

            $rel = (int) ($relations[$cand->id] ?? 0);
            $sharedRoutes = (int) ($corridorRivalHits[$cand->id] ?? 0);
            $overflights = (int) ($overflyingRivalHits[$cand->id] ?? 0);
            $candRank = (int) ($cand->rank_cached ?: 99);
            $isAhead = (int) $cand->net_worth_cached > (int) $ai->net_worth_cached;

            $isBitter = $rel <= -35;
            $isPriceWarLeader = $sharedRoutes >= 1 && ($rel <= -12 || ($candRank <= 5 && $isAhead));
            $isOverflyingLeader = $overflights >= 1 && $candRank <= 4 && $isAhead && $rel <= 0;

            if (! $isBitter && ! $isPriceWarLeader && ! $isOverflyingLeader) {
                continue;
            }

            $score = ($isBitter ? 60.0 : 0.0)
                + (-$rel)
                + ($sharedRoutes * 18.0)
                + ($overflights * 24.0)
                + ($candRank <= 3 ? 20.0 : 0.0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $cand;
                $bestBitter = $isBitter;
            }
        }

        return $best ? ['target' => $best, 'is_bitter' => $bestBitter] : null;
    }

    /** @param array<string, mixed>|null $metar */
    private function surfaceMultiplier(?array $metar): float
    {
        $surface = strtoupper((string) ($metar['surface'] ?? 'DRY'));

        return match ($surface) {
            'CONTAMINATED' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
            'WET' => (float) config('game.emergency.wet_runway_factor', 1.15),
            default => 1.0,
        };
    }

    /**
     * Computes real projected charter net profit = reward - fuel - landing - handling - nav - crew.
     */
    private function estimateCharterNetProfit(
        MatchAiContext $ctx,
        Airline $ai,
        FreightOrder $order,
        AirlineAirplane $aircraft,
        int $detourKm = 0,
    ): int {
        $plane = $aircraft->airplane;
        if (! $plane || ! $order->originAirport || ! $order->destinationAirport) {
            return 0;
        }

        $distKm = max(100, (int) $order->distance_km + max(0, $detourKm));
        $fuelIndex = (float) $ctx->match->global_fuel_index;
        $fuelCost = $this->geo->estimateFuelCost($distKm, $plane, $fuelIndex);
        $durationHrs = max(0.75, $this->geo->durationGameMinutes($distKm, $plane) / 60.0);

        $dest = $order->destinationAirport;
        $isHomeDest = $dest->owner_airline_id === $ai->id;
        $homeDiscount = $isHomeDest ? (float) config('game.airport_fees.home_hub_discount_ratio', 0.50) : 1.0;

        $landingFee = (int) round($plane->mtow_tons * ($dest->default_landing_fee_per_ton ?: 14) * $homeDiscount);
        if ($order->isCargo()) {
            $tons = max(1.0, ((int) $order->weight_kg) / 1000.0);
            $expMult = $order->order_type?->value === 'express_cargo'
                ? (float) config('game.airport_fees.cargo_handling_fee_per_ton.express_multiplier', 1.35)
                : 1.0;
            $handlingFee = (int) round($tons * ($dest->cargo_handling_fee ?: 95) * $expMult * $homeDiscount);
        } else {
            $vipMult = (float) config('game.airport_fees.pax_terminal_fee_per_pax.vip_multiplier', 2.0);
            $handlingFee = (int) round((int) $order->vip_pax_count * ($dest->pax_terminal_fee ?: 28) * $vipMult * $homeDiscount);
        }

        $navUnitRate = (float) config('game.airport_fees.overflight_nav_unit_rate', 65.0);
        $navFee = (int) round(sqrt(max(1.0, (float) $plane->mtow_tons) / 50.0) * ($distKm / 100.0) * $navUnitRate);
        $crewPerHr = (float) ($plane->crew_cost_per_hour ?: config('game.finance.crew_cost_per_hour_base', 1050));
        $crewCost = (int) round($durationHrs * $crewPerHr);

        return (int) $order->base_reward - ($fuelCost + $landingFee + $handlingFee + $navFee + $crewCost);
    }

    /**
     * Estimates projected net present value (NPV) of a route contract over its full duration in game days.
     */
    private function estimateContractNpv(
        MatchAiContext $ctx,
        Airline $ai,
        ?MatchAirport $orig,
        ?MatchAirport $dest,
        RouteContract $contract,
        bool $isSeller,
        AiPersonaEnum $persona,
    ): float {
        if (! $orig?->airport || ! $dest?->airport) {
            return 0.0;
        }

        $days = max(15, (int) $contract->duration_game_days);
        $dist = $this->geo->distanceKm($orig->airport, $dest->airport);

        if ($isSeller) {
            // Seller earns upfront contract_price + landing/terminal fees from partner's flights (~2 flights/day avg)
            $estFlightsTotal = $days * 2.0;
            $avgMtow = $contract->allowsCargo() && ! $contract->allowsPassenger() ? 185.0 : 95.0;
            $landingDisc = 1.0 - (max(0.0, (float) $contract->landing_fee_discount_pct) / 100.0);
            $perFlightLanding = $avgMtow * (float) $contract->landing_fee_per_ton * $landingDisc;

            $terminalPerFlight = 0.0;
            if ($contract->allowsPassenger()) {
                $paxDisc = 1.0 - (max(0.0, (float) $contract->pax_fee_discount_pct) / 100.0);
                $terminalPerFlight += 130.0 * (float) ($dest->pax_terminal_fee ?: 28) * $paxDisc;
            }
            if ($contract->allowsCargo()) {
                $cgDisc = 1.0 - (max(0.0, (float) $contract->cargo_fee_discount_pct) / 100.0);
                $terminalPerFlight += 45.0 * (float) ($dest->cargo_handling_fee ?: 95) * $cgDisc;
            }

            return (float) $contract->contract_price + ($estFlightsTotal * ($perFlightLanding + $terminalPerFlight) * 0.70);
        }

        // Buyer NPV: projected per-flight net profit * estimated flights over duration - upfront price
        $mode = $contract->allowsCargo() && ! $contract->allowsPassenger()
            ? FlightModeEnum::CARGO
            : ($persona->isPureCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER);
        $sampleAc = $this->pickRepresentativeAircraft($ctx->fleetFor($ai->id), $mode);
        if (! $sampleAc) {
            return 0.0;
        }

        $pricing = $this->buildInitialSchedulePricing($dist, $sampleAc, $persona, $ai->ai_difficulty ?? AiDifficultyEnum::PROFESSIONAL, $ctx->match->global_fuel_index);
        $econ = $this->callPreviewScheduleEconomics($ctx->match, $ai, $sampleAc, $orig, $dest, $pricing, $contract);
        $perFlightNet = (float) ($econ['est_net_profit'] ?? 0);
        $flightHrs = max(1.0, ((float) ($econ['duration_game_minutes'] ?? 180)) / 60.0) + 1.0;
        $flightsPerDay = min(4.0, 24.0 / $flightHrs);
        $discountedTotal = $perFlightNet * $flightsPerDay * $days * 0.65;

        return $discountedTotal - (float) $contract->contract_price;
    }

    /**
     * Computes live corridor demand strength factoring RouteDemandPool, city demand_weight,
     * hemisphere-aware seasons (North vs South!), and active airport event boosts.
     */
    private function corridorDemandBonus(
        MatchAiContext $ctx,
        MatchAirport $orig,
        MatchAirport $dest,
        FlightModeEnum $mode,
    ): float {
        $poolOut = $ctx->demandPool($orig->id, $dest->id);
        $poolIn = $ctx->demandPool($dest->id, $orig->id);

        if ($mode === FlightModeEnum::CARGO) {
            $raw = (($poolOut?->general_cargo_kg ?? 15000) + ($poolIn?->general_cargo_kg ?? 15000)) / 40_000.0
                + (($poolOut?->express_cargo_kg ?? 4000) + ($poolIn?->express_cargo_kg ?? 4000)) / 10_000.0;
        } else {
            $raw = (($poolOut?->economy_pax ?? 100) + ($poolIn?->economy_pax ?? 100)) / 240.0
                + (($poolOut?->business_pax ?? 25) + ($poolIn?->business_pax ?? 25)) / 50.0
                + (($poolOut?->vip_pax ?? 5) + ($poolIn?->vip_pax ?? 5)) / 12.0;
        }

        $wOrig = (float) ($orig->airport?->demand_weight ?? 1.0);
        $wDest = (float) ($dest->airport?->demand_weight ?? 1.0);
        $cityWeight = sqrt(max(0.4, $wOrig * $wDest));

        $seasonMult = $this->hemisphereSeasonMultiplier($ctx->match, $dest, $mode);

        $evMult = 1.0;
        if ($mode === FlightModeEnum::CARGO) {
            if ($orig->event_boost_until?->isFuture()) {
                $evMult *= (float) $orig->event_cargo_multiplier;
            }
            if ($dest->event_boost_until?->isFuture()) {
                $evMult *= (float) $dest->event_cargo_multiplier;
            }
        } else {
            if ($orig->event_boost_until?->isFuture()) {
                $evMult *= (float) $orig->event_pax_multiplier;
            }
            if ($dest->event_boost_until?->isFuture()) {
                $evMult *= (float) $dest->event_pax_multiplier;
            }
        }

        return max(0.35, min(6.0, $raw * $cityWeight * $seasonMult * $evMult));
    }

    private function hemisphereSeasonMultiplier(GameMatch $match, MatchAirport $airport, FlightModeEnum $mode): float
    {
        $season = $match->current_season->value;
        if ($airport->airport?->isSouthernHemisphere()) {
            $season = match ($season) {
                'spring' => 'autumn',
                'summer' => 'winter',
                'autumn' => 'spring',
                'winter' => 'summer',
                default => $season,
            };
        }
        $key = $mode === FlightModeEnum::CARGO ? 'cargo' : 'pax';

        return (float) config("game.seasons.{$season}.{$key}", 1.0);
    }

    /**
     * HUB_MASTER transit synergy bonus: rewards building opposing geographic spokes (e.g. East + West of Hub)
     * so A -> Hub -> B connecting itineraries maximize 1-stop transit demand & fees!
     */
    private function hubSpokeSynergyBonus(MatchAiContext $ctx, Airline $ai, MatchAirport $home, MatchAirport $candidateDest): float
    {
        if (! $home->airport || ! $candidateDest->airport) {
            return 0.0;
        }

        $candBearing = $this->geo->bearingDegrees($home->airport, $candidateDest->airport);
        $bestOpposition = 0.0;

        foreach ($ctx->activeContractsFor($ai->id) as $c) {
            $spoke = $c->origin_match_airport_id === $home->id ? $c->destinationAirport : $c->originAirport;
            if (! $spoke?->airport || $spoke->id === $candidateDest->id) {
                continue;
            }
            $existingBearing = $this->geo->bearingDegrees($home->airport, $spoke->airport);
            $diff = abs($candBearing - $existingBearing);
            $angularSep = min($diff, 360.0 - $diff); // 180 deg = ideal straight-through transit corridor!
            if ($angularSep >= 105.0) {
                $bestOpposition = max($bestOpposition, ($angularSep / 180.0));
            }
        }

        return $bestOpposition * 14_000.0;
    }

    /**
     * Builds strict 2-mode initial pricing for a schedule (zeroing opposite-mode rates!).
     *
     * @return array{eco_price: float, biz_price: float, vip_price: float, general_cargo_rate: float, express_cargo_rate: float}
     */
    private function buildInitialSchedulePricing(
        int $directDistKm,
        AirlineAirplane $aircraft,
        AiPersonaEnum $persona,
        AiDifficultyEnum $difficulty,
        float $fuelIndex,
    ): array {
        $ref = $this->geo->referencePrices($directDistKm);
        $mult = $persona->basePricingMultipliers();
        $noise = $difficulty->pricingNoisePct();
        // Slight fuel pass-through when global fuel is elevated
        $fuelPass = $fuelIndex > 1.15 ? min(1.12, 1.0 + (($fuelIndex - 1.0) * 0.25)) : 1.0;

        $jitter = static fn (float $val): float => round(
            max(0.5, $val * $fuelPass * (1.0 + (random_int(-100, 100) / 100.0) * $noise)),
            2
        );

        if ($aircraft->effectiveFlightMode() === FlightModeEnum::CARGO) {
            return [
                'eco_price' => 0.0,
                'biz_price' => 0.0,
                'vip_price' => 0.0,
                'general_cargo_rate' => $jitter($ref['general_cargo'] * $mult['gen_cargo']),
                'express_cargo_rate' => $jitter($ref['express_cargo'] * $mult['exp_cargo']),
            ];
        }

        return [
            'eco_price' => $aircraft->eco_seats > 0 ? round($jitter($ref['economy'] * $mult['eco'])) : 0.0,
            'biz_price' => $aircraft->biz_seats > 0 ? round($jitter($ref['business'] * $mult['biz'])) : 0.0,
            'vip_price' => $aircraft->vip_seats > 0 ? round($jitter($ref['vip'] * $mult['vip'])) : 0.0,
            'general_cargo_rate' => 0.0,
            'express_cargo_rate' => 0.0,
        ];
    }

    private function chooseFuelReservePct(AiDifficultyEnum $difficulty, float $fuelIndex): int
    {
        $allowed = config('game.fuel.allowed_reserve_pcts', [10, 15, 25]);
        $default = (int) config('game.fuel.default_reserve_pct', 15);

        if ($difficulty === AiDifficultyEnum::GRANDMASTER && $fuelIndex >= 1.25 && in_array(10, $allowed, true)) {
            return 10;
        }

        return in_array($default, $allowed, true) ? $default : (int) ($allowed[0] ?? 15);
    }

    /** @param array<int, AirlineAirplane> $fleet */
    private function pickRepresentativeAircraft(array $fleet, FlightModeEnum $mode): ?AirlineAirplane
    {
        foreach ($fleet as $p) {
            if ($p->effectiveFlightMode() === $mode && $p->airplane) {
                return $p;
            }
        }

        return $fleet[0] ?? null;
    }

    /** @param array<int, Flight> $recentFlights */
    private function computeRecentScheduleLoadFactor(FlightSchedule $schedule, array $recentFlights): ?float
    {
        if (empty($recentFlights)) {
            return null;
        }

        $ac = $schedule->airlineAirplane;
        if (! $ac) {
            return null;
        }

        $sum = 0.0;
        $cnt = 0;

        foreach ($recentFlights as $fl) {
            if ($schedule->isCargo()) {
                $cap = max(1, $ac->effectiveCargoCapacityKg());
                $sum += min(1.0, $fl->totalCargoKg() / $cap);
            } else {
                $cap = max(1, $ac->effectiveTotalSeats());
                $sum += min(1.0, $fl->totalPassengers() / $cap);
            }
            $cnt++;
        }

        return $cnt > 0 ? ($sum / $cnt) : null;
    }

    /** @param array<int|string, int> $relations */
    private function pickBestAllianceCandidate(MatchAiContext $ctx, Airline $ai, int $allianceId, array $relations): ?Airline
    {
        $alreadyInvolved = $ctx->allianceInvolvedAirlineIds[$allianceId] ?? [];
        $best = null;
        $bestScore = -INF;

        foreach ($ctx->allAirlines as $cand) {
            if ($cand->id === $ai->id || $cand->alliance_id !== null || isset($alreadyInvolved[$cand->id])) {
                continue;
            }
            if ($ctx->isSanctionedBetween($ai->id, $cand->id)) {
                continue;
            }
            $rel = (int) ($relations[$cand->id] ?? 0);
            if ($rel < -20) {
                continue;
            }
            $score = $rel + (! $cand->is_ai ? 25.0 : 0.0) + ($cand->diplomatic_score * 0.2);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $cand;
            }
        }

        return $best;
    }

    private function adjustRelation(Airline $ai, int $otherAirlineId, int $delta): void
    {
        if ($otherAirlineId <= 0 || $otherAirlineId === $ai->id || $delta === 0) {
            return;
        }
        $fresh = $ai->fresh();
        if (! $fresh) {
            return;
        }
        $memory = is_array($fresh->ai_memory) ? $fresh->ai_memory : [];
        $relations = is_array($memory['relations'] ?? null) ? $memory['relations'] : [];
        $cur = (int) ($relations[$otherAirlineId] ?? 0);
        $relations[$otherAirlineId] = max(-100, min(100, $cur + $delta));
        $memory['relations'] = $relations;
        $fresh->update(['ai_memory' => $memory]);
        $ai->ai_memory = $memory;
    }

    /** @return array<string, mixed> */
    private function buildDialogueTelemetry(MatchAiContext $ctx, Airline $ai): array
    {
        $schedules = $ctx->schedulesFor($ai->id);
        $topRoute = '';
        $lfSum = 0.0;
        $lfCnt = 0;

        foreach ($schedules as $sc) {
            if ($topRoute === '' && $sc->outboundOrigin?->airport && $sc->outboundDestination?->airport) {
                $topRoute = $sc->outboundOrigin->airport->iata_code.'-'.$sc->outboundDestination->airport->iata_code;
            }
            $lf = $this->computeRecentScheduleLoadFactor($sc, $ctx->recentFlightsBySchedule[$sc->id] ?? []);
            if ($lf !== null) {
                $lfSum += $lf;
                $lfCnt++;
            }
        }

        return [
            'active_storms' => count($ctx->activeStorms()),
            'active_notams' => count($ctx->activeNotamsByAirportId),
            'top_route' => $topRoute,
            'avg_load_factor' => $lfCnt > 0 ? round($lfSum / $lfCnt, 2) : null,
        ];
    }

    private function estimateFlightRemainingFuelPct(?Flight $flight): ?float
    {
        if (! $flight || (int) $flight->fuel_loaded_kg <= 0) {
            return null;
        }
        $pos = $this->airspace->interpolateFlightPosition($flight);
        $burnedKg = ((float) $pos['flown_km'] * (float) ($flight->fuel_burn_rate_kg_per_km ?: 3.0))
            + (float) $flight->fuel_extra_burned_kg;
        $remaining = max(0.0, (float) $flight->fuel_loaded_kg - $burnedKg);

        return round(($remaining / (float) $flight->fuel_loaded_kg) * 100.0, 1);
    }

    private function hasRvsmTrafficConflict(?GameMatch $match, ?Flight $flight, int $targetAltFt): bool
    {
        if (! $match || ! $flight) {
            return false;
        }
        $myPos = $this->airspace->interpolateFlightPosition($flight);
        $others = $match->flights()
            ->where('id', '!=', $flight->id)
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::DIVERTING, FlightStatusEnum::RETURNING])
            ->get();

        foreach ($others as $other) {
            $otherAlt = (int) ($other->cleared_cruise_alt_ft ?: $other->assigned_cruise_alt_ft) + (int) $other->tcas_altitude_offset_ft;
            if (abs($otherAlt - $targetAltFt) >= 1000) {
                continue;
            }
            $oPos = $this->airspace->interpolateFlightPosition($other);
            $distKm = $this->airspace->geodesicDistanceKm($myPos['lat'], $myPos['lng'], $oPos['lat'], $oPos['lng']);
            if (($distKm / 1.852) < 10.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads cash balance from eager-loaded wallet when available to avoid N+1 wallet queries.
     */
    private function aiCash(Airline $ai): int
    {
        return $ai->relationLoaded('wallet') && $ai->wallet !== null
            ? (int) $ai->wallet->balanceInt
            : (int) $ai->balanceInt;
    }

    private function resolveUpgradeModuleKey(string $canonicalKey): string
    {
        return $this->airports->normalizeModuleKey($canonicalKey);
    }

    /**
     * Calls DemandAndCompetitionEngine::previewScheduleEconomics() using canonical Wave 2 signature.
     *
     * @param  array{eco_price: float, biz_price: float, vip_price: float, general_cargo_rate: float, express_cargo_rate: float}  $pricing
     * @return array<string, mixed>
     */
    private function callPreviewScheduleEconomics(
        GameMatch $match,
        Airline $airline,
        AirlineAirplane $aircraft,
        MatchAirport $origin,
        MatchAirport $destination,
        array $pricing,
        ?RouteContract $contract = null,
    ): array {
        return $this->competition->previewScheduleEconomics(
            $match,
            $airline,
            $aircraft,
            $origin,
            $destination,
            $pricing,
            $contract,
        );
    }

    private function callProposeContract(
        Airline $proposer,
        MatchAirport $destinationAirport,
        int $contractPrice,
        int $landingFeePerTon,
        bool $isExclusive,
        bool $isReciprocal,
        int $durationGameDays,
        ?string $notes,
        bool $passengerRights,
        bool $cargoRights,
        float $discountPct = 0.0,
    ): RouteContract {
        return $this->contracts->proposeContract(
            proposer: $proposer,
            destinationAirport: $destinationAirport,
            contractPrice: $contractPrice,
            landingFeePerTon: $landingFeePerTon,
            revenueSharePct: 0.0,
            isExclusive: $isExclusive,
            isReciprocal: $isReciprocal,
            durationGameDays: $durationGameDays,
            notes: $notes,
            passengerRights: $passengerRights,
            cargoRights: $cargoRights,
            allocatedSlots: 2,
            paxFeeDiscountPct: $passengerRights ? $discountPct : 0.0,
            cargoFeeDiscountPct: $cargoRights ? $discountPct : 0.0,
            landingFeeDiscountPct: $discountPct,
        );
    }

    private function callCounterOffer(
        Airline $actor,
        RouteContract $contract,
        int $contractPrice,
        int $landingFeePerTon,
        bool $isExclusive,
        bool $isReciprocal,
        int $durationGameDays,
        ?string $notes,
        bool $passengerRights,
        bool $cargoRights,
        float $discountPct = 0.0,
    ): RouteContract {
        return $this->contracts->counterOffer(
            actor: $actor,
            contract: $contract,
            contractPrice: $contractPrice,
            landingFeePerTon: $landingFeePerTon,
            revenueSharePct: 0.0,
            isExclusive: $isExclusive,
            isReciprocal: $isReciprocal,
            durationGameDays: $durationGameDays,
            notes: $notes,
            passengerRights: $passengerRights,
            cargoRights: $cargoRights,
            paxFeeDiscountPct: $passengerRights ? $discountPct : 0.0,
            cargoFeeDiscountPct: $cargoRights ? $discountPct : 0.0,
            landingFeeDiscountPct: $discountPct,
        );
    }

    /**
     * @param  array{landing_fee_per_ton: int, pax_terminal_fee: int, cargo_handling_fee: int, transit_fee_per_pax: int}  $tariffs
     */
    private function callUpdateTariffs(Airline $airline, MatchAirport $airport, array $tariffs): MatchAirport
    {
        return $this->airports->updateTariffs($airline, $airport, $tariffs);
    }
}
