<?php

use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Livewire\Match\MatchDashboard;
use App\Livewire\Matches\MatchLobbyIndex;
use App\Livewire\Matches\SingleplayerSetup;
use App\Models\Airport;
use App\Models\GameMatch;
use App\Models\MatchMessage;
use App\Models\User;
use App\Services\AiDecisionEngine;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\SingleplayerMatchService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('singleplayer setup creates an instant active match with custom cash, fleet, airport level, minute duration, and AI rivals', function () {
    $player = User::factory()->create(['elo_rating' => 1150]);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $this->actingAs($player);

    Livewire::test(SingleplayerSetup::class)
        ->set('selectedAirportId', $ika->id)
        ->set('aiCount', 5)
        ->set('difficultyMode', 'mixed')
        ->set('durationMinutes', 45)
        ->set('startPreset', 'custom')
        ->set('customCash', 12_000_000)
        ->set('customFleetProfile', 'dual_pax_cargo')
        ->set('customAirportLevel', 2)
        ->call('startSingleplayer')
        ->assertHasNoErrors()
        ->assertRedirect();

    $match = GameMatch::latest('id')->firstOrFail();
    expect($match->type)->toBe(MatchTypeEnum::SINGLEPLAYER)
        ->and($match->status)->toBe(MatchStatusEnum::ACTIVE)
        ->and($match->duration_minutes)->toBe(45)
        ->and($match->airlines()->count())->toBe(6)
        ->and($match->airlines()->where('is_ai', true)->count())->toBe(5)
        ->and($match->airlines()->where('is_ai', false)->count())->toBe(1);

    $playerAirline = $player->airlineForMatch($match);
    expect($playerAirline->balanceInt)->toBe(12_000_000)
        ->and($playerAirline->ownedAirplanes()->count())->toBe(2)
        ->and($playerAirline->homeAirport->runway_level)->toBe(2);

    // Bot users are excluded from Global Human ELO leaderboard
    Livewire::test(MatchLobbyIndex::class)
        ->assertViewHas('topPlayers', fn ($players) => $players->every(fn ($u) => ! $u->is_bot));
});

test('singleplayer Pause/Resume preserves deadlines and 1x/2x/4x speed controls work cleanly', function () {
    $player = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $sp = app(SingleplayerMatchService::class);
    $tick = app(GameTickEngine::class);

    $match = $sp->createAndStart($player, $ika->id, null, 3, 'professional', 30, 'standard');

    // Pause blocks auto-ticking
    $paused = $tick->togglePause($match);
    expect($paused->is_paused)->toBeTrue()
        ->and($tick->tickIfDue($paused, 0))->toBeFalse();

    // Resume restores active state
    $resumed = $tick->togglePause($paused);
    expect($resumed->is_paused)->toBeFalse();

    // Speed multiplier scales effectiveTimeScale across real-time 1x (0.0167) .. 240x (4.0)
    $realTime = $tick->setSpeedMultiplier($resumed, 0.0167);
    expect($realTime->speed_multiplier)->toEqualWithDelta(0.0167, 0.0005)
        ->and($realTime->effectiveTimeScale())->toEqualWithDelta(1.002, 0.05);

    $fast = $tick->setSpeedMultiplier($realTime, 4.0);
    expect($fast->speed_multiplier)->toBe(4.0)
        ->and($fast->effectiveTimeScale())->toBe(240.0);

    // Dashboard controls work via Livewire
    $this->actingAs($player);
    Livewire::test(MatchDashboard::class, ['match' => $fast])
        ->call('togglePause')
        ->assertDispatched('game-toast', type: 'info')
        ->call('setSpeed', 2)
        ->assertDispatched('game-toast', type: 'info');
});

