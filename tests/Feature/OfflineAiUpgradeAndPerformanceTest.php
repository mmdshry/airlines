<?php

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\User;
use App\Services\AiDecisionEngine;
use App\Services\AiDialogueService;
use App\Services\ContractNegotiationService;
use App\Services\FinanceLedgerService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\NotamService;
use App\Services\SingleplayerMatchService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

test('static code audit proves 100% offline AI with ZERO Http or external LLM references', function (): void {
    $filesToAudit = [
        app_path('Services/AiDialogueService.php'),
        app_path('Services/AiDecisionEngine.php'),
        app_path('Services/Ai/MatchAiContext.php'),
        config_path('services.php'),
    ];

    $forbiddenPatterns = [
        'Http::',
        'Illuminate\\Support\\Facades\\Http',
        'enhanceViaOptionalLlm',
        'ai_llm',
        'openai',
        'anthropic',
    ];

    foreach ($filesToAudit as $filePath) {
        expect(file_exists($filePath))->toBeTrue("Expected file missing: {$filePath}");
        $contents = (string) file_get_contents($filePath);

        foreach ($forbiddenPatterns as $pattern) {
            expect(stripos($contents, $pattern))->toBeFalse(
                "Forbidden external HTTP/LLM reference '{$pattern}' found in {$filePath}"
            );
        }
    }
});

