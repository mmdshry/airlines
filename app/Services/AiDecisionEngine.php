<?php

namespace App\Services;

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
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
use Illuminate\Support\Facades\Log;

class AiDecisionEngine
{
    /** Cap heavy strategic bursts per tick so 19 AI rivals at 4x speed stay <100ms & ~40 queries/tick. */
    private const MAX_STRATEGIC_AIS_PER_TICK = 3;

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
     * strategic bursts to max 3 overdue AIs per tick while running lightweight survival/response checks for all.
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

        // Priority 2: Smart Role-Aligned Charter Sniping (Cargo freighters vs VIP Private/ALL_VIP)
        if ($budget > 0 && $this->trySnipeFreightOrVipOrder($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 2.5: NPV-Ranked Route Scheduling for Idle Aircraft
        if ($budget > 0 && $this->tryScheduleIdleAircraft($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 2.8: Ferry Stranded Idle Aircraft back to Home Hub
        if ($budget > 0 && $this->tryFerryStrandedAircraft($ctx, $ai)) {
            $budget--;
        }

        // Priority 3: NPV-Ranked New Route Contract Proposals (strict 2-mode rights, fixed neutral slot bug!)
        if ($budget > 0 && $this->tryProposeNewContract($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 4: Bidirectional Multi-Class Dynamic Pricing & Loss-Making Route Pruning
        if ($budget > 0 && $difficulty->canDynamicReprice() && $this->tryDynamicReprice($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 5: Fleet Growth (classic->modern fallback, regional allowed, runway meters verified, P2F!)
        if ($budget > 0 && $this->tryGrowFleet($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }

        // Priority 5.5: Hub Upgrades (4 real modules) & Tariff Optimization (Hub Master / Pro+)
        if ($budget > 0 && $this->tryUpgradeAirport($ctx, $ai, $difficulty, $persona)) {
            $budget--;
        }
        if ($budget > 0 && $difficulty->canOptimizeTariffs() && $this->tryOptimizeHubTariffs($ctx, $ai, $persona, $now)) {
            $budget--;
        }

        // Priority 6: Alliances (up to 4 members), Diplomatic Relations, Sanctions & Smart Net-Positive NOTAMs
        if ($budget > 0) {
            $this->handleDiplomacy($ctx, $ai, $difficulty, $persona);
        }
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

        // Strict role check when AI is the buyer/proposer (or reciprocal operator)
        if (! $isSellerOfSlot && $persona->isPureCargo() && ! $contract->allowsCargo()) {
            try {
                $this->contracts->reject($ai->fresh(), $contract);
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', ['match_id' => $match->id, 'airline_id' => $ai->id, 'action' => 'reject_wrong_mode_contract', 'error' => $e->getMessage()]);
            }

            return;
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
                // Proactive Slot Foresight: upgrade runway if home slots are full before accepting!
                $needsHomeSlot = $isSellerOfSlot || $contract->is_reciprocal;
                if ($needsHomeSlot && $home && $home->fresh()->availableSlots() < 1) {
                    $this->tryUpgradeRunwayUrgently($ctx, $ai->fresh(), $difficulty, forceForIncomingContract: true);
                }

                $accepted = $this->contracts->accept($ai->fresh(), $contract);
                $ctx->recordNewContract($accepted);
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
                // Realistic tariff-based Counter-Offer (ZERO revenue share; PRESERVES one-way vs reciprocal!)
                $preserveReciprocal = (bool) $contract->is_reciprocal;
                if (! $preserveReciprocal && $isSellerOfSlot && $persona === AiPersonaEnum::HUB_MASTER && $home && $home->availableSlots() >= 2) {
                    // Only Hub Master may optionally suggest reciprocal when it has spare home slots
                    $preserveReciprocal = false; // Still respect one-way unless both sides already agreed
                }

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
                    passengerRights: (bool) $contract->passenger_rights,
                    cargoRights: (bool) $contract->cargo_rights,
                    discountPct: $newDiscount,
                );
            } else {
                $this->contracts->reject($ai->fresh(), $contract);
                if ($other) {
                    $this->adjustRelation($ai, $other->id, -5);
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

        // 2. Try emergency bank loan (real-world 7.5% APR)
        $ai->refresh();
        if ($ai->balanceInt < 1_000_000) {
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $avail = max(0, $maxCap - (int) $ai->loan_balance);
            if ($avail >= 500_000) {
                $borrow = min($avail, max(1_500_000, abs(min(0, $ai->balanceInt)) + 2_500_000));
                try {
                    $this->finance->takeEmergencyLoan($ai->fresh(), (int) (round($borrow / 100_000) * 100_000));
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
            static fn (AirlineAirplane $p): bool => ! $p->is_starter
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
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $avail = max(0, $maxCap - (int) $ai->loan_balance);
            if ($avail >= 500_000) {
                $borrow = min($avail, max(2_000_000, abs(min(0, $ai->balanceInt)) + 3_500_000));
                try {
                    $this->finance->takeEmergencyLoan($ai, (int) (round($borrow / 100_000) * 100_000));
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => 'take_emergency_loan',
                        'error' => $e->getMessage(),
                    ]);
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
     * Smart Role-Aligned Charter Sniping:
     * - Strictly matches Cargo orders ONLY to canCarryCargo() aircraft & VIP charters ONLY to canFlyVipCharter() aircraft.
     * - Picks the smallest/cheapest capable idle aircraft (lowest fuel burn).
     * - Verifies real projected net_profit = reward - fuel - airport_fees - nav_fee - crew > 0 before claiming!
     */
    private function trySnipeFreightOrVipOrder(
        MatchAiContext $ctx,
        Airline $ai,
        AiDifficultyEnum $difficulty,
        AiPersonaEnum $persona,
    ): bool {
        if ($ctx->openFreightOrders->isEmpty()) {
            return false;
        }

        $snipeChance = match ($difficulty) {
            AiDifficultyEnum::AMATEUR => 22,
            AiDifficultyEnum::PROFESSIONAL => 48,
            AiDifficultyEnum::ELITE => 75,
            AiDifficultyEnum::GRANDMASTER => 92,
        };
        if (in_array($persona, [AiPersonaEnum::CARGO_BARON, AiPersonaEnum::LUXURY_FLAGSHIP], true)) {
            $snipeChance = min(97, $snipeChance + 14);
        }
        if (random_int(1, 100) > $snipeChance) {
            return false;
        }

        $idle = collect(array_values(array_filter(
            $ctx->fleetFor($ai->id),
            static fn (AirlineAirplane $p): bool => $p->status === AirlineAirplaneStatusEnum::IDLE && $p->condition >= 42.0
        )));

        if ($idle->isEmpty()) {
            return false;
        }

        $bestOrder = null;
        $bestPlane = null;
        $bestNetProfit = 0;

        $zones = null;

        foreach ($ctx->openFreightOrders as $order) {
            if ($ctx->isOrderClaimed($order->id) || ! $order->originAirport || ! $order->destinationAirport) {
                continue;
            }

            // O(1) operating permit check from snapshot (eliminates 50+ redundant NOTAM/sanction/contract queries!)
            if (! $ctx->hasOperatingPermit($ai, $order->originAirport)
                || ! $ctx->hasOperatingPermit($ai, $order->destinationAirport)) {
                continue;
            }

            // Pure role filtering + physical location + capacity + runway meters check (O(1), 0 SQL queries!)
            if ($persona->isPureCargo() && ! $order->isCargo()) {
                continue;
            }

            $readyPlanes = $idle->filter(function (AirlineAirplane $p) use ($ctx, $order): bool {
                if ($p->current_match_airport_id !== $order->origin_match_airport_id || ! $p->airplane) {
                    return false;
                }
                if ($order->isCargo()) {
                    if (! $p->canCarryCargo() || $p->effectiveCargoCapacityKg() < (int) $order->weight_kg) {
                        return false;
                    }
                } else {
                    if (! $p->canFlyVipCharter() || $p->vip_seats < (int) $order->vip_pax_count) {
                        return false;
                    }
                }

                return $this->aircraftFitsRunways($ctx, $p->airplane, $order->originAirport, $order->destinationAirport);
            })
                ->sortBy(static fn (AirlineAirplane $p): float => (float) ($p->airplane?->fuel_burn_kg_per_km ?? 9.0) * 100.0 + (float) ($p->airplane?->mtow_tons ?? 100))
                ->values();

            /** @var AirlineAirplane|null $cheapestCapable */
            $cheapestCapable = $readyPlanes->first();
            if (! $cheapestCapable || ! $cheapestCapable->airplane) {
                continue;
            }

            // Lazy-load no-fly zones once per AI only if an order is actually ready!
            $zones ??= $ctx->noFlyZonesFor($ai->id, fn () => $this->airspace->activeNoFlyZonesForAirline($ctx->match, $ai));
            $route = $this->airspace->planRoute($ctx->match, $ai, $order->originAirport, $order->destinationAirport, $cheapestCapable->airplane, $zones);
            if ($route['path_blocked'] || ! $route['within_range']) {
                continue;
            }

            $netProfit = $this->estimateCharterNetProfit($ctx, $ai, $order, $cheapestCapable, (int) $route['detour_distance_km']);
            $minMargin = $difficulty === AiDifficultyEnum::AMATEUR ? -25_000 : 12_000;
            if ($netProfit > $minMargin && $netProfit > $bestNetProfit) {
                $bestNetProfit = $netProfit;
                $bestOrder = $order;
                $bestPlane = $cheapestCapable;
            }
        }

        if (! $bestOrder || ! $bestPlane) {
            return false;
        }

        try {
            $this->flights->claimAndDispatchFreightOrder($ai, $bestOrder, $bestPlane);
            $ctx->markOrderClaimed($bestOrder->id);
            $bestPlane->status = AirlineAirplaneStatusEnum::FLYING;

            if ($bestNetProfit >= 120_000) {
                $this->dialogue->maybeEmitEventChatter($ctx->match, $ai, 'freight_sniped', [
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

        foreach ($idleList as $idle) {
            $plane = $idle->airplane;
            if (! $plane) {
                continue;
            }

            $planeMode = $idle->effectiveFlightMode();

            // Strict pure role enforcement: CARGO_BARON never schedules passenger aircraft!
            if ($persona->isPureCargo() && $planeMode !== FlightModeEnum::CARGO) {
                continue;
            }

            $bestContract = null;
            $bestPricing = null;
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
     * Dispatches a physical Ferry Flight when an idle aircraft is stranded away from its home hub.
     */
    private function tryFerryStrandedAircraft(MatchAiContext $ctx, Airline $ai): bool
    {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home || $ctx->isAirportUnderNotam($home->id) || $home->isUnderStorm()) {
            return false;
        }

        foreach ($ctx->fleetFor($ai->id) as $plane) {
            if ($plane->status !== AirlineAirplaneStatusEnum::IDLE
                || $plane->condition < 42.0
                || $plane->current_match_airport_id === $home->id
                || $plane->isGroundedAtDiversion()) {
                continue;
            }

            $curAp = $plane->currentAirport ?? $ctx->matchAirports->get($plane->current_match_airport_id);
            if (! $curAp || $ctx->isAirportUnderNotam($curAp->id) || $curAp->isUnderStorm()) {
                continue;
            }

            if ($plane->airplane && ! $this->aircraftFitsRunways($ctx, $plane->airplane, $curAp, $home)) {
                continue;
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
     * - FIX: Non-reciprocal contracts (including neutral airports!) do NOT require a free home hub slot!
     * - Enforces strict 2-mode rights (CARGO_BARON -> cargo_rights=true, passenger_rights=false).
     * - Uses zero revenue share and real tariffs/discounts.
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

        $homeHasFreeSlot = $home->availableSlots() > 0;
        $fleet = $ctx->fleetFor($ai->id);
        $hasCargoFleet = false;
        $hasPaxFleet = false;
        $minRange = 14000;
        $maxRange = 0;

        foreach ($fleet as $p) {
            if ($p->canCarryCargo()) {
                $hasCargoFleet = true;
            } else {
                $hasPaxFleet = true;
            }
            $r = (int) ($p->airplane?->range_km ?? 5500);
            $minRange = min($minRange, $r);
            $maxRange = max($maxRange, $r);
        }

        if ($maxRange <= 0) {
            $maxRange = 6000;
            $minRange = 2000;
        }

        $desiredMode = $persona->isPureCargo()
            ? FlightModeEnum::CARGO
            : ($hasPaxFleet ? FlightModeEnum::PASSENGER : FlightModeEnum::CARGO);

        $activeOrPendingCount = $ctx->totalContractCountByAirline[$ai->id] ?? 0;
        $desiredContracts = min(max(3, $home->max_slots + 2), max(2, count($fleet) + 2));
        $neutralBasePrice = (int) config('game.neutral_airport.contract_price', 350_000);
        if ($activeOrPendingCount >= $desiredContracts || $ai->balanceInt < ($neutralBasePrice + 1_000_000)) {
            return false;
        }

        $connectedIds = $ctx->connectedAirportIdsByAirline[$ai->id] ?? [];
        $hasAnyActive = ! empty($ctx->activeContractsFor($ai->id));
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $relations = is_array($memory['relations'] ?? null) ? $memory['relations'] : [];

        // Representative aircraft for NPV & runway length validation (strict mode match!)
        $sampleAc = $this->pickRepresentativeAircraft($fleet, $desiredMode);
        $sampleMatchesMode = $sampleAc !== null && $sampleAc->effectiveFlightMode() === $desiredMode;
        if (! $sampleMatchesMode && $desiredMode === FlightModeEnum::CARGO) {
            // CARGO_BARON without a freighter yet: target ranges reachable by starter/mid freighters
            $maxRange = min($maxRange, 5800);
        }
        $minDist = $minRange < 2800 ? 450 : 600;

        $scored = [];
        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || isset($connectedIds[$ma->id]) || ! $ma->airport) {
                continue;
            }
            if ($ma->availableSlots() <= 0 || $ctx->isAirportUnderNotam($ma->id)) {
                continue;
            }
            if ($desiredMode === FlightModeEnum::CARGO && $ma->availableCargoSlots() <= 0) {
                continue;
            }
            if ($desiredMode === FlightModeEnum::PASSENGER && $ma->availablePaxSlots() <= 0) {
                continue;
            }
            if ($ctx->isExclusiveBlockedFor($ai->id, $home->id, $ma->id)) {
                continue;
            }
            if ($ma->owner_airline_id && $ctx->isSanctionedBetween($ai->id, $ma->owner_airline_id)) {
                continue;
            }

            // If home hub has 0 free slots, we can ONLY propose non-reciprocal (neutral or one-way) contracts!
            $wantsReciprocal = ! $ma->isNeutral() && $homeHasFreeSlot;
            $dist = $this->geo->distanceKm($home->airport, $ma->airport);
            if ($dist < $minDist || $dist > $maxRange) {
                continue;
            }

            if ($sampleAc?->airplane && ! $this->aircraftFitsRunways($ctx, $sampleAc->airplane, $home, $ma)) {
                continue;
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
        $reciprocal = (bool) $picked['reciprocal'];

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

        // Strict 2-Mode Rights
        $passengerRights = $persona->wantsPassengerRights();
        $cargoRights = $persona->wantsCargoRights($hasCargoFleet);
        if (! $passengerRights && ! $cargoRights) {
            $cargoRights = true;
        }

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
                    $this->adjustRelation($ai, $undercutRivalId, -4);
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
     * Fleet Growth & P2F Conversion:
     * - Fixes permanent fleet-growth deadlock (unschedulable/diverted/wrong-mode idle plane never blocks growth!).
     * - Enforces pure role categories (`CARGO_BARON` => `['cargo']` ONLY!).
     * - Classic -> Modern automatic fallback when buying.
     * - Allows `<2500km` regional aircraft on short routes.
     * - Validates real physical runway length in meters (`requiredTakeoffRunwayM` / `requiredLandingRunwayM`)!
     * - Supports P2F conversion for `CARGO_BARON` when MRO >= 2 and owning a P2F-convertible passenger aircraft.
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

        // Optional P2F Conversion for CARGO_BARON (or Elite/GM) if holding a P2F-convertible idle passenger aircraft
        if ($persona->isPureCargo()
            && $difficulty->canUseP2fConversion()
            && $home->supportsP2fConversion()
            && method_exists($this->fleet, 'convertPassengerToFreighter')) {
            foreach ($fleet as $ac) {
                if ($ac->status === AirlineAirplaneStatusEnum::IDLE
                    && $ac->effectiveFlightMode() === FlightModeEnum::PASSENGER
                    && $ac->airplane?->isP2fConvertible()
                    && $ac->current_match_airport_id === $home->id) {
                    $p2fCost = (int) $ac->airplane->p2f_conversion_cost;
                    if ($p2fCost > 0 && $ai->balanceInt >= ($p2fCost + 4_000_000)) {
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

        // FIX PERMANENT FLEET-GROWTH DEADLOCK:
        // Count ONLY schedulable idle aircraft at home hub matching this persona's active flight mode!
        // A diverted, damaged, stranded, or wrong-mode idle plane MUST NEVER freeze fleet growth forever.
        $schedulableIdleAtHome = 0;
        $hasPrivateJet = false;
        foreach ($fleet as $ac) {
            if ($ac->airplane?->isPrivateJet()) {
                $hasPrivateJet = true;
            }
            $matchesPersonaRole = ! $persona->isPureCargo() || $ac->canCarryCargo();
            if ($ac->status === AirlineAirplaneStatusEnum::IDLE
                && ! $ac->isGroundedAtDiversion()
                && $ac->current_match_airport_id === $home->id
                && $ac->condition >= 45.0
                && $matchesPersonaRole) {
                $schedulableIdleAtHome++;
            }
        }

        $activeContractsCount = count($ctx->activeContractsFor($ai->id));
        if ($schedulableIdleAtHome >= 2 || ($schedulableIdleAtHome >= 1 && $activeContractsCount === 0)) {
            return false;
        }

        $safetyReserve = $difficulty->fleetSafetyReserveUsd();
        $spendable = $ai->balanceInt - $safetyReserve;
        if ($spendable < 1_000_000) {
            return false;
        }

        $categories = $persona->preferredCategories();
        // LUXURY_FLAGSHIP actively acquires at least 1 Private Jet for VIP charters once established
        $seekingPrivateJet = $persona === AiPersonaEnum::LUXURY_FLAGSHIP
            && ! $hasPrivateJet
            && count($fleet) >= 2
            && $spendable >= 15_000_000;
        if ($seekingPrivateJet) {
            $categories = ['private'];
        }

        $homeElevFt = (int) ($home->airport->elevation_ft ?? 0);
        $homeRunwayM = $home->runwayLengthM();
        $maxRunwayLvl = $home->maxSupportedRunwayLevel();

        // Allow regional aircraft (< 2500 km) whenever profitable short hubs exist within reach!
        $minRangeKm = in_array('regional', $categories, true) ? 900 : 1800;

        // Precompute destination runway lengths reachable from home hub (O(20) in memory)
        $reachableHubs = [];
        foreach ($ctx->matchAirports as $ma) {
            if ($ma->id === $home->id || ! $ma->airport) {
                continue;
            }
            $reachableHubs[] = [
                'dist' => $this->geo->distanceKm($home->airport, $ma->airport),
                'runway_m' => $ma->runwayLengthM(),
                'elev_ft' => (int) ($ma->airport->elevation_ft ?? 0),
                'runway_lvl' => $ma->maxSupportedRunwayLevel(),
            ];
        }

        // Filter static in-memory Airplane catalog (0 DB queries!)
        $catalog = MatchAiContext::airplaneCatalog()->filter(function (Airplane $ap) use (
            $categories,
            $maxRunwayLvl,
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
            if ((int) $ap->min_runway_level > $maxRunwayLvl || (int) $ap->range_km < $minRangeKm) {
                return false;
            }
            // Validate real runway length in meters at home hub!
            if ($ap->requiredTakeoffRunwayM($homeElevFt) > $homeRunwayM
                || $ap->requiredLandingRunwayM($homeElevFt) > $homeRunwayM) {
                return false;
            }

            // Ensure at least 1 reachable world hub also supports this aircraft's real runway length & range!
            foreach ($reachableHubs as $h) {
                if ($h['dist'] <= $ap->range_km
                    && $ap->min_runway_level <= $h['runway_lvl']
                    && $ap->requiredTakeoffRunwayM($h['elev_ft']) <= $h['runway_m']
                    && $ap->requiredLandingRunwayM($h['elev_ft']) <= $h['runway_m']) {
                    return true;
                }
            }

            return false;
        });

        if ($catalog->isEmpty()) {
            return false;
        }

        $fuelIndex = (float) $ctx->match->global_fuel_index;
        $preferClassic = $fuelIndex <= 0.96 || ($persona === AiPersonaEnum::LCC_SHARK && $fuelIndex < 1.12);

        // Classic -> Modern (or Modern -> Classic) automatic fallback when buying outright!
        // Note: aircraft_specs.json purchase_price already holds real Net Market / Used Market USD prices.
        $buyCandidate = null;
        foreach ([$preferClassic, ! $preferClassic] as $classicFlag) {
            $buyCandidate = $catalog
                ->filter(static function (Airplane $ap) use ($classicFlag, $spendable): bool {
                    if ((bool) $ap->is_used_market_only !== $classicFlag) {
                        return false;
                    }

                    return (int) $ap->purchase_price <= $spendable;
                })
                ->sortByDesc(static function (Airplane $ap) use ($persona): float {
                    if ($persona->isPureCargo()) {
                        return $ap->effectiveCargoKg() / max(1.0, (float) $ap->fuel_burn_kg_per_km);
                    }
                    if ($persona === AiPersonaEnum::LCC_SHARK) {
                        return ($ap->max_exit_seats ?: $ap->base_seats) / max(1.0, (float) $ap->fuel_burn_kg_per_km);
                    }

                    return (float) $ap->purchase_price;
                })
                ->first();

            if ($buyCandidate) {
                break;
            }
        }

        if ($buyCandidate) {
            $preferAllVip = $persona === AiPersonaEnum::LUXURY_FLAGSHIP && count($fleet) >= 2 && random_int(1, 100) <= 35;
            $layout = $persona->cabinLayoutForAirplane($buyCandidate, $preferAllVip);
            try {
                $newPlane = $this->fleet->buyNewOrClassicFromMarket($ai, $buyCandidate, $layout);
                $ctx->recordNewAircraft($newPlane);

                return true;
            } catch (\Throwable $e) {
                Log::warning('AI action skipped', [
                    'match_id' => $ctx->match->id,
                    'airline_id' => $ai->id,
                    'action' => 'buy_aircraft',
                    'airplane_slug' => $buyCandidate->slug,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Smart LRF Market Dry-Lease fallback for Professional+ AIs (2-month refundable deposit = 0.85%*2 = 1.7%)
        if ($difficulty !== AiDifficultyEnum::AMATEUR && count($fleet) < max(6, $home->max_slots)) {
            $leaseCandidate = $catalog
                ->filter(function (Airplane $ap) use ($spendable): bool {
                    if ($ap->is_used_market_only) {
                        return false;
                    }
                    $terms = $this->fleet->calculateLeaseTerms((int) $ap->purchase_price);

                    return $terms['deposit_amount'] <= $spendable;
                })
                ->sortByDesc(static fn (Airplane $ap): float => $persona->isPureCargo() ? (float) $ap->effectiveCargoKg() : (float) $ap->range_km)
                ->first();

            if ($leaseCandidate) {
                $layout = $persona->cabinLayoutForAirplane($leaseCandidate);
                try {
                    $lease = $this->fleet->leaseFromMarket($ai, $leaseCandidate, 30, $layout);
                    if ($lease->airlineAirplane) {
                        $ctx->recordNewAircraft($lease->airlineAirplane);
                    }

                    return true;
                } catch (\Throwable $e) {
                    Log::warning('AI action skipped', [
                        'match_id' => $ctx->match->id,
                        'airline_id' => $ai->id,
                        'action' => 'lease_aircraft',
                        'airplane_slug' => $leaseCandidate->slug,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return false;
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
            || ($difficulty !== AiDifficultyEnum::AMATEUR && $fleetCount >= max(3, $home->max_slots - 1));

        if (! $needsSlotHeadroom) {
            return false;
        }

        $minReserve = $difficulty === AiDifficultyEnum::AMATEUR ? 2_000_000 : 1_000_000;
        $neededTotal = $cost + $minReserve;

        // Smart Expansion Loan for Professional+ AIs if cash is slightly short for urgent runway expansion
        if ($ai->balanceInt < $neededTotal && $difficulty !== AiDifficultyEnum::AMATEUR) {
            $shortfall = $neededTotal - $ai->balanceInt;
            $eq = $this->finance->calculateAssetEquity($ai);
            $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
            $loanRoom = max(0, $maxCap - (int) $ai->loan_balance);
            if ($loanRoom >= $shortfall && $shortfall <= ($cost * 0.85)) {
                $borrow = (int) (ceil($shortfall / 100_000) * 100_000);
                try {
                    $this->finance->takeEmergencyLoan($ai->fresh(), min($loanRoom, $borrow));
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
     * Upgrades the 4 real-world airport modules (runway_atc, passenger_terminal, cargo_terminal, mro_hangar)
     * in persona-aligned priority order.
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

        $modulesCfg = config('game.airport_modules', []);
        $colMap = [
            'runway_atc' => 'runway_level',
            'passenger_terminal' => 'passenger_terminal_level',
            'cargo_terminal' => 'cargo_terminal_level',
            'mro_hangar' => 'mro_level',
        ];

        $safetyBuffer = $difficulty->airportSafetyReserveUsd();

        foreach ($persona->airportUpgradeOrder() as $modKey) {
            $col = $colMap[$modKey] ?? null;
            if (! $col) {
                continue;
            }
            $nextLvl = ((int) $home->{$col}) + 1;
            $cost = (int) ($modulesCfg[$modKey][$nextLvl]['cost'] ?? 0);
            if ($cost <= 0 || $nextLvl > 4) {
                continue;
            }

            $urgentRunway = $modKey === 'runway_atc' && $home->availableSlots() <= 1 && $ai->balanceInt >= ($cost + 1_000_000);
            if ($urgentRunway || $ai->balanceInt >= ($cost + $safetyBuffer)) {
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
     * especially for HUB_MASTER (attracting 1-stop connecting airlines), CARGO_BARON, and LUXURY_FLAGSHIP.
     */
    private function tryOptimizeHubTariffs(
        MatchAiContext $ctx,
        Airline $ai,
        AiPersonaEnum $persona,
        Carbon $now,
    ): bool {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home || (int) $ctx->match->game_clock_minutes < 60) {
            return false;
        }

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        if (! empty($memory['last_tariff_tune_at'])) {
            try {
                if (Carbon::parse($memory['last_tariff_tune_at'])->diffInSeconds($now, false) < 240) {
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

        // Demand-responsive tariff tuning: discount when slots are empty to attract partners; firm up when full!
        $factor = $slotRatio >= 0.78 ? 1.15 : ($slotRatio <= 0.30 ? 0.88 : 1.00);
        if ($persona === AiPersonaEnum::HUB_MASTER) {
            // Hub Master keeps transit & landing fees aggressively attractive to pull connecting traffic!
            $factor = min($factor, 0.96);
        }

        $g = config('game.guardrails', []);
        $targetTariffs = [
            'landing_fee_per_ton' => max((int) ($g['landing_fee_min_per_ton'] ?? 8), min((int) ($g['landing_fee_max_per_ton'] ?? 32), (int) round($base['landing_fee_per_ton'] * $factor))),
            'pax_terminal_fee' => max((int) ($g['pax_terminal_fee_min'] ?? 12), min((int) ($g['pax_terminal_fee_max'] ?? 65), (int) round($base['pax_terminal_fee'] * $factor))),
            'cargo_handling_fee' => max((int) ($g['cargo_handling_fee_min'] ?? 50), min((int) ($g['cargo_handling_fee_max'] ?? 190), (int) round($base['cargo_handling_fee'] * $factor))),
            'transit_fee_per_pax' => max((int) ($g['transit_fee_min_per_pax'] ?? 12), min((int) ($g['transit_fee_max_per_pax'] ?? 65), (int) round($base['transit_fee_per_pax'] * $factor))),
        ];

        $delta = abs($targetTariffs['landing_fee_per_ton'] - (int) $home->default_landing_fee_per_ton)
            + abs($targetTariffs['pax_terminal_fee'] - (int) $home->pax_terminal_fee)
            + abs($targetTariffs['cargo_handling_fee'] - (int) $home->cargo_handling_fee)
            + abs($targetTariffs['transit_fee_per_pax'] - (int) $home->default_transit_fee_per_pax);

        if ($delta < 4) {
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
    ): void {
        $match = $ctx->match;
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $relations = is_array($memory['relations'] ?? null) ? $memory['relations'] : [];

        // 1. Accept pending alliance invites if no active sanction/grudge
        $pendingInvite = $ctx->pendingAllianceInviteByAirline[$ai->id] ?? null;
        if ($pendingInvite && ! $ai->alliance_id) {
            $leader = $pendingInvite->alliance?->leader;
            $leaderRel = $leader ? (int) ($relations[$leader->id] ?? 0) : 0;
            if ($leader && ! $ctx->isSanctionedBetween($ai->id, $leader->id) && $leaderRel >= -25) {
                try {
                    $this->diplomacy->acceptAllianceInvite($ai->fresh(), $pendingInvite->alliance);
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
        if ($ai->alliance_id) {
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
        if (! $ai->alliance_id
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

        // 4. Tactical sanctions retaliation & early reconciliation (Elite / Grandmaster)
        if ($difficulty->canUseTacticalSanctions()) {
            $incomingList = $ctx->sanctionsByTarget[$ai->id] ?? [];
            $incomingSanction = $incomingList[0] ?? null;

            if ($incomingSanction && $incomingSanction->imposer) {
                $this->adjustRelation($ai, $incomingSanction->imposer->id, -20);
                if (random_int(1, 100) <= 45) {
                    $quote = $this->diplomacy->quoteImposeSanction($ai, $incomingSanction->imposer);
                    if ($quote['can_impose'] && $ai->balanceInt > ($quote['total_cost'] + 6_000_000)) {
                        try {
                            $this->diplomacy->imposeSanction($ai->fresh(), $incomingSanction->imposer, 'پاسخ متقابل به تحریم حریم هوایی');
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

        // 5. Net-positive Tactical Sovereign NOTAM (valid reason 'security_emergency' / 'military_exercise'!)
        if ($difficulty !== AiDifficultyEnum::AMATEUR
            && $ai->diplomatic_score >= 48
            && $ctx->activeNotamByIssuer($ai->id) === null
            && random_int(1, 100) <= 4) {
            $this->maybeIssueTacticalNotam($ctx, $ai);
        }
    }

    /**
     * Issues a sovereign NOTAM ONLY when net disruption is strongly positive (rivals disrupted >> own flights)
     * and uses valid reason codes (`'military_exercise'` | `'security_emergency'`).
     */
    private function maybeIssueTacticalNotam(MatchAiContext $ctx, Airline $ai): void
    {
        $home = $ctx->homeAirportByAirlineId[$ai->id] ?? null;
        if (! $home?->airport || isset($ctx->notamCooldownAirportIds[$home->id])) {
            return;
        }

        $iata = $home->airport->iata_code;
        $rivalDisrupted = 0;
        $selfDisrupted = 0;

        foreach ($ctx->activeFlights as $fl) {
            $touchesHub = $fl->origin_match_airport_id === $home->id || $fl->destination_match_airport_id === $home->id;
            $intersects = false;
            if (! $touchesHub && $fl->status->isActiveAirborne()) {
                $pos = $this->airspace->interpolateFlightPosition($fl);
                $intersects = $this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $iata);
            }

            if ($touchesHub || $intersects) {
                if ($fl->airline_id === $ai->id) {
                    $selfDisrupted++;
                } elseif (! $ai->alliance_id || ($ctx->allAirlines->get($fl->airline_id)?->alliance_id !== $ai->alliance_id)) {
                    $rivalDisrupted++;
                }
            }
        }

        // Net-positive check: never shoot ourselves in the foot!
        if ($rivalDisrupted < 2 || $rivalDisrupted < ($selfDisrupted * 2 + 1)) {
            return;
        }

        $quote = $this->notams->quoteIssueNotam($ai, 15);
        if (! $quote['can_issue'] || $ai->balanceInt < ($quote['total_cost'] + 6_000_000)) {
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

    private function aircraftFitsRunways(MatchAiContext $ctx, Airplane $plane, ?MatchAirport $orig, ?MatchAirport $dest): bool
    {
        if (! $orig?->airport || ! $dest?->airport) {
            return false;
        }

        if ((int) $plane->min_runway_level > $orig->maxSupportedRunwayLevel()
            || (int) $plane->min_runway_level > $dest->maxSupportedRunwayLevel()) {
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
