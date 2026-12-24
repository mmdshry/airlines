<?php

namespace App\Services;

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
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
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class SingleplayerMatchService
{
    /** @var array<int, array{slug: string, name: string}> */
    private const BOT_ROSTER = [
        ['slug' => 'arash-kazemi', 'name' => 'آرش کاظمی'],
        ['slug' => 'negin-rad', 'name' => 'نگین راد'],
        ['slug' => 'siavash-tehrani', 'name' => 'سیاوش تهرانی'],
        ['slug' => 'elnaz-mehran', 'name' => 'الناز مهران'],
        ['slug' => 'kianoush-parsa', 'name' => 'کیانوش پارسا'],
        ['slug' => 'tareq-almansoor', 'name' => 'طارق المنصور'],
        ['slug' => 'sophia-mueller', 'name' => 'سوفیا مولر'],
        ['slug' => 'kenji-sato', 'name' => 'کنجی ساتو'],
        ['slug' => 'lucas-silva', 'name' => 'لوکاس سیلوا'],
        ['slug' => 'claire-dubois', 'name' => 'کلر دوبوا'],
        ['slug' => 'amir-sharifi', 'name' => 'امیرحسین شریفی'],
        ['slug' => 'yasmin-farhadi', 'name' => 'یاسمین فرهادی'],
        ['slug' => 'james-carter', 'name' => 'جیمز کارتر'],
        ['slug' => 'david-chen', 'name' => 'دیوید چن'],
        ['slug' => 'anya-ivanova', 'name' => 'آنیا ایوانوا'],
        ['slug' => 'parya-rahimi', 'name' => 'پریا رحیمی'],
        ['slug' => 'karim-nasiri', 'name' => 'کریم نصیری'],
        ['slug' => 'alexandra-hall', 'name' => 'الکساندرا هال'],
        ['slug' => 'rami-hassan', 'name' => 'رامی حسن'],
        ['slug' => 'maya-patel', 'name' => 'مایا پاتل'],
    ];

    public function __construct(
        private readonly MatchLifecycleService $lifecycle,
        private readonly FinanceLedgerService $finance,
        private readonly GeoCalculator $geo,
        private readonly WorldEventService $worldEvents,
        private readonly AiDialogueService $dialogue,
    ) {}

    /**
     * Creates and immediately starts a Singleplayer match with 1..19 100% offline AI rivals,
     * real-world aviation economics ($30M–$150M presets), strict 2-mode starter fleets, and 1x..240x speed support.
     */
    public function createAndStart(
        User $player,
        int $playerAirportId,
        ?string $customAirlineName,
        int $aiCount,
        string $difficultyMode, // amateur | professional | elite | grandmaster | mixed
        int $durationMinutes,
        string $startPreset, // hardcore | standard | fast_tycoon | aviation_giant | custom
        ?int $customCash = null,
        ?string $customFleetProfile = null,
        ?int $customAirportLevel = null,
        ?string $matchTitle = null,
        ?float $initialSpeedMultiplier = null,
    ): GameMatch {
        $allAirports = Airport::all();
        $playerAirport = $allAirports->firstWhere('id', $playerAirportId);
        if (! $playerAirport) {
            throw new RuntimeException('کشور و فرودگاه انتخابی معتبر نیست.');
        }

        $maxAi = max(1, $allAirports->count() - 1);
        $aiCount = max(1, min($maxAi, $aiCount));
        $durationMinutes = max(10, min(1440, $durationMinutes));

        $presets = config('game.singleplayer.presets', []);
        if ($startPreset !== 'custom' && isset($presets[$startPreset])) {
            $cfg = $presets[$startPreset];
            $startingCash = (int) $cfg['starting_cash'];
            $fleetProfile = (string) $cfg['fleet_profile'];
            $airportLevel = (int) $cfg['airport_level'];
        } else {
            $defaultCash = (int) config('game.starting_cash', 50_000_000);
            $startingCash = max(5_000_000, min(500_000_000, (int) ($customCash ?? $defaultCash)));
            $validProfiles = array_keys(config('game.singleplayer.fleet_profiles', ['standard_737' => []]));
            $fleetProfile = in_array($customFleetProfile, $validProfiles, true) ? $customFleetProfile : 'standard_737';
            $airportLevel = max(1, min(4, (int) ($customAirportLevel ?? 1)));
        }

        $speedMultiplier = $this->normalizeSpeedMultiplier($initialSpeedMultiplier);

        $allowedDifficulties = ['amateur', 'professional', 'elite', 'grandmaster', 'mixed'];
        if (! in_array($difficultyMode, $allowedDifficulties, true)) {
            $difficultyMode = 'professional';
        }

        $diffLabel = $difficultyMode === 'mixed'
            ? 'ترکیبی'
            : AiDifficultyEnum::from($difficultyMode)->labelFa();

        $title = trim((string) $matchTitle) !== ''
            ? mb_substr(trim((string) $matchTitle), 0, 80)
            : "چالش تک‌نفره {$playerAirport->city_fa} ({$aiCount} رقیب {$diffLabel})";

        return DB::transaction(function () use (
            $player,
            $allAirports,
            $playerAirport,
            $customAirlineName,
            $aiCount,
            $difficultyMode,
            $durationMinutes,
            $startPreset,
            $startingCash,
            $fleetProfile,
            $airportLevel,
            $speedMultiplier,
            $title,
            $diffLabel,
        ): GameMatch {
            do {
                $code = 'SP'.strtoupper(Str::random(4));
            } while (GameMatch::where('invite_code', $code)->exists());

            $now = now();
            $match = GameMatch::create([
                'name' => $title,
                'invite_code' => $code,
                'type' => MatchTypeEnum::SINGLEPLAYER,
                'status' => MatchStatusEnum::ACTIVE,
                'is_paused' => false,
                'duration_days' => max(1, (int) ceil($durationMinutes / 1440)),
                'duration_minutes' => $durationMinutes,
                'time_scale' => (int) config('game.time_scale', 60),
                'speed_multiplier' => $speedMultiplier,
                'max_players' => $aiCount + 1,
                'starting_cash' => $startingCash,
                'starts_at' => $now,
                'ends_at' => $now->copy()->addMinutes($durationMinutes),
                'last_tick_at' => $now,
                'game_clock_minutes' => 0,
                'current_season' => SeasonEnum::SPRING,
                'global_fuel_index' => 1.000,
                'ai_config' => [
                    'ai_count' => $aiCount,
                    'difficulty' => $difficultyMode,
                    'preset' => $startPreset,
                    'fleet_profile' => $fleetProfile,
                    'airport_level' => $airportLevel,
                    'initial_speed_multiplier' => $speedMultiplier,
                ],
                'created_by_user_id' => $player->id,
            ]);

            $level1Runway = config('game.airport_modules.runway_atc.1', [
                'max_slots' => 6,
                'pax_slots' => 4,
                'cargo_slots' => 2,
            ]);
            $ownerRunway = config("game.airport_modules.runway_atc.{$airportLevel}", $level1Runway);
            $preInvested = $this->calculatePreInvestedAirportValue($airportLevel);

            $neutralLanding = (int) config('game.neutral_airport.landing_fee_per_ton', 14);
            $neutralPaxFee = (int) config('game.neutral_airport.pax_terminal_fee_per_pax', 28);
            $neutralCargoFee = (int) config('game.neutral_airport.cargo_handling_fee_per_ton', 95);
            $neutralTransitFee = (int) config('game.neutral_airport.transit_fee_per_pax', 28);

            // Instantiate all world airports with real-world Level-1 modules & tariffs (zero revenue share)
            foreach ($allAirports as $ap) {
                MatchAirport::create([
                    'game_match_id' => $match->id,
                    'airport_id' => $ap->id,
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
                    'max_slots' => (int) ($level1Runway['max_slots'] ?? 6),
                    'pax_slots' => (int) ($level1Runway['pax_slots'] ?? 4),
                    'cargo_slots' => (int) ($level1Runway['cargo_slots'] ?? 2),
                    'default_landing_fee_per_ton' => $neutralLanding,
                    'pax_terminal_fee' => $neutralPaxFee,
                    'cargo_handling_fee' => $neutralCargoFee,
                    'default_revenue_share_pct' => 0.0,
                    'default_transit_fee_per_pax' => $neutralTransitFee,
                ]);
            }

            // 1. Seat the Human Player
            $playerAirline = $this->seatCompetitor(
                match: $match,
                user: $player,
                airport: $playerAirport,
                customName: trim((string) $customAirlineName) ?: null,
                startingCash: $startingCash,
                fleetProfile: $fleetProfile,
                airportLevel: $airportLevel,
                ownerRunwayCfg: $ownerRunway,
                preInvested: $preInvested,
                isAi: false,
                difficulty: null,
                persona: null,
                initialDelaySeconds: 0,
            );

            // 2. Pick smart geographic rival airports (mix of nearby regional rivals + global long-haul hubs!)
            $otherAirports = $allAirports
                ->where('id', '!=', $playerAirport->id)
                ->map(function (Airport $ap) use ($playerAirport): array {
                    return ['airport' => $ap, 'dist' => $this->geo->distanceKm($playerAirport, $ap)];
                })
                ->sortBy('dist')
                ->values();

            $regionalCount = min((int) ceil($aiCount * 0.55), $otherAirports->count());
            $pickedAirports = $otherAirports->take($regionalCount)->pluck('airport');
            $remainingPool = $otherAirports->slice($regionalCount)->pluck('airport')->shuffle();
            $pickedAirports = $pickedAirports->merge($remainingPool->take($aiCount - $pickedAirports->count()))->values();

            // 3. Assign personas, difficulties & realistic human-named bot accounts
            $personas = AiPersonaEnum::cases();
            shuffle($personas);
            $mixedPool = [
                AiDifficultyEnum::AMATEUR,
                AiDifficultyEnum::PROFESSIONAL,
                AiDifficultyEnum::PROFESSIONAL,
                AiDifficultyEnum::ELITE,
                AiDifficultyEnum::GRANDMASTER,
            ];

            $roster = self::BOT_ROSTER;
            shuffle($roster);
            $aiAirlines = collect();

            foreach ($pickedAirports as $idx => $aiAirport) {
                $diff = $difficultyMode === 'mixed'
                    ? $mixedPool[$idx % count($mixedPool)]
                    : AiDifficultyEnum::from($difficultyMode);

                $persona = $personas[$idx % count($personas)];
                $botEntry = $roster[$idx % count($roster)];
                $botUser = $this->resolveBotUser($botEntry['slug'], $botEntry['name'], $diff);

                $aiAirline = $this->seatCompetitor(
                    match: $match,
                    user: $botUser,
                    airport: $aiAirport,
                    customName: null,
                    startingCash: $startingCash,
                    fleetProfile: $fleetProfile,
                    airportLevel: $airportLevel,
                    ownerRunwayCfg: $ownerRunway,
                    preInvested: $preInvested,
                    isAi: true,
                    difficulty: $diff,
                    persona: $persona,
                    initialDelaySeconds: 4 + ($idx * 4) + random_int(0, 5),
                );
                $aiAirlines->push($aiAirline);
            }

            // Initialize demand pools, freight/VIP charter board & leaderboard
            $this->lifecycle->initializeDemandPools($match);
            $this->worldEvents->maintainFreightCharterBoard($match);
            $this->finance->recalculateMatchLeaderboard($match);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'type' => MatchEventTypeEnum::MATCH_STATUS,
                'severity' => 'success',
                'title_fa' => 'آغاز مسابقه تک‌نفره مقابل هوش مصنوعی!',
                'description_fa' => "مسابقه «{$match->name}» به مدت {$durationMinutes} دقیقه واقعی با حضور {$aiCount} رقیب هوشمند آفلاین ({$diffLabel}) آغاز شد.",
            ]);

            // Seed 1-2 natural opening greetings in room chat from AI commanders
            foreach ($aiAirlines->shuffle()->take(min(2, $aiAirlines->count())) as $greeter) {
                $this->dialogue->emitOpeningGreeting($match, $greeter, $playerAirline);
            }

            return $match->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $ownerRunwayCfg
     */
    private function seatCompetitor(
        GameMatch $match,
        User $user,
        Airport $airport,
        ?string $customName,
        int $startingCash,
        string $fleetProfile,
        int $airportLevel,
        array $ownerRunwayCfg,
        int $preInvested,
        bool $isAi,
        ?AiDifficultyEnum $difficulty,
        ?AiPersonaEnum $persona,
        int $initialDelaySeconds,
    ): Airline {
        $matchAirport = MatchAirport::where('game_match_id', $match->id)
            ->where('airport_id', $airport->id)
            ->firstOrFail();

        $matchSkillElo = null;
        if ($isAi && $difficulty) {
            [$minElo, $maxElo] = $this->resolveDifficultyEloRange($difficulty);
            $userElo = (int) $user->elo_rating;
            $matchSkillElo = ($userElo >= $minElo && $userElo <= $maxElo)
                ? $userElo
                : random_int($minElo, $maxElo);
        }

        $memory = $isAi ? [
            'next_action_at' => now()->addSeconds($initialDelaySeconds)->toIso8601String(),
            'last_public_chat_at' => null,
            'last_processed_message_id' => 0,
            'pending_contracts' => [],      // key => ['ready_at' => iso]
            'pending_replies' => [],        // list of ['message_id', 'sender_id', 'is_private', 'body', 'ready_at', 'reply_after']
            'relations' => [],              // airline_id => score (-100..+100)
            'recent_lines' => [],
            'schedule_loss_streaks' => [],  // schedule_id => consecutive losing flights
            'match_elo' => $matchSkillElo,
        ] : null;

        $airline = Airline::create([
            'game_match_id' => $match->id,
            'user_id' => $user->id,
            'is_ai' => $isAi,
            'ai_difficulty' => $difficulty,
            'ai_persona' => $persona,
            'ai_memory' => $memory,
            'name' => $customName ?: $airport->default_airline_name,
            'iata_code' => $airport->default_airline_iata,
            'icao_code' => $airport->default_airline_icao,
            'callsign' => $airport->default_airline_callsign,
            'logo' => $airport->default_airline_logo,
            'reputation' => 75.0,
            'diplomatic_score' => 80.0,
            'net_worth_cached' => $startingCash,
        ]);

        $airportUpdates = [
            'owner_airline_id' => $airline->id,
            'runway_level' => $airportLevel,
            'ils_level' => $airportLevel,
            'passenger_terminal_level' => $airportLevel,
            'cargo_terminal_level' => $airportLevel,
            'transit_hub_level' => $airportLevel,
            'mro_level' => $airportLevel,
            'max_slots' => (int) ($ownerRunwayCfg['max_slots'] ?? 6),
            'pax_slots' => (int) ($ownerRunwayCfg['pax_slots'] ?? 4),
            'cargo_slots' => (int) ($ownerRunwayCfg['cargo_slots'] ?? 2),
            'default_revenue_share_pct' => 0.0,
            'total_upgrade_invested' => $preInvested,
        ];

        if ($isAi && $persona) {
            $tariffs = $persona->preferredHubTariffs();
            $airportUpdates['default_landing_fee_per_ton'] = $tariffs['landing_fee_per_ton'];
            $airportUpdates['pax_terminal_fee'] = $tariffs['pax_terminal_fee'];
            $airportUpdates['cargo_handling_fee'] = $tariffs['cargo_handling_fee'];
            $airportUpdates['default_transit_fee_per_pax'] = $tariffs['transit_fee_per_pax'];
        }

        $matchAirport->update($airportUpdates);

        $this->finance->deposit($airline, $startingCash, 'starting_capital', 'سرمایه نقدی شروع مسابقه تک‌نفره');

        $slugs = config("game.singleplayer.fleet_profiles.{$fleetProfile}.slugs", ['boeing-737-700']);
        $maintThreshold = $isAi && $difficulty
            ? (int) round($difficulty->maintenanceThreshold())
            : (int) config('game.maintenance.safe_threshold', 70);

        foreach ($slugs as $idx => $slug) {
            $model = Airplane::where('slug', $slug)->first()
                ?? Airplane::where('category', 'narrowbody')->orderBy('purchase_price')->firstOrFail();

            // Strict 2-Mode Separation:
            // - Cargo models (e.g. boeing-767-300f, boeing-777f) -> CARGO_ONLY + FlightModeEnum::CARGO + 0 seats!
            // - Private jets -> VIP_PRIVATE + PASSENGER/VIP + 0 cargo!
            // - Passenger models -> persona/BALANCED layout + PASSENGER + strictly 0 cargo_capacity_kg!
            if ($model->isCargoOnly()) {
                $layout = CabinLayoutEnum::CARGO_ONLY;
                $flightMode = FlightModeEnum::CARGO;
                $serviceTier = FlightSubModeEnum::CARGO;
                $seats = ['eco' => 0, 'biz' => 0, 'vip' => 0];
                $cargoCapacityKg = $model->effectiveCargoKg();
            } elseif ($model->isPrivateJet()) {
                $layout = CabinLayoutEnum::VIP_PRIVATE;
                $flightMode = FlightModeEnum::PASSENGER;
                $serviceTier = FlightSubModeEnum::VIP;
                $seats = $this->lifecycle->computeCabinSeats($model, $layout);
                $cargoCapacityKg = 0;
            } else {
                $layout = $isAi && $persona
                    ? $persona->cabinLayoutForAirplane($model)
                    : CabinLayoutEnum::BALANCED;
                $flightMode = FlightModeEnum::PASSENGER;
                $serviceTier = $layout->subMode();
                $seats = $this->lifecycle->computeCabinSeats($model, $layout);
                $cargoCapacityKg = 0;
            }

            AirlineAirplane::create([
                'game_match_id' => $match->id,
                'owner_airline_id' => $airline->id,
                'operator_airline_id' => $airline->id,
                'airplane_id' => $model->id,
                'current_match_airport_id' => $matchAirport->id,
                'callsign' => $this->geo->generateCallsign($airline, $model),
                'cabin_layout' => $layout,
                'flight_mode' => $flightMode,
                'service_tier' => $serviceTier,
                'eco_seats' => $seats['eco'],
                'biz_seats' => $seats['biz'],
                'vip_seats' => $seats['vip'],
                'cargo_capacity_kg' => $cargoCapacityKg,
                'condition' => 100.0,
                'total_flight_hours' => 0.0,
                'total_flight_cycles' => 0,
                'fh_since_check_a' => 0.0,
                'fh_since_check_c' => 0.0,
                'auto_maintenance_threshold' => $maintThreshold,
                'status' => AirlineAirplaneStatusEnum::IDLE,
                'purchase_value' => $model->purchase_price,
                'is_starter' => $idx === 0,
            ]);
        }

        return $airline;
    }

    /**
     * Resolves a difficulty-scoped realistic bot User account so each AI difficulty tier
     * consistently carries its advertised ELO on `/finance` leaderboard without clobbering
     * bot ratings from concurrent matches at other difficulties.
     */
    private function resolveBotUser(string $slug, string $name, AiDifficultyEnum $difficulty): User
    {
        [$minElo, $maxElo] = $this->resolveDifficultyEloRange($difficulty);
        $email = "bot.{$slug}.{$difficulty->value}@airlines.local";
        $user = User::where('email', $email)->first();

        if ($user) {
            $dirty = false;
            if (! $user->hasVerifiedEmail()) {
                $user->email_verified_at = now();
                $dirty = true;
            }
            if (! $user->is_bot) {
                $user->is_bot = true;
                $dirty = true;
            }
            if ((int) $user->elo_rating < $minElo || (int) $user->elo_rating > $maxElo) {
                $user->elo_rating = random_int($minElo, $maxElo);
                $dirty = true;
            }
            if ($dirty) {
                $user->save();
            }

            return $user;
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make(Str::random(32)),
            'elo_rating' => random_int($minElo, $maxElo),
            'matches_played' => random_int(6, 48),
            'matches_won' => random_int(1, 18),
            'is_admin' => false,
            'is_bot' => true,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /**
     * Difficulty-appropriate bot ELO bounds aligned with `/singleplayer` advertised ELO badges.
     *
     * @return array{0: int, 1: int}
     */
    private function resolveDifficultyEloRange(AiDifficultyEnum $difficulty): array
    {
        [$enumMin, $enumMax] = $difficulty->eloRange();

        return match ($difficulty) {
            AiDifficultyEnum::AMATEUR => [max(850, $enumMin), min(1050, $enumMax)],
            AiDifficultyEnum::PROFESSIONAL => [max(1120, $enumMin), min(1320, $enumMax)],
            AiDifficultyEnum::ELITE => [$enumMin, $enumMax],
            AiDifficultyEnum::GRANDMASTER => [max(1440, $enumMin), min(1680, $enumMax)],
        };
    }

    /**
     * Snaps requested speed multiplier to an allowed game speed option (0.0167 [1x] .. 4.0 [240x]).
     */
    private function normalizeSpeedMultiplier(?float $requested): float
    {
        $allowed = array_map(
            static fn (mixed $v): float => (float) $v,
            config('game.singleplayer.allowed_speed_multipliers', [0.0167, 0.1667, 0.5, 1.0, 2.0, 4.0])
        );

        if ($requested === null || empty($allowed)) {
            return 1.0;
        }

        $closest = 1.0;
        $bestDiff = INF;
        foreach ($allowed as $opt) {
            $diff = abs($opt - $requested);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $closest = $opt;
            }
        }

        return $closest;
    }

    private function calculatePreInvestedAirportValue(int $level): int
    {
        if ($level <= 1) {
            return 0;
        }

        $modules = config('game.airport_modules', []);
        $sum = 0;
        foreach (['runway_atc', 'passenger_terminal', 'cargo_terminal', 'mro_hangar'] as $mod) {
            for ($l = 2; $l <= $level; $l++) {
                $sum += (int) ($modules[$mod][$l]['cost'] ?? 0);
            }
        }

        return $sum;
    }
}