test('19 AI rivals at 4x speed tick completes under 250ms and under 100 SQL queries with MatchAiContext', function (): void {
    $user = User::factory()->create(['name' => 'بنچمارک ۱۹ رقیب']);
    $sp = app(SingleplayerMatchService::class);
    $tick = app(GameTickEngine::class);
    $aiEngine = app(AiDecisionEngine::class);
    $finance = app(FinanceLedgerService::class);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $sp->createAndStart($user, $ika->id, 'بنچمارک عملکرد AI', 19, 'mixed', 60, 'standard');

    expect($match->airlines()->where('is_ai', true)->count())->toBe(19);
    $match = $tick->setSpeedMultiplier($match, 4.0);
    expect($match->speed_multiplier)->toBe(4.0);

    // Initialize leaderboard & run 1 opening-turn warm-up for the 3 sampled AIs so steady-state strategic bursts are measured accurately
    $finance->recalculateMatchLeaderboard($match);
    $threeAis = $match->airlines()->where('is_ai', true)->limit(3)->get();
    foreach ($threeAis as $ai) {
        $mem = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $mem['next_action_at'] = now()->subSeconds(10)->toIso8601String();
        $ai->update(['ai_memory' => $mem]);
    }
    $aiEngine->processMatchAiTick($match);

    // 1. Steady-state strategic tick (mark 3 AIs overdue at 4x speed across 19 AI rivals -> full strategic burst with MatchAiContext!)
    foreach ($threeAis as $ai) {
        $ai->refresh();
        $mem = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $mem['next_action_at'] = now()->subSeconds(10)->toIso8601String();
        $ai->update(['ai_memory' => $mem]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);

    $aiEngine->processMatchAiTick($match);

    $elapsedMs = (microtime(true) - $t0) * 1000.0;
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($elapsedMs)->toBeLessThan(250.0, "19-AI 4x strategic tick took {$elapsedMs}ms (> 250ms budget)")
        ->and($queryCount)->toBeLessThan(100, "19-AI 4x strategic tick executed {$queryCount} SQL queries (>= 100 budget)");

    // 2. Lightweight tick across all 19 AIs (all next_action_at in future -> verifies O(1) MatchAiContext snapshot!)
    foreach ($match->airlines()->where('is_ai', true)->get() as $ai) {
        $mem = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $mem['next_action_at'] = now()->addMinutes(5)->toIso8601String();
        $ai->update(['ai_memory' => $mem]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $t1 = microtime(true);

    $aiEngine->processMatchAiTick($match);

    $lightMs = (microtime(true) - $t1) * 1000.0;
    $lightQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($lightMs)->toBeLessThan(120.0, "19-AI 4x lightweight tick took {$lightMs}ms (> 120ms budget)")
        ->and($lightQueries)->toBeLessThan(40, "19-AI 4x lightweight tick executed {$lightQueries} SQL queries (>= 40 budget)");
});

test('pure CARGO_BARON persona operates strictly in CARGO mode across contracts, fleet, and schedules', function (): void {
    $user = User::factory()->create();
    $sp = app(SingleplayerMatchService::class);
    $aiEngine = app(AiDecisionEngine::class);
    $fleet = app(FleetManagementService::class);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $sp->createAndStart($user, $ika->id, 'آزمون کارگو بارون خالص', 1, 'elite', 60, 'fast_tycoon');

    $ai = $match->airlines()->where('is_ai', true)->firstOrFail();
    // Force pure CARGO_BARON persona with a pure cargo aircraft so all decisions are cargo-pure!
    $ai->update([
        'ai_persona' => AiPersonaEnum::CARGO_BARON,
        'ai_difficulty' => AiDifficultyEnum::ELITE,
    ]);
    // Remove starter passenger plane and give pure cargo freighter
    $ai->operatedAirplanes()->where('flight_mode', FlightModeEnum::PASSENGER)->delete();
    if ($ai->operatedAirplanes()->where('flight_mode', FlightModeEnum::CARGO)->count() === 0) {
        $freighterModel = Airplane::where('slug', 'boeing-737-400sf')->firstOrFail();
        $fleet->buyNewOrClassicFromMarket($ai->fresh(), $freighterModel);
    }

    expect(AiPersonaEnum::CARGO_BARON->isPureCargo())->toBeTrue()
        ->and(AiPersonaEnum::CARGO_BARON->preferredCategories())->toBe(['cargo']);

    // Run 3 ready decision cycles for CARGO_BARON
    for ($i = 0; $i < 3; $i++) {
        $mem = is_array($ai->fresh()->ai_memory) ? $ai->fresh()->ai_memory : [];
        $mem['next_action_at'] = now()->subSeconds(10)->toIso8601String();
        $ai->update(['ai_memory' => $mem]);
        $aiEngine->processMatchAiTick($match);
    }

    $ai->refresh();
    $aiContracts = $match->routeContracts()->where('proposer_airline_id', $ai->id)->get();
    expect($aiContracts->count())->toBeGreaterThanOrEqual(1);
    foreach ($aiContracts as $contract) {
        expect((bool) $contract->cargo_rights)->toBeTrue()
            ->and((bool) $contract->passenger_rights)->toBeFalse();
    }

    $aiFleet = $ai->operatedAirplanes()->get();
    expect($aiFleet->count())->toBeGreaterThanOrEqual(1);
    foreach ($aiFleet as $plane) {
        expect($plane->flight_mode)->toBe(FlightModeEnum::CARGO)
            ->and($plane->cabin_layout)->toBe(CabinLayoutEnum::CARGO_ONLY);
    }

    $aiSchedules = $ai->flightSchedules()->get();
    foreach ($aiSchedules as $sched) {
        expect($sched->flight_mode)->toBe(FlightModeEnum::CARGO)
            ->and((float) $sched->eco_price)->toBe(0.0)
            ->and((float) $sched->biz_price)->toBe(0.0)
            ->and((float) $sched->vip_price)->toBe(0.0);
    }
});

test('bidirectional multi-class repricing raises prices on >88% load factor and cuts prices on <55% load factor', function (): void {
    $user = User::factory()->create();
    $sp = app(SingleplayerMatchService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $aiEngine = app(AiDecisionEngine::class);
    $geo = app(GeoCalculator::class);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $sp->createAndStart($user, $ika->id, 'تست قیمت‌گذاری دوطرفه AI', 1, 'grandmaster', 60, 'standard');

    $ai = $match->airlines()->where('is_ai', true)->with('homeAirport.airport')->firstOrFail();
    $ai->update([
        'ai_persona' => AiPersonaEnum::SHREWD_DIPLOMAT,
        'ai_difficulty' => AiDifficultyEnum::GRANDMASTER,
    ]);

    // Pick a medium/long neutral hub comfortably within B737-700 range (1500..4800 km) so reference economy fare has clear repricing headroom
    $plane = $ai->operatedAirplanes()->with('airplane')->firstOrFail();
    $maxDist = max(1800, (int) $plane->airplane->range_km - 600);
    $neutralHub = $match->matchAirports()
        ->whereNull('owner_airline_id')
        ->with('airport')
        ->get()
        ->filter(fn ($ma) => $geo->distanceKm($ai->homeAirport->airport, $ma->airport) <= $maxDist)
        ->sortByDesc(fn ($ma) => $geo->distanceKm($ai->homeAirport->airport, $ma->airport))
        ->first();
    $c = $contracts->signNeutralContract($ai->fresh(), $neutralHub, true, false);
    $distKm = $geo->distanceKm($ai->homeAirport->airport, $neutralHub->airport);
    $ref = $geo->referencePrices($distKm);

    $schedule = $ops->createRecurringSchedule(
        $ai->fresh(),
        $c,
        $plane,
        $ref['economy'],
        $ref['business'],
        $ref['vip'],
        0.0,
        0.0
    );

    // Keep AI cash modest ($400k) so strategic burst focuses on Priority 4 dynamic repricing rather than buying new planes/contracts
    $ai->refresh();
    if ($ai->balanceInt > 400_000) {
        $ai->withdraw($ai->balanceInt - 400_000, ['category' => 'test_trim']);
    }

    // 1. High load factor (> 88% — e.g. 96% packed!) -> AI MUST RAISE prices across classes!
    $totalSeats = max(1, $plane->totalSeats());
    for ($i = 0; $i < 3; $i++) {
        Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $ai->id,
            'route_contract_id' => $c->id,
            'flight_schedule_id' => $schedule->id,
            'airline_airplane_id' => $plane->id,
            'origin_match_airport_id' => $ai->homeAirport->id,
            'destination_match_airport_id' => $neutralHub->id,
            'flight_number' => 'HI'.$i,
            'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
            'flight_mode' => FlightModeEnum::PASSENGER,
            'distance_km' => $distKm,
            'duration_game_minutes' => 120,
            'booked_eco' => max(1, (int) round($plane->eco_seats * 0.98)),
            'booked_biz' => max(0, (int) round($plane->biz_seats * 0.95)),
            'booked_vip' => max(0, (int) $plane->vip_seats),
            'gross_revenue' => 55_000,
            'net_profit' => 25_000,
            'is_revenue_settled' => true,
            'departed_at' => now()->subMinutes(10 + $i),
            'landed_at' => now()->subMinutes(5 + $i),
            'status' => FlightStatusEnum::LANDED,
        ]);
    }

    $ecoBeforeRaise = (float) $schedule->eco_price;
    $bizBeforeRaise = (float) $schedule->biz_price;
    $ai->update(['ai_memory' => ['next_action_at' => now()->subSeconds(10)->toIso8601String()]]);
    $aiEngine->processMatchAiTick($match);

    $schedule->refresh();
    expect((float) $schedule->eco_price)->toBeGreaterThan($ecoBeforeRaise)
        ->and((float) $schedule->biz_price)->toBeGreaterThan($bizBeforeRaise);

    // 2. Low load factor (< 55% — e.g. 28% empty!) -> AI MUST CUT prices to stimulate demand!
    Flight::where('flight_schedule_id', $schedule->id)->delete();
    // Ensure cash is below neutral-contract cost ($350k) and no extra idle aircraft steal the action budget before Priority 4 repricing
    $ai->refresh();
    if ($ai->balanceInt > 100_000) {
        $ai->withdraw($ai->balanceInt - 100_000, ['category' => 'test_trim_2']);
    }
    $ai->update(['loan_balance' => 10_000_000]); // At loan cap so handleFinance doesn't inject new expansion cash mid-test
    $schedule->update([
        'eco_price' => round($ref['economy'] * 1.20, 2),
        'biz_price' => round($ref['business'] * 1.20, 2),
        'vip_price' => round($ref['vip'] * 1.20, 2),
    ]);
    for ($i = 0; $i < 3; $i++) {
        Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $ai->id,
            'route_contract_id' => $c->id,
            'flight_schedule_id' => $schedule->id,
            'airline_airplane_id' => $plane->id,
            'origin_match_airport_id' => $ai->homeAirport->id,
            'destination_match_airport_id' => $neutralHub->id,
            'flight_number' => 'LO'.$i,
            'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
            'flight_mode' => FlightModeEnum::PASSENGER,
            'distance_km' => $distKm,
            'duration_game_minutes' => 120,
            'booked_eco' => max(1, (int) round($plane->eco_seats * 0.28)),
            'booked_biz' => max(0, (int) round($plane->biz_seats * 0.25)),
            'booked_vip' => 0,
            'gross_revenue' => 28_000,
            'net_profit' => 4_000, // Positive so AI reprices downward rather than pruning route!
            'is_revenue_settled' => true,
            'departed_at' => now()->subMinutes(10 + $i),
            'landed_at' => now()->subMinutes(5 + $i),
            'status' => FlightStatusEnum::LANDED,
        ]);
    }

    $ecoBeforeCut = (float) $schedule->eco_price;
    $bizBeforeCut = (float) $schedule->biz_price;
    $ai->update(['ai_memory' => ['next_action_at' => now()->subSeconds(10)->toIso8601String()]]);
    $aiEngine->processMatchAiTick($match);

    $schedule->refresh();
    expect((float) $schedule->eco_price)->toBeLessThan($ecoBeforeCut)
        ->and((float) $schedule->biz_price)->toBeLessThan($bizBeforeCut);
});

