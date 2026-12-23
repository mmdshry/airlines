<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Match\AirportManagement;
use App\Livewire\Match\ContractsAndDiplomacy;
use App\Livewire\Match\FinanceAndLeaderboard;
use App\Livewire\Match\FleetHub;
use App\Livewire\Match\FlightOperations;
use App\Livewire\Match\FreightCharterBoard;
use App\Livewire\Match\RoomChatDrawer;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\FreightOrder;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\FinanceLedgerService;
use App\Services\FleetManagementService;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);

    $lifecycle = app(MatchLifecycleService::class);
    $this->u1 = User::factory()->create();
    $this->u2 = User::factory()->create();

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $this->match = $lifecycle->createMatch($this->u1, 'تست خطا و همگام‌سازی', MatchTypeEnum::PRIVATE, 4, 14);
    $this->a1 = $lifecycle->joinMatch($this->match, $this->u1, $ika->id);
    $this->a2 = $lifecycle->joinMatch($this->match, $this->u2, $dxb->id);
    $this->match = $lifecycle->startMatch($this->match);
});

test('FleetHub dispatches Persian error toast when buying an aircraft without enough cash', function () {
    $expensive = Airplane::orderByDesc('purchase_price')->firstOrFail();

    $this->actingAs($this->u1);

    Livewire::test(FleetHub::class, ['match' => $this->match])
        ->call('buyFromCatalog', $expensive->id)
        ->assertDispatched('game-toast', type: 'error');
});

test('FinanceAndLeaderboard dispatches Persian error toast when borrowing over emergency loan cap', function () {
    $this->actingAs($this->u1);

    Livewire::test(FinanceAndLeaderboard::class, ['match' => $this->match])
        ->set('loanAmount', 99_000_000)
        ->call('borrowLoan')
        ->assertDispatched('game-toast', type: 'error');
});

test('FreightCharterBoard dispatches Persian error toast when dispatching order without selecting aircraft', function () {
    $this->actingAs($this->u1);

    $order = FreightOrder::where('game_match_id', $this->match->id)->first();
    if (! $order) {
        $dxbMatchAirport = $this->match->matchAirports()->where('airport_id', Airport::where('iata_code', 'DXB')->value('id'))->firstOrFail();
        $order = FreightOrder::create([
            'game_match_id' => $this->match->id,
            'origin_match_airport_id' => $this->a1->homeAirport->id,
            'destination_match_airport_id' => $dxbMatchAirport->id,
            'order_type' => 'express_cargo',
            'title_fa' => 'تست بار فوری',
            'weight_kg' => 5000,
            'vip_pax_count' => 0,
            'distance_km' => 1200,
            'base_reward' => 150000,
            'failure_penalty' => 40000,
            'status' => 'open',
            'deadline_at' => now()->addHours(2),
        ]);
    }

    Livewire::test(FreightCharterBoard::class, ['match' => $this->match])
        ->call('dispatchOrder', $order->id)
        ->assertDispatched('game-toast', type: 'error');
});

test('ContractsAndDiplomacy dispatches error toast on duplicate active route and empty sanction target', function () {
    $this->actingAs($this->u1);

    $neutralAirport = $this->match->matchAirports()->whereNull('owner_airline_id')->firstOrFail();

    // First proposal to neutral airport auto-activates
    Livewire::test(ContractsAndDiplomacy::class, ['match' => $this->match])
        ->set('targetAirportId', $neutralAirport->id)
        ->call('submitProposal')
        ->assertDispatched('game-toast', type: 'success');

    // Second proposal to the same route dispatches an error toast
    Livewire::test(ContractsAndDiplomacy::class, ['match' => $this->match])
        ->set('targetAirportId', $neutralAirport->id)
        ->call('submitProposal')
        ->assertDispatched('game-toast', type: 'error');

    // Empty sanction target no longer silently returns — emits error toast + validation error
    Livewire::test(ContractsAndDiplomacy::class, ['match' => $this->match])
        ->call('imposeSanction')
        ->assertHasErrors('sanctionAirlineId')
        ->assertDispatched('game-toast', type: 'error');
});

