<?php

use App\Enums\FlightStatusEnum;
use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Match\ContractsAndDiplomacy;
use App\Livewire\Match\MatchDashboard;
use App\Livewire\Match\NotificationCenter;
use App\Livewire\Match\RoomChatDrawer;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\RouteAnalyticsService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);

    $lifecycle = app(MatchLifecycleService::class);
    $this->u1 = User::factory()->create(['elo_rating' => 1100]);
    $this->u2 = User::factory()->create(['elo_rating' => 1050]);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $this->match = $lifecycle->createMatch($this->u1, 'تست فاز ۳', MatchTypeEnum::PRIVATE, 4, 20);
    $this->a1 = $lifecycle->joinMatch($this->match, $this->u1, $ika->id);
    $this->a2 = $lifecycle->joinMatch($this->match, $this->u2, $dxb->id);
    $this->match = $lifecycle->startMatch($this->match);
});

test('boarding status displays correct Persian label در حال سوارشدن / بارگیری', function () {
    expect(FlightStatusEnum::BOARDING->labelFa())->toBe('در حال سوارشدن / بارگیری');
});

test('hybrid auto-tick and manual fast-forward reliably finish flights and settle revenue', function () {
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    $dxbAp = $this->match->matchAirports()->where('owner_airline_id', $this->a2->id)->firstOrFail();
    $c = $contracts->proposeContract($this->a1, $dxbAp, 100_000, 12, 10.0, false, true, 60);
    $c = $contracts->accept($this->a2, $c);

    $plane = $this->a1->operatedAirplanes()->firstOrFail();
    $ops->createRecurringSchedule($this->a1, $c, $plane, 180, 500, 1200, 1.8, 4.5);

    // Move schedule to due and auto-tick via tickIfDue
    $this->match->flightSchedules()->update(['next_departure_at' => now()->subSeconds(5)]);
    $this->match->update(['last_tick_at' => now()->subSeconds(20)]);

    expect($tick->tickIfDue($this->match, 10))->toBeTrue();

    $flight = Flight::where('airline_id', $this->a1->id)->firstOrFail();
    expect($flight->status)->toBe(FlightStatusEnum::BOARDING);

    // Fast-forward 35 game mins (shifts real-world onboarding+pushback+taxi departure into past -> takes off!)
    $tick->fastForwardMatch($this->match, 35);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING);

    // Fast-forward enough to guarantee landing & settlement
    $tick->fastForwardMatch($this->match, 240);
    $flight->refresh();
    expect($flight->status)->toBe(FlightStatusEnum::LANDED)
        ->and($flight->is_revenue_settled)->toBeTrue();

    // Route analytics reflects the completed flight cleanly
    $analytics = app(RouteAnalyticsService::class)->buildAirlineAnalytics($this->match, $this->a1);
    expect($analytics['total_landed_flights'])->toBe(1)
        ->and($analytics['routes'])->toHaveCount(1)
        ->and($analytics['routes'][0]['pax_load_pct'])->toBeGreaterThanOrEqual(0.0);
});

