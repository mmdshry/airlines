<?php

use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Academy\FlightAcademy;
use App\Livewire\Match\OnboardingGuide;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\FreightOrder;
use App\Models\User;
use App\Services\AirportUpgradeService;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\MatchLifecycleService;
use App\Services\OnboardingMissionService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Livewire\Livewire;

test('all 12 Flight Academy chapters render HTTP 200, live Persian search filters accurately, and config(game) constants match rendered content', function (): void {
    $user = User::factory()->create();

    $chapters = [
        'chess-start' => 'قانون شطرنج',
        'aircraft-catalog' => '۱۳۶ هواپیما',
        'pax-cargo-separation' => 'Zero Belly Cargo',
        'payload-fuel-mro' => 'Payload-Range',
        'airports-ils' => 'ILS',
        'weather-metar' => 'METAR',
        'economy-fees-lrf' => 'Eurocontrol',
        'competition-hub' => 'Softmax',
        'radar-atc' => '۱۳ فرمان خلبان',
        'tcas-emergencies' => 'TCAS II',
        'diplomacy-notam' => 'NOTAM',
        'grandmaster-ai' => 'استاد بزرگ',
    ];

    expect($chapters)->toHaveCount(12);

    // 1. Default /academy route renders HTTP 200
    $this->actingAs($user)
        ->get(route('academy.index'))
        ->assertOk()
        ->assertSee('قانون شطرنج')
        ->assertSee('$'.number_format((int) config('game.starting_cash', 50_000_000)));

    // 2. Every single one of the 12 deep-linked chapters returns HTTP 200 with its chapter heading & content
    foreach ($chapters as $slug => $expectedSnippet) {
        $this->actingAs($user)
            ->get(route('academy.index', ['chapter' => $slug]))
            ->assertOk()
            ->assertSee($expectedSnippet);
    }

    // 3. Verify live config('game') constants render accurately inside chapters
    $this->actingAs($user)
        ->get(route('academy.index', ['chapter' => 'payload-fuel-mro']))
        ->assertOk()
        ->assertSee(implode('٪ / ', config('game.fuel.allowed_reserve_pcts', [10, 15, 25])).'٪');

    $this->actingAs($user)
        ->get(route('academy.index', ['chapter' => 'economy-fees-lrf']))
        ->assertOk()
        ->assertSee(round(((float) config('game.lease.monthly_lrf_dry', 0.0085)) * 100, 2).'%')
        ->assertSee(round(((float) config('game.lease.monthly_lrf_wet', 0.0135)) * 100, 2).'%')
        ->assertSee('$'.number_format((float) config('game.airport_fees.overflight_nav_unit_rate', 65), 0))
        ->assertSee(round(((float) config('game.finance.emergency_loan_annual_interest_rate', 0.075)) * 100, 1).'%');

    $this->actingAs($user)
        ->get(route('academy.index', ['chapter' => 'tcas-emergencies']))
        ->assertOk()
        ->assertSee((string) config('game.emergency.fire_deadline_game_minutes', 22))
        ->assertSee('$'.number_format((int) config('game.fuel.crash_pax_liability_usd', 220_000)));

    $this->actingAs($user)
        ->get(route('academy.index', ['chapter' => 'diplomacy-notam']))
        ->assertOk()
        ->assertSee('$'.number_format((int) config('game.diplomacy.alliance_creation_cost', 2_500_000)));

    // 4. Live Persian search filters chapters accurately via Livewire component
    Livewire::actingAs($user)
        ->test(FlightAcademy::class)
        ->set('search', 'مونترال')
        ->assertSee('TCAS II')
        ->assertViewHas('searchResults', fn (array $results): bool => count($results) >= 1
            && collect($results)->pluck('slug')->contains('tcas-emergencies')
            && ! collect($results)->pluck('slug')->contains('chess-start'))
        ->set('search', 'Softmax')
        ->assertViewHas('searchResults', fn (array $results): bool => collect($results)->pluck('slug')->contains('competition-hub'))
        ->call('selectChapter', 'radar-atc')
        ->assertSet('chapter', 'radar-atc')
        ->assertSet('search', '');
});