test('AirportManagement upgrade immediately syncs net_worth_cached without waiting for next tick', function () {
    $this->actingAs($this->u1);

    $finance = app(FinanceLedgerService::class);
    $finance->recalculateMatchLeaderboard($this->match);
    $beforeNetWorth = $this->a1->fresh()->net_worth_cached;

    Livewire::test(AirportManagement::class, ['match' => $this->match])
        ->call('upgrade', 'runway')
        ->assertDispatched('game-toast', type: 'success');

    $afterEquity = $finance->calculateAssetEquity($this->a1->fresh());
    expect($this->a1->fresh()->net_worth_cached)->toBe($afterEquity['net_worth'])
        ->and($this->a1->fresh()->net_worth_cached)->not->toBe($beforeNetWorth);
});

test('FlightOperations creates schedule cleanly with two-decimal cargo rates and dispatches success toast', function () {
    $this->actingAs($this->u1);

    $neutralAirport = $this->match->matchAirports()->whereNull('owner_airline_id')->firstOrFail();
    $contract = app(ContractNegotiationService::class)->proposeContract(
        proposer: $this->a1->fresh(),
        destinationAirport: $neutralAirport,
        contractPrice: 100_000,
        landingFeePerTon: 12,
        revenueSharePct: 10.0,
        isExclusive: false,
        isReciprocal: true,
        durationGameDays: 60,
    );

    $aircraft = $this->a1->operatedAirplanes()->firstOrFail();

    Livewire::test(FlightOperations::class, ['match' => $this->match])
        ->set('selectedContractId', $contract->id)
        ->set('selectedAircraftId', $aircraft->id)
        ->set('ecoPrice', 180)
        ->set('bizPrice', 520)
        ->set('vipPrice', 1200)
        ->set('genCargoRate', 1.56)
        ->set('expCargoRate', 4.44)
        ->call('createSchedule')
        ->assertHasNoErrors()
        ->assertDispatched('game-toast', type: 'success');
});

test('RoomChatDrawer shows inline Persian validation error on empty message', function () {
    $this->actingAs($this->u1);

    Livewire::test(RoomChatDrawer::class, ['match' => $this->match])
        ->set('isOpen', true)
        ->set('messageBody', '')
        ->call('send')
        ->assertHasErrors('messageBody');
});

test('Wave 3 UI supports real-world 4-module upgrades, zero-revenue-share tariffs, split Cargo/VIP charter tabs, and Hangar P2F conversion', function () {
    $this->actingAs($this->u1);

    // 1. AirportManagement: canonical mro_hangar upgrade + real-world tariffs (zero revenue share!)
    Livewire::test(AirportManagement::class, ['match' => $this->match])
        ->call('upgrade', 'mro_hangar')
        ->assertDispatched('game-toast', type: 'success')
        ->set('landingFeePerTon', 18)
        ->set('paxTerminalFee', 35)
        ->set('cargoHandlingFee', 120)
        ->set('transitFeePerPax', 30)
        ->call('saveTariffs')
        ->assertHasNoErrors()
        ->assertDispatched('game-toast', type: 'success');

    $home = $this->a1->homeAirport->fresh();
    expect($home->mro_level)->toBe(2)
        ->and((int) $home->default_landing_fee_per_ton)->toBe(18)
        ->and((int) $home->pax_terminal_fee)->toBe(35)
        ->and((int) $home->cargo_handling_fee)->toBe(120)
        ->and((float) $home->default_revenue_share_pct)->toBe(0.0);

    // 2. FreightCharterBoard: split Cargo vs VIP tabs
    Livewire::test(FreightCharterBoard::class, ['match' => $this->match])
        ->assertSet('boardTab', 'cargo')
        ->call('setBoardTab', 'vip')
        ->assertSet('boardTab', 'vip')
        ->call('setBoardTab', 'cargo')
        ->assertSet('boardTab', 'cargo');

    // 3. FleetHub: P2F conversion on an eligible passenger jet once MRO is L2
    $p2fModel = Airplane::where('is_p2f_convertible', true)->orderBy('purchase_price')->firstOrFail();
    $this->a1->deposit($p2fModel->purchase_price + (int) $p2fModel->p2f_conversion_cost + 5_000_000, ['category' => 'test_seed']);
    $p2fPlane = app(FleetManagementService::class)->buyNewOrClassicFromMarket($this->a1->fresh(), $p2fModel);

    Livewire::test(FleetHub::class, ['match' => $this->match])
        ->call('convertToP2f', $p2fPlane->id)
        ->assertDispatched('game-toast', type: 'success');

    expect($p2fPlane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::P2F_CONVERTING);
});