test('dynamic sanctions block duplicate sanctions, scale with economic factors, support early lift with recovery, and enforce 2h cooldown', function () {
    $diplomacy = app(DiplomacyService::class);
    $contracts = app(ContractNegotiationService::class);

    // Base quote before active contracts or alliance
    $quoteBase = $diplomacy->quoteImposeSanction($this->a1, $this->a2);
    expect($quoteBase['can_impose'])->toBeTrue()
        ->and($quoteBase['total_cost'])->toBeGreaterThan(150_000);

    // Adding an active contract increases dynamic sanction cost noticeably
    $dxbAp = $this->match->matchAirports()->where('owner_airline_id', $this->a2->id)->firstOrFail();
    $c = $contracts->proposeContract($this->a1, $dxbAp, 300_000, 12, 10.0, false, true, 60);
    $contracts->accept($this->a2, $c);

    $quoteWithContract = $diplomacy->quoteImposeSanction($this->a1, $this->a2);
    expect($quoteWithContract['total_cost'])->toBeGreaterThan($quoteBase['total_cost'])
        ->and($quoteWithContract['active_contracts_count'])->toBe(1);

    // Impose sanction
    $sanction = $diplomacy->imposeSanction($this->a1, $this->a2, 'تنش تجاری');
    expect($sanction->penalty_paid)->toBe($quoteWithContract['total_cost'])
        ->and($sanction->is_active)->toBeTrue();

    // Duplicate sanction against the same rival is strictly blocked!
    expect(fn () => $diplomacy->imposeSanction($this->a1, $this->a2, 'تکرار'))
        ->toThrow(RuntimeException::class);

    // Target cannot lift imposer's sanction
    expect(fn () => $diplomacy->liftSanction($this->a2, $sanction))
        ->toThrow(RuntimeException::class);

    // Imposer lifts sanction early -> pays dynamic lift fee & recovers +5 diplomacy
    $dipBeforeLift = $this->a1->fresh()->diplomatic_score;
    $balBeforeLift = $this->a1->fresh()->balanceInt;
    $liftQuote = $diplomacy->quoteLiftSanction($this->a1->fresh(), $sanction);

    $lifted = $diplomacy->liftSanction($this->a1->fresh(), $sanction);
    expect($lifted->is_active)->toBeFalse()
        ->and($lifted->lifted_at)->not->toBeNull()
        ->and($lifted->lift_fee_paid)->toBe($liftQuote['total_cost'])
        ->and($this->a1->fresh()->balanceInt)->toBe($balBeforeLift - $liftQuote['total_cost'])
        ->and($this->a1->fresh()->diplomatic_score)->toBe($dipBeforeLift + 5.0);

    // 2-hour diplomatic cooldown blocks immediate re-sanctioning
    $cooldownQuote = $diplomacy->quoteImposeSanction($this->a1->fresh(), $this->a2);
    expect($cooldownQuote['can_impose'])->toBeFalse();
    expect(fn () => $diplomacy->imposeSanction($this->a1->fresh(), $this->a2))
        ->toThrow(RuntimeException::class);
});

test('finished match persists ELO deltas and renders Victory Podium directly on MatchDashboard', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $this->a1->deposit(3_000_000);
    $finished = $lifecycle->finishMatch($this->match);

    expect($finished->status)->toBe(MatchStatusEnum::FINISHED)
        ->and($this->a1->fresh()->elo_delta)->toBeGreaterThan(0)
        ->and($this->a2->fresh()->elo_delta)->toBeLessThan(0);

    $this->actingAs($this->u1);
    Livewire::test(MatchDashboard::class, ['match' => $finished])
        ->assertSee('پایان رسمی مسابقه و تالار قهرمانان')
        ->assertSee('پادشاه ناوگان')
        ->assertSee('سلطان لجستیک و بار');
});

test('NotificationCenter tracks unread chat messages and clears when RoomChatDrawer opens', function () {
    $diplomacy = app(DiplomacyService::class);
    $this->a1->update(['last_chat_read_at' => now()->subMinutes(5)]);
    $diplomacy->sendMessage($this->a2, 'سلام، قرارداد تهران-دبی ببندیم؟', $this->a1->id);

    $this->actingAs($this->u1);
    Livewire::test(NotificationCenter::class, ['match' => $this->match])
        ->assertViewHas('unreadMessages', 1);

    Livewire::test(RoomChatDrawer::class, ['match' => $this->match])
        ->call('toggleDrawer')
        ->assertDispatched('chat-read');

    Livewire::test(NotificationCenter::class, ['match' => $this->match])
        ->assertViewHas('unreadMessages', 0);
});

test('ContractsAndDiplomacy Livewire supports lifting an active sanction with success toast', function () {
    $diplomacy = app(DiplomacyService::class);
    $sanction = $diplomacy->imposeSanction($this->a1, $this->a2, 'تست UI');

    $this->actingAs($this->u1);
    Livewire::test(ContractsAndDiplomacy::class, ['match' => $this->match])
        ->call('liftSanction', $sanction->id)
        ->assertDispatched('game-toast', type: 'success');

    expect($sanction->fresh()->is_active)->toBeFalse();
});