test('OnboardingMissionService evaluates all 10 milestones against real DB state, persists tutorial_progress, and supports markStepVisited, dismiss, and reset', function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);

    $missions = app(OnboardingMissionService::class);
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $fleet = app(FleetManagementService::class);
    $upgrades = app(AirportUpgradeService::class);
    $diplomacy = app(DiplomacyService::class);

    $user = User::factory()->create(['name' => 'فرمانده تازه‌کار']);
    $rival = User::factory()->create(['name' => 'رقیب آموزشی']);

    // Initially 0 / 10 completed
    $s0 = $missions->evaluate($user);
    expect($s0['total_count'])->toBe(10)
        ->and($s0['completed_count'])->toBe(0)
        ->and($s0['percent'])->toBe(0)
        ->and($s0['is_complete'])->toBeFalse()
        ->and($s0['next_mission']['key'])->toBe('enter_match');

    // Milestone 1: enter_match (create & join active match)
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $match = $lifecycle->createMatch($user, 'مسابقه آموزشی ۱۰ مرحله', MatchTypeEnum::PRIVATE, 4, 20);
    $airline = $lifecycle->joinMatch($match, $user, $ika->id, 'ایرلاین آموزش');
    $rivalAirline = $lifecycle->joinMatch($match, $rival, $dxb->id, 'ایرلاین رقیب');
    $match = $lifecycle->startMatch($match);

    $s1 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s1['completed_count'])->toBe(1)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('enter_match');

    // Milestone 2: explore_radar via markStepVisited (and verify invalid keys are ignored!)
    $missions->markStepVisited($user->fresh(), 'nonexistent_invalid_step');
    expect($user->fresh()->tutorial_progress)->not->toHaveKey('nonexistent_invalid_step');

    $missions->markStepVisited($user->fresh(), 'explore_radar');
    $s2 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s2['completed_count'])->toBe(2)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('explore_radar');

    // Milestone 3: sign_contract (active route contract)
    $contract = $contracts->proposeContract($airline->fresh(), $rivalAirline->homeAirport, 100_000, 14, 0.0, false, true, 60, null, true, true);
    $contract = $contracts->accept($rivalAirline->fresh(), $contract);
    $s3 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s3['completed_count'])->toBe(3)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('sign_contract');

    // Milestone 4: create_schedule (first flight schedule)
    $starterPlane = $airline->operatedAirplanes()->firstOrFail();
    $ops->createRecurringSchedule($airline->fresh(), $contract->fresh(), $starterPlane, 220, 560, 1200, 0, 0, 15);
    $s4 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s4['completed_count'])->toBe(4)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('create_schedule');

    // Milestone 5: atc_interaction (real AtcRequest linked to airline)
    $flight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $airline->id,
        'airline_airplane_id' => $starterPlane->id,
        'origin_match_airport_id' => $airline->homeAirport->id,
        'destination_match_airport_id' => $rivalAirline->homeAirport->id,
        'flight_number' => 'TRN101',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1210,
        'duration_game_minutes' => 115,
        'status' => FlightStatusEnum::FLYING,
        'departed_at' => now()->subSeconds(30),
        'landed_at' => now()->addSeconds(90),
    ]);
    AtcRequest::create([
        'game_match_id' => $match->id,
        'flight_id' => $flight->id,
        'airline_id' => $airline->id,
        'request_type' => AtcRequestTypeEnum::STEP_CLIMB_FL,
        'priority' => 1,
        'status' => AtcRequestStatusEnum::APPROVED,
        'initiator' => 'player_command',
        'responder_type' => 'ai_atc',
        'payload_json' => ['target_alt_ft' => 37000],
        'requested_at' => now(),
        'responded_at' => now(),
    ]);
    $s5 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s5['completed_count'])->toBe(5)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('atc_interaction');

    // Milestone 6: grow_fleet (buy a 2nd aircraft from market)
    $cargoModel = Airplane::where('slug', 'boeing-737-400sf')->firstOrFail();
    $secondPlane = $fleet->buyNewOrClassicFromMarket($airline->fresh(), $cargoModel);
    $s6 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s6['completed_count'])->toBe(6)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('grow_fleet');

    // Milestone 7: claim_charter (claimed FreightOrder)
    FreightOrder::create([
        'game_match_id' => $match->id,
        'origin_match_airport_id' => $airline->homeAirport->id,
        'destination_match_airport_id' => $rivalAirline->homeAirport->id,
        'order_type' => FreightOrderTypeEnum::BULK_CARGO,
        'title_fa' => 'بار آزمایشی آموزشی',
        'distance_km' => 1210,
        'weight_kg' => 8000,
        'base_reward' => 45_000,
        'status' => FreightOrderStatusEnum::IN_TRANSIT,
        'claimed_by_airline_id' => $airline->id,
        'deadline_at' => now()->addHours(2),
    ]);
    $s7 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s7['completed_count'])->toBe(7)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('claim_charter');

    // Milestone 8: upgrade_airport (upgrade passenger terminal module to level 2)
    $upgrades->upgradeModule($airline->fresh(), $airline->homeAirport, 'passenger_terminal');
    $s8 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s8['completed_count'])->toBe(8)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('upgrade_airport');

    // Milestone 9: maintenance_or_p2f (start real Check A maintenance on idle 2nd aircraft)
    $secondPlane->update(['condition' => 78.0]);
    $fleet->startMaintenance($airline->fresh(), $secondPlane->fresh(), 'check_a');
    $s9 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s9['completed_count'])->toBe(9)
        ->and($user->fresh()->tutorial_progress)->toHaveKey('maintenance_or_p2f');

    // Milestone 10: diplomacy_finance (form an Alliance!)
    $diplomacy->createAlliance($airline->fresh(), 'اتحاد آموزشی آسمان', 'TRN');
    $s10 = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($s10['completed_count'])->toBe(10)
        ->and($s10['percent'])->toBe(100)
        ->and($s10['is_complete'])->toBeTrue()
        ->and($s10['next_mission'])->toBeNull()
        ->and($user->fresh()->tutorial_progress)->toHaveCount(10);

    // Dismiss & Reset persistence
    $missions->dismiss($user->fresh());
    expect($user->fresh()->tutorial_dismissed_at)->not->toBeNull();
    $sDismissed = $missions->evaluate($user->fresh(), $match, $airline->fresh());
    expect($sDismissed['is_dismissed'])->toBeTrue();

    $missions->reset($user->fresh());
    expect($user->fresh()->tutorial_progress)->toBe([])
        ->and($user->fresh()->tutorial_dismissed_at)->toBeNull();
});