test('AI Tower responds intelligently to player ATC and MAYDAY requests, survives bankruptcy grace via liquidation, shifts timers on pause, and persists dialogue recent_lines cleanly', function (): void {
    $user = User::factory()->create();
    $sp = app(SingleplayerMatchService::class);
    $aiEngine = app(AiDecisionEngine::class);
    $dialogue = app(AiDialogueService::class);
    $notams = app(NotamService::class);
    $fleet = app(FleetManagementService::class);
    $tick = app(GameTickEngine::class);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $sp->createAndStart($user, $ika->id, 'تست برج AI و نجات و دیالوگ', 1, 'professional', 60, 'fast_tycoon');
    $player = $user->airlineForMatch($match);
    $ai = $match->airlines()->where('is_ai', true)->with('homeAirport.airport')->firstOrFail();

    // 1. AI Tower responds intelligently to player MAYDAY (approves per ICAO!) vs volcanic_weather (denies!)
    $playerPlane = $player->operatedAirplanes()->firstOrFail();
    $playerFlight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $player->id,
        'airline_airplane_id' => $playerPlane->id,
        'origin_match_airport_id' => $player->homeAirport->id,
        'destination_match_airport_id' => $ai->homeAirport->id,
        'flight_number' => 'PLR770',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1500,
        'duration_game_minutes' => 130,
        'emergency_type' => EmergencyTypeEnum::ENGINE_FAILURE,
        'status' => FlightStatusEnum::FLYING,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(120),
    ]);

    $maydayReq = AtcRequest::create([
        'game_match_id' => $match->id,
        'flight_id' => $playerFlight->id,
        'airline_id' => $player->id,
        'target_match_airport_id' => $ai->homeAirport->id,
        'request_type' => AtcRequestTypeEnum::MAYDAY_DIVERSION,
        'priority' => 1,
        'status' => AtcRequestStatusEnum::PENDING,
        'initiator' => 'player_command',
        'responder_type' => 'ai_tower',
        'responder_airline_id' => $ai->id,
        'payload_json' => [],
        'requested_at' => now(),
        'expires_at' => now()->addSeconds(15),
    ]);

    $approvedDecision = $aiEngine->decideAiTowerResponse($ai->fresh(), $maydayReq);
    expect($approvedDecision['decision'])->toBe('approve')
        ->and($approvedDecision)->toHaveKeys(['decision', 'reason_en', 'reason_fa', 'payload']);

    // Under volcanic_weather physical hazard NOTAM, AI Tower MUST deny!
    $notams->issueNotam($ai->fresh(), 15, 'volcanic_weather', 'خاکستر آتشفشانی');
    $deniedDecision = $aiEngine->decideAiTowerResponse($ai->fresh(), $maydayReq);
    expect($deniedDecision['decision'])->toBe('deny');

    // 2. AI survives is_bankrupt_grace via liquidation / emergency loan!
    $extraPlane = $fleet->buyNewOrClassicFromMarket($ai->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());
    $ai->refresh();
    // Drain AI wallet into negative cash & activate bankruptcy grace
    $ai->forceWithdraw($ai->balanceInt + 3_000_000, ['category' => 'test_bankruptcy']);
    $ai->update([
        'is_bankrupt_grace' => true,
        'grace_ends_at' => now()->addMinutes(20),
    ]);
    expect($ai->fresh()->balanceInt)->toBeLessThan(0);

    $aiEngine->processMatchAiTick($match);
    expect($ai->fresh()->balanceInt)->toBeGreaterThanOrEqual(0);

    // 3. togglePause shifts ALL ai_memory timers cleanly!
    $tNext = now()->addSeconds(80);
    $tChat = now()->addSeconds(40);
    $tContract = now()->addSeconds(50);
    $tReply = now()->addSeconds(30);
    $ai->update([
        'ai_memory' => [
            'next_action_at' => $tNext->toIso8601String(),
            'last_public_chat_at' => $tChat->toIso8601String(),
            'pending_contracts' => ['99_r1' => ['ready_at' => $tContract->toIso8601String()]],
            'pending_replies' => [['ready_at' => $tReply->toIso8601String(), 'reply_after' => $tReply->toIso8601String()]],
        ],
    ]);

    $match = $tick->togglePause($match);
    $match->update(['paused_at' => now()->subSeconds(120)]);
    $match = $tick->togglePause($match);

    $shifted = $ai->fresh()->ai_memory;
    expect(Carbon::parse($shifted['next_action_at'])->greaterThan($tNext->copy()->addSeconds(100)))->toBeTrue()
        ->and(Carbon::parse($shifted['last_public_chat_at'])->greaterThan($tChat->copy()->addSeconds(100)))->toBeTrue()
        ->and(Carbon::parse($shifted['pending_contracts']['99_r1']['ready_at'])->greaterThan($tContract->copy()->addSeconds(100)))->toBeTrue()
        ->and(Carbon::parse($shifted['pending_replies'][0]['reply_after'])->greaterThan($tReply->copy()->addSeconds(100)))->toBeTrue();

    // 4. AiDialogueService recent_lines persists cleanly across consecutive calls without clobbering!
    $ai->update(['ai_memory' => ['recent_lines' => []]]);
    $dialogue->emitOpeningGreeting($match, $ai->fresh(), $player);
    $countAfter1 = count($ai->fresh()->ai_memory['recent_lines'] ?? []);
    expect($countAfter1)->toBe(1);

    // Force cooldown clear so maybeEmitEventChatter emits immediately & preserves prior recent_lines!
    $mem = $ai->fresh()->ai_memory;
    $mem['last_public_chat_at'] = now()->subMinutes(10)->toIso8601String();
    $ai->update(['ai_memory' => $mem]);

    $dialogue->maybeEmitEventChatter($match, $ai->fresh(), 'fuel_shock', []);
    $linesAfter2 = $ai->fresh()->ai_memory['recent_lines'] ?? [];
    expect(count($linesAfter2))->toBe(2)
        ->and($ai->fresh()->ai_memory['last_public_chat_at'] ?? null)->not->toBeNull();
});