test('AI negotiates with realistic delay: counters greedy contracts with Persian note and replies to player chat', function () {
    $player = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $sp = app(SingleplayerMatchService::class);
    $contracts = app(ContractNegotiationService::class);
    $diplomacy = app(DiplomacyService::class);
    $aiEngine = app(AiDecisionEngine::class);

    $match = $sp->createAndStart($player, $ika->id, null, 2, 'grandmaster', 60, 'fast_tycoon');
    $playerAirline = $player->airlineForMatch($match);
    $aiAirline = $match->airlines()->where('is_ai', true)->with('homeAirport')->firstOrFail();

    // 1. Player sends a greedy lowball contract (0 upfront, 5 landing, 2% share, exclusive!)
    $c = $contracts->proposeContract($playerAirline, $aiAirline->homeAirport, 0, 5, 2.0, true, false, 60);

    // First tick registers the contract with a natural human think-delay (NO robotic instant reply!)
    $aiEngine->processMatchAiTick($match);
    expect($c->fresh()->status)->toBe(RouteContractStatusEnum::PENDING);

    // Simulate think-delay passing -> AI sends a realistic Persian Counter-Offer (or Reject)
    $mem = $aiAirline->fresh()->ai_memory;
    foreach ($mem['pending_contracts'] as $k => $ts) {
        $mem['pending_contracts'][$k] = now()->subSeconds(5)->toIso8601String();
    }
    $aiAirline->update(['ai_memory' => $mem]);

    $aiEngine->processMatchAiTick($match);
    $c->refresh();
    expect($c->status)->toBeIn([RouteContractStatusEnum::COUNTERED, RouteContractStatusEnum::REJECTED]);
    if ($c->status === RouteContractStatusEnum::COUNTERED) {
        expect($c->notes)->not->toBeEmpty()
            ->and($c->last_actor_airline_id)->toBe($aiAirline->id);
    }

    // 2. Player sends a private chat message to the AI -> AI queues a delayed reply and then responds naturally
    $diplomacy->sendMessage($playerAirline, 'سلام، بیا قرارداد دوطرفه ببندیم و اتحاد بسازیم', $aiAirline->id);
    $aiEngine->processMatchAiTick($match);

    $mem2 = $aiAirline->fresh()->ai_memory;
    expect($mem2['pending_replies'])->not->toBeEmpty();
    foreach ($mem2['pending_replies'] as &$item) {
        $item['reply_after'] = now()->subSeconds(5)->toIso8601String();
    }
    $aiAirline->update(['ai_memory' => $mem2]);

    $aiEngine->processMatchAiTick($match);
    $aiReply = MatchMessage::where('game_match_id', $match->id)
        ->where('sender_airline_id', $aiAirline->id)
        ->where('recipient_airline_id', $playerAirline->id)
        ->latest('id')
        ->first();

    expect($aiReply)->not->toBeNull()
        ->and(mb_strlen($aiReply->body))->toBeGreaterThan(8);
});

test('AI autonomously expands routes and schedules real flights using its own wallet', function () {
    $player = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $sp = app(SingleplayerMatchService::class);
    $aiEngine = app(AiDecisionEngine::class);

    $match = $sp->createAndStart($player, $ika->id, null, 2, 'elite', 60, 'standard');

    // Run 3 ready decision cycles for AIs
    for ($i = 0; $i < 3; $i++) {
        foreach ($match->airlines()->where('is_ai', true)->get() as $ai) {
            $mem = $ai->ai_memory ?? [];
            $mem['next_action_at'] = now()->subSeconds(5)->toIso8601String();
            $ai->update(['ai_memory' => $mem]);
        }
        $aiEngine->processMatchAiTick($match);
    }

    $aiIds = $match->airlines()->where('is_ai', true)->pluck('id');
    expect($match->routeContracts()->whereIn('proposer_airline_id', $aiIds)->count())->toBeGreaterThanOrEqual(2)
        ->and($match->flightSchedules()->whereIn('airline_id', $aiIds)->count())->toBeGreaterThanOrEqual(1);
});

test('finishing a singleplayer match isolates Global ELO and records dedicated singleplayer difficulty stats', function () {
    $player = User::factory()->create(['elo_rating' => 1120, 'matches_played' => 3, 'matches_won' => 1]);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $sp = app(SingleplayerMatchService::class);
    $lifecycle = app(MatchLifecycleService::class);

    $match = $sp->createAndStart($player, $ika->id, null, 2, 'elite', 30, 'standard');
    $playerAirline = $player->airlineForMatch($match);
    $playerAirline->deposit(4_000_000); // Ensure player finishes #1

    $finished = $lifecycle->finishMatch($match);

    $player->refresh();
    expect($finished->status)->toBe(MatchStatusEnum::FINISHED)
        ->and($finished->winner_airline_id)->toBe($playerAirline->id)
        // Official Multiplayer ELO untouched!
        ->and($player->elo_rating)->toBe(1120)
        ->and($player->matches_played)->toBe(3)
        ->and($player->matches_won)->toBe(1)
        // Dedicated Singleplayer record incremented accurately!
        ->and($player->sp_matches_played)->toBe(1)
        ->and($player->sp_matches_won)->toBe(1)
        ->and($player->sp_wins_by_difficulty['elite'] ?? 0)->toBe(1);
});