test('OnboardingGuide renders cleanly inside match layout and supports drawer toggle, dismiss, and reset', function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);

    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['name' => 'فرمانده راهنما']);
    $u2 = User::factory()->create(['name' => 'حریف']);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست رندر راهنما', MatchTypeEnum::PRIVATE, 4, 20);
    $lifecycle->joinMatch($match, $u1, $ika->id);
    $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    // 1. Match dashboard page renders OnboardingGuide pill & Flight Academy navigation link cleanly!
    $this->actingAs($u1)
        ->get(route('match.dashboard', $match))
        ->assertOk()
        ->assertSeeLivewire(OnboardingGuide::class)
        ->assertSee('تور فرماندهی')
        ->assertSee('آکادمی آموزش');

    // 2. OnboardingGuide Livewire interactions work end-to-end
    Livewire::actingAs($u1)
        ->test(OnboardingGuide::class, ['match' => $match])
        ->assertSet('drawerOpen', false)
        ->call('toggleDrawer')
        ->assertSet('drawerOpen', true)
        ->assertSee('تور تعاملی فرماندهی')
        ->call('markVisited', 'explore_radar')
        ->assertDispatched('onboarding-progress-updated')
        ->call('dismissTour')
        ->assertSet('drawerOpen', false)
        ->assertDispatched('tour-spotlight-stop')
        ->call('resetTour')
        ->assertSet('drawerOpen', true)
        ->assertDispatched('onboarding-progress-updated');

    expect($u1->fresh()->tutorial_dismissed_at)->toBeNull();

    // 3. Visiting /m/{match}/finance automatically marks diplomacy_finance complete on mount!
    $this->actingAs($u1)
        ->get(route('match.finance', $match))
        ->assertOk()
        ->assertSeeLivewire(OnboardingGuide::class);

    expect($u1->fresh()->tutorial_progress)->toHaveKey('diplomacy_finance');
});
