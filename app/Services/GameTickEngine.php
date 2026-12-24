<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\MatchStatusEnum;
use App\Events\MatchStateTicked;
use App\Models\Flight;
use App\Models\GameMatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class GameTickEngine
{
    private static ?int $activeTickMatchId = null;

    private static ?Carbon $activeTickNow = null;

    /** @var array<string, array<string, mixed>> */
    private static array $tickFlightEvalCache = [];

    /**
     * Evaluates TrajectoryEvaluator::evaluate() once per active flight within a tick,
     * memoized by (flight_id, route_version, status, tcas_offset, landed_at_ms, floor(nowMs/1000)).
     * Outside an active tickMatch(), evaluates directly with zero cross-call staleness.
     *
     * @return array<string, mixed>
     */
    public static function evaluateFlightCached(Flight $flight, ?Carbon $at = null): array
    {
        if (self::$activeTickMatchId === null || self::$activeTickMatchId !== (int) $flight->game_match_id) {
            return TrajectoryEvaluator::evaluate($flight, $at);
        }

        $evalAt = $at ?? self::$activeTickNow ?? now();
        $secBucket = (int) floor($evalAt->getTimestampMs() / 1000);
        $landedMs = $flight->landed_at ? $flight->landed_at->getTimestampMs() : 0;
        $key = "{$flight->id}:{$flight->route_version}:{$flight->status?->value}:{$flight->tcas_altitude_offset_ft}:{$landedMs}:{$secBucket}";

        if (! isset(self::$tickFlightEvalCache[$key])) {
            self::$tickFlightEvalCache[$key] = TrajectoryEvaluator::evaluate($flight, $evalAt);
        }

        return self::$tickFlightEvalCache[$key];
    }

    public static function invalidateFlightEvalCache(int $flightId): void
    {
        $prefix = "{$flightId}:";
        foreach (array_keys(self::$tickFlightEvalCache) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset(self::$tickFlightEvalCache[$k]);
            }
        }
    }

    public static function clearTickFlightEvalCache(): void
    {
        self::$activeTickMatchId = null;
        self::$activeTickNow = null;
        self::$tickFlightEvalCache = [];
    }

    public function __construct(
        private readonly MatchLifecycleService $lifecycle,
        private readonly ContractNegotiationService $contracts,
        private readonly DiplomacyService $diplomacy,
        private readonly WorldEventService $worldEvents,
        private readonly DemandAndCompetitionEngine $competition,
        private readonly FlightOperationsService $flights,
        private readonly FleetManagementService $fleet,
        private readonly FinanceLedgerService $finance,
        private readonly AiDecisionEngine $aiEngine,
        private readonly NotamService $notams,
        private readonly TcasAndFuelSafetyService $safety,
        private readonly WeatherAndWindService $weather,
        private readonly TrajectoryBuilderService $trajectoryBuilder,
        private readonly AtcRequestService $atcRequests,
        private readonly EmergencyDiversionService $emergencies,
    ) {}

    /**
     * Lightweight rate-limited auto-tick triggered by live radar/page polls so flights,
     * emergencies, and ATC requests ALWAYS progress even if cron/schedule:work is paused.
     */
    public function tickIfDue(GameMatch $match, int $minIntervalSeconds = 10): bool
    {
        if ($match->status !== MatchStatusEnum::ACTIVE || $match->is_paused) {
            return false;
        }

        $mult = max(0.5, (float) ($match->speed_multiplier ?: 1.0));
        $effectiveInterval = max(2, min($minIntervalSeconds, (int) round($minIntervalSeconds / $mult)));
        $now = now();
        $secondsSinceLastTick = $match->last_tick_at
            ? max(0, (int) $match->last_tick_at->diffInSeconds($now, false))
            : $effectiveInterval;

        $hasOverdueTransition = false;
        if ($secondsSinceLastTick >= 2 && $secondsSinceLastTick < $effectiveInterval) {
            $hasOverdueTransition = $match->flights()
                ->where(function ($q) use ($now): void {
                    $q->where(fn ($b) => $b->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED])->where('departed_at', '<=', $now))
                        ->orWhere(fn ($f) => $f->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::RETURNING, FlightStatusEnum::DIVERTING, FlightStatusEnum::OFFBOARDING])->where('landed_at', '<=', $now));
                })
                ->exists()
                || $match->atcRequests()
                    ->where('status', AtcRequestStatusEnum::PENDING)
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now)
                    ->exists();
        }

        if ($secondsSinceLastTick < $effectiveInterval && ! $hasOverdueTransition) {
            return false;
        }

        return $this->tickMatch($match);
    }

    /**
     * Pauses or resumes a Singleplayer match, shifting ALL live deadlines, trajectories,
     * weather storm timers, ATC request expiries, P2F conversions, and AI memory timers on resume!
     */
    public function togglePause(GameMatch $match): GameMatch
    {
        $match->refresh();
        if (! $match->isSingleplayer() || $match->status !== MatchStatusEnum::ACTIVE) {
            return $match;
        }

        if (! $match->is_paused) {
            $match->update([
                'is_paused' => true,
                'paused_at' => now(),
            ]);

            return $match->fresh();
        }

        $pausedSec = $match->paused_at ? max(0, (int) $match->paused_at->diffInSeconds(now(), false)) : 0;

        if ($pausedSec > 0) {
            if ($match->ends_at) {
                $match->ends_at = $match->ends_at->copy()->addSeconds($pausedSec);
            }

            // 1. Shift all active flights & their 4D trajectories cleanly!
            $activeStatuses = [
                FlightStatusEnum::BOARDING,
                FlightStatusEnum::DELAYED,
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
                FlightStatusEnum::OFFBOARDING,
            ];

            foreach ($match->flights()->whereIn('status', $activeStatuses)->get() as $fl) {
                $shiftedTraj = $this->trajectoryBuilder->shiftTrajectoryForPause($fl, $pausedSec);
                $fl->update([
                    'trajectory_json' => ! empty($shiftedTraj) ? $shiftedTraj : $fl->trajectory_json,
                    'taxi_out_at' => $fl->taxi_out_at?->copy()->addSeconds($pausedSec),
                    'departed_at' => $fl->departed_at?->copy()->addSeconds($pausedSec),
                    'airborne_at' => $fl->airborne_at?->copy()->addSeconds($pausedSec),
                    'touchdown_at' => $fl->touchdown_at?->copy()->addSeconds($pausedSec),
                    'arrived_gate_at' => $fl->arrived_gate_at?->copy()->addSeconds($pausedSec),
                    'landed_at' => $fl->landed_at?->copy()->addSeconds($pausedSec),
                    'tcas_alert_until' => $fl->tcas_alert_until?->copy()->addSeconds($pausedSec),
                    'holding_until' => $fl->holding_until?->copy()->addSeconds($pausedSec),
                    'emergency_started_at' => $fl->emergency_started_at?->copy()->addSeconds($pausedSec),
                    'emergency_deadline_at' => $fl->emergency_deadline_at?->copy()->addSeconds($pausedSec),
                    'return_started_at' => $fl->return_started_at?->copy()->addSeconds($pausedSec),
                ]);
            }

            // 2. Shift schedules
            foreach ($match->flightSchedules()->where('is_active', true)->whereNotNull('next_departure_at')->get() as $sc) {
                $sc->update(['next_departure_at' => $sc->next_departure_at->copy()->addSeconds($pausedSec)]);
            }

            // 3. Shift maintenance AND P2F conversion timers!
            foreach ($match->airlineAirplanes()->whereIn('status', [AirlineAirplaneStatusEnum::MAINTENANCE, AirlineAirplaneStatusEnum::P2F_CONVERTING])->get() as $ac) {
                $ac->update([
                    'maintenance_ends_at' => $ac->maintenance_ends_at?->copy()->addSeconds($pausedSec),
                    'p2f_completes_at' => $ac->p2f_completes_at?->copy()->addSeconds($pausedSec),
                ]);
            }

            // 4. Shift open ATC requests expiry timers so human Tower timeouts don't expire during pause!
            foreach ($match->atcRequests()->where('status', AtcRequestStatusEnum::PENDING)->whereNotNull('expires_at')->get() as $req) {
                $req->update(['expires_at' => $req->expires_at->copy()->addSeconds($pausedSec)]);
            }

            // 5. Shift freight orders, sanctions, NOTAMs, airport storms/events, bankruptcy grace
            foreach ($match->freightOrders()->where('status', 'open')->whereNotNull('deadline_at')->get() as $fo) {
                $fo->update(['deadline_at' => $fo->deadline_at->copy()->addSeconds($pausedSec)]);
            }

            foreach ($match->sanctions()->where('is_active', true)->whereNotNull('ends_at')->get() as $sn) {
                $sn->update(['ends_at' => $sn->ends_at->copy()->addSeconds($pausedSec)]);
            }

            foreach ($match->notams()->where(fn ($q) => $q->where('is_active', true)->orWhere('cooldown_ends_at', '>', now()))->get() as $nt) {
                $nt->update([
                    'ends_at' => $nt->is_active && $nt->ends_at ? $nt->ends_at->copy()->addSeconds($pausedSec) : $nt->ends_at,
                    'cooldown_ends_at' => $nt->cooldown_ends_at?->copy()->addSeconds($pausedSec),
                ]);
            }

            foreach ($match->matchAirports()->get() as $ma) {
                $maUpdates = [];
                if ($ma->storm_until && $ma->storm_until->isFuture()) {
                    $maUpdates['storm_until'] = $ma->storm_until->copy()->addSeconds($pausedSec);
                }
                if ($ma->event_boost_until && $ma->event_boost_until->isFuture()) {
                    $maUpdates['event_boost_until'] = $ma->event_boost_until->copy()->addSeconds($pausedSec);
                }
                if (! empty($maUpdates)) {
                    $ma->update($maUpdates);
                }
            }

            foreach ($match->airlines()->where('is_bankrupt_grace', true)->whereNotNull('grace_ends_at')->get() as $al) {
                $al->update(['grace_ends_at' => $al->grace_ends_at->copy()->addSeconds($pausedSec)]);
            }

            // 6. Shift Weather storm cells & Offline AI memory timers!
            try {
                $this->weather->shiftWeatherTimersForPause($match, $pausedSec);
            } catch (\Throwable $e) {
                Log::warning("Weather pause shift skipped for match {$match->id}: {$e->getMessage()}");
            }

            try {
                if (method_exists($this->aiEngine, 'shiftAiMemoryTimers')) {
                    $this->aiEngine->shiftAiMemoryTimers($match, $pausedSec);
                }
            } catch (\Throwable $e) {
                Log::warning("AI memory pause shift skipped for match {$match->id}: {$e->getMessage()}");
            }
        }

        $match->is_paused = false;
        $match->paused_at = null;
        $match->last_tick_at = now();
        $match->save();

        return $match->fresh();
    }

    /**
     * Changes Singleplayer speed multiplier across ALL allowed speeds (0.0167 [1x real-time] .. 4.0 [240x])
     * and smoothly rescales active flight trajectories, boarding/delayed flights, holding & emergency timers!
     */
    public function setSpeedMultiplier(GameMatch $match, float|int $multiplier): GameMatch
    {
        $match->refresh();
        if (! $match->isSingleplayer() || $match->status !== MatchStatusEnum::ACTIVE) {
            return $match;
        }

        $allowed = array_map('floatval', config('game.singleplayer.allowed_speed_multipliers', [0.0167, 0.1667, 0.5, 1.0, 2.0, 4.0]));
        $target = (float) $multiplier;
        $matched = null;
        foreach ($allowed as $cand) {
            if (abs($cand - $target) <= 0.002) {
                $matched = $cand;
                break;
            }
        }
        $newMult = $matched ?? 1.0;

        $oldMult = max(0.0167, (float) ($match->speed_multiplier ?: 1.0));
        if (abs($oldMult - $newMult) < 0.0001) {
            return $match;
        }

        $oldTimeScale = $match->effectiveTimeScale();
        $match->update(['speed_multiplier' => $newMult]);
        $match->refresh();
        $newTimeScale = $match->effectiveTimeScale();

        $ratio = $oldTimeScale / max(0.0167, $newTimeScale);
        $now = now();
        $groundCfg = config('game.atc_ground_phases', []);

        $activeStatuses = [
            FlightStatusEnum::BOARDING,
            FlightStatusEnum::DELAYED,
            FlightStatusEnum::FLYING,
            FlightStatusEnum::HOLDING,
            FlightStatusEnum::RETURNING,
            FlightStatusEnum::DIVERTING,
            FlightStatusEnum::OFFBOARDING,
        ];

        foreach ($match->flights()->whereIn('status', $activeStatuses)->get() as $fl) {
            $rescaledTraj = $this->trajectoryBuilder->rescaleTrajectoryForSpeedChange($fl, $oldTimeScale, $newTimeScale, $now);

            $updates = [];
            if (! empty($rescaledTraj['segments'])) {
                $updates['trajectory_json'] = $rescaledTraj;
                if (isset($rescaledTraj['taxi_out_at_ms'])) {
                    $updates['taxi_out_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['taxi_out_at_ms'], config('app.timezone'));
                }
                if (isset($rescaledTraj['departed_at_ms'])) {
                    $updates['departed_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['departed_at_ms'], config('app.timezone'));
                }
                if (isset($rescaledTraj['airborne_ms'])) {
                    $updates['airborne_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['airborne_ms'], config('app.timezone'));
                }
                if (isset($rescaledTraj['touchdown_ms'])) {
                    $updates['touchdown_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['touchdown_ms'], config('app.timezone'));
                }
                if (isset($rescaledTraj['arrived_gate_ms'])) {
                    $updates['arrived_gate_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['arrived_gate_ms'], config('app.timezone'));
                }
                if (isset($rescaledTraj['end_ms'])) {
                    $updates['landed_at'] = Carbon::createFromTimestampMs((int) $rescaledTraj['end_ms'], config('app.timezone'));
                }
            } elseif ($fl->landed_at && $fl->landed_at->isFuture()) {
                // Fallback for legacy flights without trajectory_json using fixed atc_ground_phases.*_game_sec keys!
                $remSec = max(1, (int) $now->diffInSeconds($fl->landed_at, false));
                $newRem = max(3, (int) round($remSec * $ratio));

                $toRollSec = max(2, (int) round(((int) ($groundCfg['takeoff_roll_game_sec'] ?? 42)) / max(1.0, $newTimeScale)));
                $ldRollSec = max(2, (int) round(((int) ($groundCfg['landing_roll_game_sec'] ?? 36)) / max(1.0, $newTimeScale)));
                $txInSec = max(2, (int) round(240.0 / max(1.0, $newTimeScale)));
                $offbSec = max(2, (int) round((((int) ($groundCfg['offboarding_game_min_base'] ?? 10)) * 60.0) / max(1.0, $newTimeScale)));

                if (in_array($fl->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true) && $fl->departed_at && $fl->departed_at->isFuture()) {
                    $depRem = max(1, (int) $now->diffInSeconds($fl->departed_at, false));
                    $newDep = $now->copy()->addSeconds(max(2, (int) round($depRem * $ratio)));
                    $newLand = $now->copy()->addSeconds($newRem);
                    $updates['taxi_out_at'] = $fl->taxi_out_at && $fl->taxi_out_at->isFuture()
                        ? $now->copy()->addSeconds(max(1, (int) round($now->diffInSeconds($fl->taxi_out_at, false) * $ratio)))
                        : $fl->taxi_out_at;
                    $updates['departed_at'] = $newDep;
                    $updates['airborne_at'] = $newDep->copy()->addSeconds($toRollSec);
                    $updates['touchdown_at'] = $newLand->copy()->subSeconds($offbSec + $txInSec + $ldRollSec);
                    $updates['arrived_gate_at'] = $newLand->copy()->subSeconds($offbSec);
                    $updates['landed_at'] = $newLand;
                } else {
                    $totalOld = max(1, (int) $fl->departed_at->diffInSeconds($fl->landed_at, false));
                    $totalNew = max($newRem + 1, (int) round($totalOld * $ratio));
                    $elapsedNew = max(0, $totalNew - $newRem);
                    $newDep = $now->copy()->subSeconds($elapsedNew);
                    $newLand = $now->copy()->addSeconds($newRem);
                    $updates['departed_at'] = $newDep;
                    $updates['airborne_at'] = $newDep->copy()->addSeconds($toRollSec);
                    $updates['touchdown_at'] = $newLand->copy()->subSeconds($offbSec + $txInSec + $ldRollSec);
                    $updates['arrived_gate_at'] = $newLand->copy()->subSeconds($offbSec);
                    $updates['landed_at'] = $newLand;
                }
            }

            if ($fl->holding_until && $fl->holding_until->isFuture()) {
                $hRem = max(1, (int) $now->diffInSeconds($fl->holding_until, false));
                $updates['holding_until'] = $now->copy()->addSeconds(max(2, (int) round($hRem * $ratio)));
            }
            if ($fl->emergency_deadline_at && $fl->emergency_deadline_at->isFuture()) {
                $eRem = max(1, (int) $now->diffInSeconds($fl->emergency_deadline_at, false));
                $updates['emergency_deadline_at'] = $now->copy()->addSeconds(max(5, (int) round($eRem * $ratio)));
            }

            if (! empty($updates)) {
                $fl->update($updates);
            }
        }

        // Rescale upcoming scheduled departures
        foreach ($match->flightSchedules()->where('is_active', true)->whereNotNull('next_departure_at')->get() as $sc) {
            if ($sc->next_departure_at->isFuture()) {
                $rem = max(1, (int) $now->diffInSeconds($sc->next_departure_at, false));
                $sc->update(['next_departure_at' => $now->copy()->addSeconds(max(2, (int) round($rem * $ratio)))]);
            }
        }

        // Rescale active NOTAMs & NOTAM cooldowns
        foreach ($match->notams()->where(fn ($q) => $q->where('is_active', true)->orWhere('cooldown_ends_at', '>', $now))->get() as $nt) {
            $ntUpdates = [];
            if ($nt->is_active && $nt->ends_at && $nt->ends_at->isFuture()) {
                $rem = max(1, (int) $now->diffInSeconds($nt->ends_at, false));
                $ntUpdates['ends_at'] = $now->copy()->addSeconds(max(5, (int) round($rem * $ratio)));
            }
            if ($nt->cooldown_ends_at && $nt->cooldown_ends_at->isFuture()) {
                $cRem = max(1, (int) $now->diffInSeconds($nt->cooldown_ends_at, false));
                $ntUpdates['cooldown_ends_at'] = $now->copy()->addSeconds(max(10, (int) round($cRem * $ratio)));
            }
            if (isset($ntUpdates['ends_at'], $ntUpdates['cooldown_ends_at']) && $ntUpdates['cooldown_ends_at']->lt($ntUpdates['ends_at'])) {
                $ntUpdates['cooldown_ends_at'] = $ntUpdates['ends_at']->copy()->addSeconds(10);
            }
            if (! empty($ntUpdates)) {
                $nt->update($ntUpdates);
            }
        }

        // Rescale active Sanctions
        foreach ($match->sanctions()->where('is_active', true)->whereNotNull('ends_at')->where('ends_at', '>', $now)->get() as $sn) {
            $rem = max(1, (int) $now->diffInSeconds($sn->ends_at, false));
            $sn->update(['ends_at' => $now->copy()->addSeconds(max(10, (int) round($rem * $ratio)))]);
        }

        // Rescale Maintenance & P2F conversion completion timers
        foreach ($match->airlineAirplanes()->whereIn('status', [AirlineAirplaneStatusEnum::MAINTENANCE, AirlineAirplaneStatusEnum::P2F_CONVERTING])->get() as $ac) {
            $acUpdates = [];
            if ($ac->maintenance_ends_at && $ac->maintenance_ends_at->isFuture()) {
                $rem = max(1, (int) $now->diffInSeconds($ac->maintenance_ends_at, false));
                $acUpdates['maintenance_ends_at'] = $now->copy()->addSeconds(max(5, (int) round($rem * $ratio)));
            }
            if ($ac->p2f_completes_at && $ac->p2f_completes_at->isFuture()) {
                $rem = max(1, (int) $now->diffInSeconds($ac->p2f_completes_at, false));
                $acUpdates['p2f_completes_at'] = $now->copy()->addSeconds(max(5, (int) round($rem * $ratio)));
            }
            if (! empty($acUpdates)) {
                $ac->update($acUpdates);
            }
        }

        // Rescale Bankruptcy Grace deadlines
        foreach ($match->airlines()->where('is_bankrupt_grace', true)->whereNotNull('grace_ends_at')->where('grace_ends_at', '>', $now)->get() as $al) {
            $rem = max(1, (int) $now->diffInSeconds($al->grace_ends_at, false));
            $al->update(['grace_ends_at' => $now->copy()->addSeconds(max(15, (int) round($rem * $ratio)))]);
        }

        // Rescale open Freight / Charter Order deadlines
        foreach ($match->freightOrders()->where('status', 'open')->whereNotNull('deadline_at')->where('deadline_at', '>', $now)->get() as $fo) {
            $rem = max(1, (int) $now->diffInSeconds($fo->deadline_at, false));
            $fo->update(['deadline_at' => $now->copy()->addSeconds(max(15, (int) round($rem * $ratio)))]);
        }

        return $match->fresh();
    }

    /**
     * Fast-forwards active flights, trajectories, schedules, maintenance, P2F conversions, and ATC timers
     * by $gameMinutes before executing a full simulation tick (used by manual dashboard step & tests).
     */
    public function fastForwardMatch(GameMatch $match, int $gameMinutes = 15): bool
    {
        $match->refresh();
        if ($match->status !== MatchStatusEnum::ACTIVE) {
            return false;
        }

        $timeScale = max(1.0, $match->effectiveTimeScale());
        $shiftRealSeconds = max(1, (int) round($gameMinutes * (60.0 / $timeScale)));
        $shiftMs = $shiftRealSeconds * 1000;

        $activeStatuses = [
            FlightStatusEnum::BOARDING,
            FlightStatusEnum::DELAYED,
            FlightStatusEnum::FLYING,
            FlightStatusEnum::HOLDING,
            FlightStatusEnum::RETURNING,
            FlightStatusEnum::DIVERTING,
            FlightStatusEnum::OFFBOARDING,
        ];

        $activeFlights = $match->flights()->whereIn('status', $activeStatuses)->get();

        foreach ($activeFlights as $flight) {
            $traj = is_array($flight->trajectory_json) ? $flight->trajectory_json : null;
            if (is_array($traj) && ! empty($traj['segments'])) {
                foreach (['start_ms', 'taxi_out_at_ms', 'departed_at_ms', 'airborne_ms', 'touchdown_ms', 'arrived_gate_ms', 'end_ms'] as $k) {
                    if (isset($traj[$k]) && is_numeric($traj[$k])) {
                        $traj[$k] = (int) $traj[$k] - $shiftMs;
                    }
                }
                foreach ($traj['segments'] as &$seg) {
                    if (isset($seg['start_ms'])) {
                        $seg['start_ms'] = (int) $seg['start_ms'] - $shiftMs;
                    }
                    if (isset($seg['end_ms'])) {
                        $seg['end_ms'] = (int) $seg['end_ms'] - $shiftMs;
                    }
                }
                unset($seg);
            }

            $flight->update([
                'trajectory_json' => $traj,
                'taxi_out_at' => $flight->taxi_out_at?->copy()->subSeconds($shiftRealSeconds),
                'departed_at' => $flight->departed_at?->copy()->subSeconds($shiftRealSeconds),
                'airborne_at' => $flight->airborne_at?->copy()->subSeconds($shiftRealSeconds),
                'touchdown_at' => $flight->touchdown_at?->copy()->subSeconds($shiftRealSeconds),
                'arrived_gate_at' => $flight->arrived_gate_at?->copy()->subSeconds($shiftRealSeconds),
                'landed_at' => $flight->landed_at?->copy()->subSeconds($shiftRealSeconds),
                'tcas_alert_until' => $flight->tcas_alert_until?->copy()->subSeconds($shiftRealSeconds),
                'holding_until' => $flight->holding_until?->copy()->subSeconds($shiftRealSeconds),
                'emergency_deadline_at' => $flight->emergency_deadline_at?->copy()->subSeconds($shiftRealSeconds),
            ]);
        }

        foreach ($match->flightSchedules()->where('is_active', true)->whereNotNull('next_departure_at')->get() as $schedule) {
            $schedule->update([
                'next_departure_at' => $schedule->next_departure_at->copy()->subSeconds($shiftRealSeconds),
            ]);
        }

        foreach ($match->airlineAirplanes()->whereIn('status', [AirlineAirplaneStatusEnum::MAINTENANCE, AirlineAirplaneStatusEnum::P2F_CONVERTING])->get() as $aircraft) {
            $aircraft->update([
                'maintenance_ends_at' => $aircraft->maintenance_ends_at?->copy()->subSeconds($shiftRealSeconds),
                'p2f_completes_at' => $aircraft->p2f_completes_at?->copy()->subSeconds($shiftRealSeconds),
            ]);
        }

        return $this->tickMatch($match, $gameMinutes);
    }

    public function tickAllMatches(?int $forcedElapsedGameMinutes = null): int
    {
        $dueToStart = GameMatch::where('status', MatchStatusEnum::LOBBY)
            ->whereNotNull('scheduled_start_at')
            ->where('scheduled_start_at', '<=', now())
            ->get();

        foreach ($dueToStart as $lobbyMatch) {
            if ($lobbyMatch->airlines()->count() >= (int) config('game.min_players_to_start', 2)) {
                try {
                    $this->lifecycle->startMatch($lobbyMatch);
                } catch (\Throwable $e) {
                    Log::warning("Failed auto-starting match {$lobbyMatch->id}: {$e->getMessage()}");
                }
            }
        }

        $activeMatches = GameMatch::where('status', MatchStatusEnum::ACTIVE)->get();
        $processed = 0;

        foreach ($activeMatches as $match) {
            if ($this->tickMatch($match, $forcedElapsedGameMinutes)) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * Full Wave 2 simulation tick pipeline:
     * Weather -> NOTAMs/Contracts/Sanctions -> Maintenance & P2F -> World Events -> Demand Pools ->
     * Flight Spawns/Boarding -> Ground/FIR/Takeoffs/Holding/Arrivals -> TCAS & Fuel ->
     * Mid-Flight Emergencies -> Interactive ATC & AI Tower Fallback -> Leases & Fixed Opex ->
     * Offline AI -> Leaderboard -> Match End & Broadcast.
     */
    public function tickMatch(GameMatch $match, ?int $forcedElapsedGameMinutes = null): bool
    {
        $lock = Cache::lock("match-tick:{$match->id}", 25);
        if (! $lock->get()) {
            return false;
        }

        try {
            $match->refresh();
            if ($match->status !== MatchStatusEnum::ACTIVE || ($match->is_paused && $forcedElapsedGameMinutes === null)) {
                return false;
            }

            $now = now();
            $previousClock = (int) $match->game_clock_minutes;
            $elapsedRealSec = $match->last_tick_at ? max(0, (int) $match->last_tick_at->diffInSeconds($now, false)) : 15;
            $effectiveScale = max(0.0167, $match->effectiveTimeScale());
            $rawDeltaGameMin = $elapsedRealSec * ($effectiveScale / 60.0);
            $deltaGameMin = $forcedElapsedGameMinutes ?? max(1, (int) round($rawDeltaGameMin));
            $gameHoursDelta = max($deltaGameMin / 60.0, $rawDeltaGameMin / 60.0);

            $match->update([
                'game_clock_minutes' => $previousClock + $deltaGameMin,
                'last_tick_at' => $now,
            ]);

            $match->refresh();

            self::$activeTickMatchId = (int) $match->id;
            self::$activeTickNow = $now;
            self::$tickFlightEvalCache = [];

            $this->finance->withDeferredLeaderboard($match, function () use ($match, $previousClock, $deltaGameMin, $gameHoursDelta): void {
                // 1. Real Weather / METAR / Jetstream / En-route Storm Cells
                $this->weather->ensureAndTickWeather($match, $gameHoursDelta);

                // 2. Contract / Sanction / NOTAM Expirations
                $this->contracts->expireStaleContracts($match);
                $this->diplomacy->expireSanctions($match);
                $this->notams->expireNotams($match);

                // 3. Maintenance & P2F Completions
                $this->fleet->processCompletedMaintenance($match);
                $this->fleet->processP2fCompletions($match);

                // 4. Seasons, Global Fuel Index, World Events & Split Cargo/VIP Charter Board
                $this->worldEvents->processDynamicWorld($match, $previousClock);

                // 5. Demand Pool Regeneration (strict 2-mode + GDP weights + hemispheres)
                if (method_exists($this->competition, 'replenishDemandPools')) {
                    $this->competition->replenishDemandPools($match, $gameHoursDelta);
                } else {
                    $this->competition->regeneratePools($match);
                }

                // 6. Spawn due recurring flights & allocate boarding demand
                $this->flights->spawnScheduledFlights($match);
                $this->competition->allocateBoardingFlights($match);

                // 7. Ground/FIR transitions, takeoffs, holding-first slot saturation, normal & returning arrivals
                $this->flights->processGroundAndFirTransitions($match);
                $this->flights->processTakeoffs($match);
                $this->flights->processInFlightSlotSaturation($match);
                $this->flights->processLandings($match);
                $this->flights->processReturningLandings($match);

                // 8. Interactive ATC Requests, Expired Human-Tower Offline Fallback (BEFORE fuel/emergency crash checks!)
                $this->atcRequests->processPendingAndAutoPilotRequests($match);

                // 9. TCAS II Smooth Separation & Proactive ICAO Fuel Monitoring
                $this->safety->processFuelMonitoring($match);
                $this->safety->processTcasAndCollisions($match, (float) $deltaGameMin);

                // 10. Mid-Flight Emergencies, Fire Deadlines & Emergency Diversion Arrivals
                $this->emergencies->evaluateAndTriggerMidFlightEmergencies($match, (float) $deltaGameMin);

                // 11. Hourly Leases, Fixed Fleet Opex, 7.5% APR Loan Interest & Bankruptcy Shield
                if (method_exists($this->fleet, 'billHourlyLeasesAndFixedOpex')) {
                    $this->fleet->billHourlyLeasesAndFixedOpex($match);
                } else {
                    $this->fleet->processLeasesTick($match);
                }
                $this->finance->accrueLoanInterest($match, $deltaGameMin);
                $this->finance->enforceExpiredGracePeriods($match);

                // 12. 100% Offline AI Rivals Autonomous Engine
                if ($match->isSingleplayer() || $match->airlines()->where('is_ai', true)->exists()) {
                    $this->aiEngine->processMatchAiTick($match);
                }

                // 13. Mark leaderboard dirty for single consolidated recalculation at callback boundary
                $this->finance->recalculateMatchLeaderboard($match);
            });

            // 14. Check if match end time has passed
            if ($match->ends_at && $now->gte($match->ends_at)) {
                $this->lifecycle->finishMatch($match);
            }

            // 15. Broadcast live state update over Reverb (safe no-op if broadcast driver is null/log)
            try {
                event(new MatchStateTicked($match));
            } catch (\Throwable $e) {
                Log::debug("Broadcast skipped for match {$match->id}: {$e->getMessage()}");
            }

            return true;
        } finally {
            self::clearTickFlightEvalCache();
            $lock->release();
        }
    }
}
