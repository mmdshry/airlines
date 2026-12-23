<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Enums\SeasonEnum;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use App\Models\RouteDemandPool;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class MatchLifecycleService
{
    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
    ) {}

    public function createMatch(
        User $creator,
        string $name,
        MatchTypeEnum $type = MatchTypeEnum::PRIVATE,
        int $durationDays = 4,
        int $maxPlayers = 20,
        ?\DateTimeInterface $scheduledStartAt = null,
    ): GameMatch {
        if (! in_array($durationDays, config('game.allowed_durations_days', [2, 4, 7]), true)) {
            $durationDays = 4;
        }
        $maxPlayers = max(2, min(20, $maxPlayers));

        return DB::transaction(function () use ($creator, $name, $type, $durationDays, $maxPlayers, $scheduledStartAt): GameMatch {
            do {
                $code = strtoupper(Str::random(6));
            } while (GameMatch::where('invite_code', $code)->exists());

            $match = GameMatch::create([
                'name' => $name,
                'invite_code' => $code,
                'type' => $type,
                'status' => MatchStatusEnum::LOBBY,
                'duration_days' => $durationDays,
                'time_scale' => (int) config('game.time_scale', 60),
                'speed_multiplier' => 1.0000,
                'max_players' => $maxPlayers,
                'starting_cash' => (int) config('game.starting_cash', 50_000_000),
                'scheduled_start_at' => $scheduledStartAt,
                'current_season' => SeasonEnum::SPRING,
                'global_fuel_index' => 1.000,
                'created_by_user_id' => $creator->id,
            ]);

            $rwyL1 = config('game.airport_modules.runway_atc.1', []);
            $neutral = config('game.neutral_airport', []);
            $fees = config('game.airport_fees', []);

            // Instantiate all 20 world hub airports with symmetric Level-1 real-world aviation modules & tariffs
            $airports = Airport::all();
            foreach ($airports as $airport) {
                MatchAirport::create([
                    'game_match_id' => $match->id,
                    'airport_id' => $airport->id,
                    'owner_airline_id' => null,
                    'runway_level' => 1,
                    'ils_level' => 1,
                    'passenger_terminal_level' => 1,
                    'cargo_terminal_level' => 1,
                    'transit_hub_level' => 1,
                    'mro_level' => 1,
                    'used_slots' => 0,
                    'used_pax_slots' => 0,
                    'used_cargo_slots' => 0,
                    'max_slots' => (int) ($rwyL1['max_slots'] ?? 6),
                    'pax_slots' => (int) ($rwyL1['pax_slots'] ?? 4),
                    'cargo_slots' => (int) ($rwyL1['cargo_slots'] ?? 2),
                    'default_landing_fee_per_ton' => (int) ($neutral['landing_fee_per_ton'] ?? $fees['landing_fee_per_ton']['default'] ?? 14),
                    'pax_terminal_fee' => (int) ($neutral['pax_terminal_fee_per_pax'] ?? $fees['pax_terminal_fee_per_pax']['default'] ?? 28),
                    'cargo_handling_fee' => (int) ($neutral['cargo_handling_fee_per_ton'] ?? $fees['cargo_handling_fee_per_ton']['default'] ?? 95),
                    'default_revenue_share_pct' => 0.0,
                    'default_transit_fee_per_pax' => (int) ($neutral['transit_fee_per_pax'] ?? 28),
                ]);
            }

            return $match;
        });
    }

    public function joinMatch(GameMatch $match, User $user, int $airportId, ?string $customAirlineName = null): Airline
    {
        if ($match->status !== MatchStatusEnum::LOBBY) {
            throw new RuntimeException('این مسابقه قبلاً شروع شده یا به پایان رسیده است.');
        }

        if ($match->airlines()->where('user_id', $user->id)->exists()) {
            throw new RuntimeException('شما قبلاً وارد این اتاق مسابقه شده‌اید.');
        }

        if ($match->airlines()->count() >= $match->max_players) {
            throw new RuntimeException('ظرفیت این اتاق مسابقه تکمیل شده است.');
        }

        return DB::transaction(function () use ($match, $user, $airportId, $customAirlineName): Airline {
            $matchAirport = MatchAirport::where('game_match_id', $match->id)
                ->where('airport_id', $airportId)
                ->lockForUpdate()
                ->with('airport')
                ->firstOrFail();

            if ($matchAirport->owner_airline_id !== null) {
                throw new RuntimeException('این کشور و فرودگاه قبلاً توسط بازیکن دیگری انتخاب شده است.');
            }

            $airport = $matchAirport->airport;

            $airline = Airline::create([
                'game_match_id' => $match->id,
                'user_id' => $user->id,
                'name' => $customAirlineName ?: $airport->default_airline_name,
                'iata_code' => $airport->default_airline_iata,
                'icao_code' => $airport->default_airline_icao,
                'callsign' => $airport->default_airline_callsign,
                'logo' => $airport->default_airline_logo,
                'reputation' => 75.0,
                'diplomatic_score' => 80.0,
                'net_worth_cached' => $match->starting_cash,
            ]);

            $matchAirport->update(['owner_airline_id' => $airline->id]);

            // Deposit symmetric starting cash ($50M standard)
            $this->finance->deposit($airline, (int) $match->starting_cash, 'starting_capital', 'سرمایه نقدی شروع مسابقه');

            // Grant 1 symmetric starter passenger plane (Boeing 737-700, strict PASSENGER mode, zero belly cargo)
            $starterModel = Airplane::where('slug', config('game.starter_airplane_slug', 'boeing-737-700'))->first()
                ?? Airplane::where('category', 'narrowbody')->orderBy('purchase_price')->firstOrFail();

            $seats = $this->computeCabinSeats($starterModel, CabinLayoutEnum::BALANCED);

            AirlineAirplane::create([
                'game_match_id' => $match->id,
                'owner_airline_id' => $airline->id,
                'operator_airline_id' => $airline->id,
                'airplane_id' => $starterModel->id,
                'current_match_airport_id' => $matchAirport->id,
                'callsign' => $this->geo->generateCallsign($airline, $starterModel),
                'cabin_layout' => CabinLayoutEnum::BALANCED,
                'flight_mode' => FlightModeEnum::PASSENGER,
                'service_tier' => FlightSubModeEnum::REGULAR,
                'eco_seats' => $seats['eco'],
                'biz_seats' => $seats['biz'],
                'vip_seats' => $seats['vip'],
                'cargo_capacity_kg' => 0,
                'condition' => 100.0,
                'total_flight_hours' => 0.0,
                'total_flight_cycles' => 0,
                'fh_since_check_a' => 0.0,
                'fh_since_check_c' => 0.0,
                'auto_maintenance_threshold' => 75,
                'status' => AirlineAirplaneStatusEnum::IDLE,
                'purchase_value' => (int) $starterModel->purchase_price,
                'is_starter' => true,
            ]);

            $this->finance->recalculateMatchLeaderboard($match);

            return $airline;
        });
    }

    public function startMatch(GameMatch $match, bool $allowSinglePlayerDemo = false): GameMatch
    {
        if ($match->status !== MatchStatusEnum::LOBBY) {
            throw new RuntimeException('مسابقه در وضعیت لابی نیست.');
        }

        $minPlayers = $allowSinglePlayerDemo ? 1 : (int) config('game.min_players_to_start', 2);
        if ($match->airlines()->count() < $minPlayers) {
            throw new RuntimeException("حداقل {$minPlayers} بازیکن برای شروع مسابقه لازم است.");
        }

        return DB::transaction(function () use ($match): GameMatch {
            $now = now();
            $match->update([
                'status' => MatchStatusEnum::ACTIVE,
                'starts_at' => $now,
                'ends_at' => $now->copy()->addDays($match->duration_days),
                'last_tick_at' => $now,
                'game_clock_minutes' => 0,
            ]);

            $this->initializeDemandPools($match);
            $this->finance->recalculateMatchLeaderboard($match);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'type' => MatchEventTypeEnum::MATCH_STATUS,
                'severity' => 'success',
                'title_fa' => 'آغاز مسابقه!',
                'description_fa' => "مسابقه «{$match->name}» با حضور {$match->airlines()->count()} ایرلاین آغاز شد. سرعت شبیه‌سازی روی {$match->effectiveSpeedLabel()} تنظیم شده است.",
            ]);

            return $match->fresh();
        });
    }

    public function initializeDemandPools(GameMatch $match): void
    {
        $airports = $match->matchAirports()->with('airport')->get();
        $rows = [];
        $now = now();

        foreach ($airports as $origin) {
            $wOrig = max(0.40, (float) ($origin->airport?->demand_weight ?? 1.0));
            foreach ($airports as $dest) {
                if ($origin->id === $dest->id) {
                    continue;
                }
                $wDest = max(0.40, (float) ($dest->airport?->demand_weight ?? 1.0));
                $dist = $this->geo->distanceKm($origin->airport, $dest->airport);
                $distGravity = max(0.45, min(1.50, 4200.0 / max(1200, $dist)));
                $gravity = $distGravity * sqrt($wOrig * $wDest);

                // Realistic initial ~4h seed with ~88% Eco / ~10.5% Biz / ~1.5% VIP shares
                $rows[] = [
                    'game_match_id' => $match->id,
                    'origin_match_airport_id' => $origin->id,
                    'destination_match_airport_id' => $dest->id,
                    'distance_km' => $dist,
                    'economy_pax' => max(20, (int) round(220 * $gravity)),
                    'business_pax' => max(4, (int) round(26 * $gravity)),
                    'vip_pax' => max(2, (int) round(4 * $gravity)),
                    'general_cargo_kg' => max(4000, (int) round(48_000 * $gravity)),
                    'express_cargo_kg' => max(1200, (int) round(13_000 * $gravity)),
                    'last_regenerated_game_min' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($rows)) {
            RouteDemandPool::insertOrIgnore($rows);
        }
    }

    public function finishMatch(GameMatch $match): GameMatch
    {
        if ($match->status === MatchStatusEnum::FINISHED) {
            return $match;
        }

        return DB::transaction(function () use ($match): GameMatch {
            $this->finance->recalculateMatchLeaderboard($match);
            $ranked = $match->airlines()->with('user')->orderBy('rank_cached')->get();
            $winner = $ranked->first();

            $match->update([
                'status' => MatchStatusEnum::FINISHED,
                'winner_airline_id' => $winner?->id,
            ]);

            // Singleplayer is strictly isolated from official Multiplayer Global ELO
            if ($match->isSingleplayer()) {
                $matchDifficulty = (string) ($match->ai_config['difficulty'] ?? 'professional');
                foreach ($ranked as $idx => $airline) {
                    $user = $airline->user;
                    $elo = (int) $user->elo_rating;
                    $airline->update([
                        'elo_before' => $elo,
                        'elo_after' => $elo,
                        'elo_delta' => 0,
                    ]);

                    if (! $airline->is_ai && ! $user->is_bot) {
                        $won = $idx === 0;
                        $winsMap = is_array($user->sp_wins_by_difficulty) ? $user->sp_wins_by_difficulty : [];
                        if ($won) {
                            $winsMap[$matchDifficulty] = ((int) ($winsMap[$matchDifficulty] ?? 0)) + 1;
                        }
                        $user->update([
                            'sp_matches_played' => $user->sp_matches_played + 1,
                            'sp_matches_won' => $user->sp_matches_won + ($won ? 1 : 0),
                            'sp_wins_by_difficulty' => $winsMap,
                        ]);
                    }
                }
            } else {
                // Multi-player pairwise Elo update (human ranked matches only)
                $n = $ranked->count();
                if ($n >= 2) {
                    $kFactor = 32.0 / max(1, $n - 1);
                    $deltas = [];
                    foreach ($ranked as $a) {
                        $deltas[$a->user_id] = 0.0;
                    }

                    for ($i = 0; $i < $n; $i++) {
                        for ($j = $i + 1; $j < $n; $j++) {
                            $playerA = $ranked[$i]->user;
                            $playerB = $ranked[$j]->user;
                            $expectedA = 1.0 / (1.0 + (10 ** (($playerB->elo_rating - $playerA->elo_rating) / 400.0)));
                            $scoreA = $ranked[$i]->net_worth_cached === $ranked[$j]->net_worth_cached ? 0.5 : 1.0;

                            $deltas[$playerA->id] += $kFactor * ($scoreA - $expectedA);
                            $deltas[$playerB->id] += $kFactor * ((1.0 - $scoreA) - (1.0 - $expectedA));
                        }
                    }

                    foreach ($ranked as $idx => $airline) {
                        $user = $airline->user;
                        $eloBefore = (int) $user->elo_rating;
                        $eloAfter = max(100, (int) round($eloBefore + ($deltas[$user->id] ?? 0)));
                        $eloDelta = $eloAfter - $eloBefore;
                        $airline->update([
                            'elo_before' => $eloBefore,
                            'elo_after' => $eloAfter,
                            'elo_delta' => $eloDelta,
                        ]);
                        $user->update([
                            'elo_rating' => $eloAfter,
                            'matches_played' => $user->matches_played + 1,
                            'matches_won' => $user->matches_won + ($idx === 0 ? 1 : 0),
                        ]);
                    }
                } elseif ($n === 1) {
                    $only = $ranked->first();
                    $elo = (int) $only->user->elo_rating;
                    $only->update([
                        'elo_before' => $elo,
                        'elo_after' => $elo,
                        'elo_delta' => 0,
                    ]);
                }
            }

            if ($winner) {
                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => $winner->id,
                    'type' => MatchEventTypeEnum::MATCH_STATUS,
                    'severity' => 'success',
                    'title_fa' => 'پایان مسابقه و معرفی قهرمان!',
                    'description_fa' => "ایرلاین {$winner->name} با ارزش خالص ".number_format($winner->net_worth_cached).' دلار برنده مسابقه شد!',
                ]);
            }

            return $match->fresh();
        });
    }

    /**
     * Real-world cabin seat computation using physical seat footprints (Eco 1.0x, Biz 2.2x, VIP 4.0x)
     * and strict certified max_exit_seats cap.
     *
     * @return array{eco: int, biz: int, vip: int}
     */
    public function computeCabinSeats(Airplane $airplane, CabinLayoutEnum $layout): array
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
            return [
                'eco' => $maxExit,
                'biz' => 0,
                'vip' => 0,
            ];
        }

        // Fuselage cabin floor area budget expressed in standard economy seat-units
        $areaBudget = max((float) $baseSeats, round($maxExit * 0.95, 2));

        if ($layout === CabinLayoutEnum::ALL_VIP) {
            $targetVip = (int) round($baseSeats * (float) ($cfg['vip_ratio'] ?? 0.28));
            $maxByArea = max(1, (int) floor($areaBudget / $fpVip));

            return [
                'eco' => 0,
                'biz' => 0,
                'vip' => min($maxExit, max(1, min($targetVip, $maxByArea))),
            ];
        }

        $eco = (int) round($baseSeats * (float) ($cfg['eco_ratio'] ?? 0.68));
        $biz = (int) round($baseSeats * (float) ($cfg['biz_ratio'] ?? 0.14));
        $vip = (int) round($baseSeats * (float) ($cfg['vip_ratio'] ?? 0.02));

        // Enforce fuselage seat-footprint physics budget
        $usedArea = ($eco * $fpEco) + ($biz * $fpBiz) + ($vip * $fpVip);
        if ($usedArea > $areaBudget && $usedArea > 0.0) {
            $scale = $areaBudget / $usedArea;
            $eco = (int) floor($eco * $scale);
            $biz = (int) floor($biz * $scale);
            $vip = (int) floor($vip * $scale);

            // Reclaim any integer rounding headroom into economy seats
            $remArea = $areaBudget - (($eco * $fpEco) + ($biz * $fpBiz) + ($vip * $fpVip));
            if ($remArea >= $fpEco && (float) ($cfg['eco_ratio'] ?? 0.0) > 0.0) {
                $eco += (int) floor($remArea / $fpEco);
            }
        }

        // Strict certified emergency-exit ceiling
        $total = $eco + $biz + $vip;
        if ($total > $maxExit) {
            $excess = $total - $maxExit;
            $trimEco = min($eco, $excess);
            $eco -= $trimEco;
            $excess -= $trimEco;
            if ($excess > 0) {
                $trimBiz = min($biz, $excess);
                $biz -= $trimBiz;
                $excess -= $trimBiz;
            }
            if ($excess > 0) {
                $vip = max(0, $vip - $excess);
            }
        }

        if ($eco + $biz + $vip <= 0) {
            $eco = min($baseSeats, $maxExit);
        }

        return [
            'eco' => max(0, $eco),
            'biz' => max(0, $biz),
            'vip' => max(0, $vip),
        ];
    }
}
