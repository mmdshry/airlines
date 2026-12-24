<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Academy\FlightAcademy;
use App\Livewire\Match\AirportManagement;
use App\Livewire\Match\FinanceAndLeaderboard;
use App\Livewire\Match\OnboardingGuide;
use App\Livewire\Matches\SingleplayerSetup;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcTransmission;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\FreightOrder;
use App\Models\RouteDemandPool;
use App\Models\User;
use App\Services\AtcRequestService;
use App\Services\ContractNegotiationService;
use App\Services\DemandAndCompetitionEngine;
use App\Services\EmergencyDiversionService;
use App\Services\FinanceLedgerService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use App\Services\NotamService;
use App\Services\RadarSnapshotService;
use App\Services\SingleplayerMatchService;
use App\Services\TcasAndFuelSafetyService;
use App\Services\TrajectoryEvaluator;
use App\Services\WeatherAndWindService;
use App\Services\WorldEventService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

test('classic aircraft tick-0 retention >= 99%, lessee refundable deposit counted in asset equity, and airport capex valued at 95%', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $fleet = app(FleetManagementService::class);
    $finance = app(FinanceLedgerService::class);

    $user = User::factory()->create(['name' => 'تست اقتصاد دارایی']);
    $rival = User::factory()->create(['name' => 'رقیب اقتصادی']);
    $match = $lifecycle->createMatch($user, 'آزمون ارزش خالص فاز ۴', MatchTypeEnum::PRIVATE, 4, 14);

    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $airline = $lifecycle->joinMatch($match, $user, $dxb->id, 'دبی اکویتی');
    $lifecycle->joinMatch($match, $rival, $ika->id, 'تهران اکویتی');
    $match = $lifecycle->startMatch($match);

    // Ensure sufficient cash to buy a classic aircraft + place a market lease deposit
    $finance->deposit($airline->fresh(), 120_000_000, 'test_capital', 'تزریق سرمایه تست');

    $classicModel = Airplane::where('is_used_market_only', true)
        ->where('purchase_price', '>', 0)
        ->orderBy('purchase_price')
        ->firstOrFail();

    $classicPlane = $fleet->buyNewOrClassicFromMarket($airline->fresh(), $classicModel);
    $classicPlane->load('airplane');

    $retentionRatio = $classicPlane->depreciatedValue() / max(1, (int) $classicModel->purchase_price);
    expect($retentionRatio)->toBeGreaterThanOrEqual(0.99);

    // Market lease refundable deposit must be counted (prorated by condition) in calculateAssetEquity()
    $modernModel = Airplane::where('is_used_market_only', false)
        ->where('purchase_price', '>', 0)
        ->orderBy('purchase_price')
        ->firstOrFail();

    $lease = $fleet->leaseFromMarket($airline->fresh(), $modernModel, 30, null, LeaseTypeEnum::DRY);
    $lease->load('airlineAirplane');
    $expectedDepositEquity = (int) round(((int) $lease->deposit_amount) * (((float) $lease->airlineAirplane->condition) / 100.0));

    // Airport capex must be valued at 95%
    $airline->homeAirport->update(['total_upgrade_invested' => 20_000_000]);

    $equity = $finance->calculateAssetEquity($airline->fresh());

    expect($equity['lease_deposit_value'])->toBe($expectedDepositEquity)
        ->and($equity['lease_deposit_value'])->toBeGreaterThan(0)
        ->and($equity['airport_value'])->toBe(19_000_000)
        ->and($equity['net_worth'])->toBe(
            $equity['cash']
            + $equity['fleet_value']
            + $equity['airport_value']
            + $equity['lease_deposit_value']
            - $equity['loan_balance']
        );
});

test('DemandAndCompetitionEngine enforces price elasticity (1.25x vs 0.95x), game-time transit window scaling, and batched pool regeneration queries', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $demand = app(DemandAndCompetitionEngine::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $u3 = User::factory()->create();

    $match = $lifecycle->createMatch($u1, 'آزمون کشش قیمت و ترانزیت', MatchTypeEnum::PRIVATE, 4, 14);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ist = Airport::where('iata_code', 'IST')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aFair = $lifecycle->joinMatch($match, $u1, $dxb->id, 'ایرلاین منصف');
    $aOver = $lifecycle->joinMatch($match, $u2, $ist->id, 'ایرلاین گران‌فروش');
    $aFra = $lifecycle->joinMatch($match, $u3, $fra->id, 'ایرلاین فرانکفورت');
    $match = $lifecycle->startMatch($match);

    // 1. Price elasticity: identical boarding flights on DXB -> IST at 0.95x vs 1.25x reference price
    $originHub = $aFair->homeAirport;
    $destHub = $aOver->homeAirport;
    $farHub = $aFra->homeAirport;

    $pool = RouteDemandPool::where('game_match_id', $match->id)
        ->where('origin_match_airport_id', $originHub->id)
        ->where('destination_match_airport_id', $destHub->id)
        ->firstOrFail();

    $pool->update([
        'economy_pax' => 240,
        'business_pax' => 28,
        'vip_pax' => 4,
    ]);

    $ref = $geo->referencePrices((int) $pool->distance_km);
    $planeFair = $aFair->operatedAirplanes()->with('airplane')->firstOrFail();
    $planeOver = $aOver->operatedAirplanes()->with('airplane')->firstOrFail();

    // Align identical cabin seating & airline reputations so price is the sole differentiator
    $planeFair->update(['eco_seats' => 140, 'biz_seats' => 16, 'vip_seats' => 0]);
    $planeOver->update(['eco_seats' => 140, 'biz_seats' => 16, 'vip_seats' => 0]);
    $aFair->update(['reputation' => 80.0]);
    $aOver->update(['reputation' => 80.0]);

    $fairFlight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aFair->id,
        'airline_airplane_id' => $planeFair->id,
        'origin_match_airport_id' => $originHub->id,
        'destination_match_airport_id' => $destHub->id,
        'flight_number' => 'FR101',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => (int) $pool->distance_km,
        'duration_game_minutes' => 240,
        'eco_price' => round($ref['economy'] * 0.95),
        'biz_price' => round($ref['business'] * 0.95),
        'vip_price' => 0,
        'status' => FlightStatusEnum::BOARDING,
        'departed_at' => now()->addSeconds(5),
        'landed_at' => now()->addMinutes(4),
    ]);

    $overpricedFlight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aOver->id,
        'airline_airplane_id' => $planeOver->id,
        'origin_match_airport_id' => $originHub->id,
        'destination_match_airport_id' => $destHub->id,
        'flight_number' => 'OV202',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => (int) $pool->distance_km,
        'duration_game_minutes' => 240,
        'eco_price' => round($ref['economy'] * 1.25),
        'biz_price' => round($ref['business'] * 1.25),
        'vip_price' => 0,
        'status' => FlightStatusEnum::BOARDING,
        'departed_at' => now()->addSeconds(5),
        'landed_at' => now()->addMinutes(4),
    ]);

    $demand->allocateBoardingFlights($match->fresh());

    $fairFlight->refresh();
    $overpricedFlight->refresh();

    $fairLf = $fairFlight->totalPassengers() / max(1, $planeFair->effectiveTotalSeats());
    $overLf = $overpricedFlight->totalPassengers() / max(1, $planeOver->effectiveTotalSeats());

    expect($fairLf)->toBeGreaterThan($overLf + 0.15)
        ->and($fairFlight->totalPassengers())->toBeGreaterThan($overpricedFlight->totalPassengers());

    // 2. Game-time transit window scaling at 240x (speed_multiplier=4.0, time_scale=60 -> 240 game mins = 60 real sec)
    $match->update(['time_scale' => 60, 'speed_multiplier' => 4.0]);
    Flight::where('game_match_id', $match->id)->update(['status' => FlightStatusEnum::LANDED]);

    $transitPool = RouteDemandPool::where('game_match_id', $match->id)
        ->where('origin_match_airport_id', $originHub->id)
        ->where('destination_match_airport_id', $farHub->id)
        ->firstOrFail();
    $transitPool->update(['economy_pax' => 200, 'business_pax' => 20, 'vip_pax' => 2]);

    $leg1 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aFair->id,
        'airline_airplane_id' => $planeFair->id,
        'origin_match_airport_id' => $originHub->id,
        'destination_match_airport_id' => $destHub->id,
        'flight_number' => 'TR100',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => (int) $pool->distance_km,
        'duration_game_minutes' => 240,
        'eco_price' => round($ref['economy'] * 0.95),
        'biz_price' => round($ref['business'] * 0.95),
        'vip_price' => 0,
        'status' => FlightStatusEnum::BOARDING,
        'departed_at' => now()->addSeconds(5),
        'landed_at' => now()->addMinutes(4),
    ]);

    // Too far in game time at 240x: +240 real sec = 960 game mins (16 game hours) > 240 game-min window
    $leg2TooFar = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aFair->id,
        'airline_airplane_id' => $planeFair->id,
        'origin_match_airport_id' => $destHub->id,
        'destination_match_airport_id' => $farHub->id,
        'flight_number' => 'TR200',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1900,
        'duration_game_minutes' => 180,
        'eco_price' => 240,
        'biz_price' => 560,
        'vip_price' => 0,
        'status' => FlightStatusEnum::SCHEDULED,
        'departed_at' => now()->addSeconds(240),
        'landed_at' => now()->addSeconds(400),
    ]);

    // Inside game-time window at 240x: +35 real sec = 140 game mins (within 45..240 game mins)
    $leg2InWindow = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aFair->id,
        'airline_airplane_id' => $planeFair->id,
        'origin_match_airport_id' => $destHub->id,
        'destination_match_airport_id' => $farHub->id,
        'flight_number' => 'TR201',
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'distance_km' => 1900,
        'duration_game_minutes' => 180,
        'eco_price' => 240,
        'biz_price' => 560,
        'vip_price' => 0,
        'status' => FlightStatusEnum::SCHEDULED,
        'departed_at' => now()->addSeconds(35),
        'landed_at' => now()->addSeconds(180),
    ]);

    $demand->allocateBoardingFlights($match->fresh());

    expect((int) $leg2TooFar->fresh()->transit_pax)->toBe(0)
        ->and((int) $leg2InWindow->fresh()->transit_pax)->toBeGreaterThan(0)
        ->and((int) $leg1->fresh()->transit_pax)->toBeGreaterThan(0);

    // 3. Batched pool regeneration query count across all 20-hub corridors (380 pools -> <= 10 SQL queries!)
    $spUser = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fullMatch = app(SingleplayerMatchService::class)->createAndStart(
        player: $spUser,
        playerAirportId: $ika->id,
        customAirlineName: 'ایران بنچمارک',
        aiCount: 19,
        difficultyMode: 'professional',
        durationMinutes: 24,
        startPreset: 'standard',
    );

    RouteDemandPool::where('game_match_id', $fullMatch->id)->update([
        'economy_pax' => 10,
        'business_pax' => 2,
        'general_cargo_kg' => 500,
        'last_regenerated_game_min' => 0,
    ]);
    $fullMatch->update(['game_clock_minutes' => 60]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $demand->regeneratePools($fullMatch->fresh(), 1.0);
    $regenQueries = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect(RouteDemandPool::where('game_match_id', $fullMatch->id)->count())->toBeGreaterThanOrEqual(300)
        ->and($regenQueries)->toBeLessThanOrEqual(10);
});

test('WorldEventService keeps cargo charter distances <= 8,800 km and spawns light-freighter weight tier <= 28,000 kg', function (): void {
    $spService = app(SingleplayerMatchService::class);
    $worldEvents = app(WorldEventService::class);

    $user = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $match = $spService->createAndStart(
        player: $user,
        playerAirportId: $ika->id,
        customAirlineName: 'تست چارتری',
        aiCount: 19,
        difficultyMode: 'professional',
        durationMinutes: 24,
        startPreset: 'standard',
    );

    $observedDistances = [];
    $observedWeights = [];

    for ($round = 0; $round < 8; $round++) {
        FreightOrder::where('game_match_id', $match->id)->delete();
        $worldEvents->maintainFreightCharterBoard($match->fresh());

        $cargoOrders = FreightOrder::where('game_match_id', $match->id)
            ->whereIn('order_type', [FreightOrderTypeEnum::EXPRESS_CARGO, FreightOrderTypeEnum::BULK_CARGO])
            ->get();

        foreach ($cargoOrders as $order) {
            $observedDistances[] = (int) $order->distance_km;
            $observedWeights[] = (int) $order->weight_kg;
        }
    }

    expect($observedDistances)->not->toBeEmpty()
        ->and(max($observedDistances))->toBeLessThanOrEqual(8_800)
        ->and(min($observedWeights))->toBeGreaterThanOrEqual(12_000)
        ->and(min($observedWeights))->toBeLessThanOrEqual(28_000);
});

test('AtcRequestService records weather deviation detour_distance_km and formats clean English emergency radio phrases without snake_case', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);
    $atcSvc = app(AtcRequestService::class);
    $weather = app(WeatherAndWindService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();

    $match = $lifecycle->createMatch($u1, 'آزمون رادیو اضطراری و طوفان', MatchTypeEnum::PRIVATE, 4, 14);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aIka = $lifecycle->joinMatch($match, $u1, $ika->id, 'تهران ایر');
    $aFra = $lifecycle->joinMatch($match, $u2, $fra->id, 'فرانکفورت ایر');
    $match = $lifecycle->startMatch($match);

    $c = $contracts->proposeContract($aIka->fresh(), $aFra->homeAirport, 100_000, 14, 0.0, false, true, 60, null, true, false);
    $c = $contracts->accept($aFra->fresh(), $c);

    $plane = $aIka->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($aIka->fresh(), $c->fresh(), $plane, 280, 680, 1400, 0, 0);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $tick->fastForwardMatch($match, 45);
    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();
    $flight->refresh();

    expect($flight->status)->toBe(FlightStatusEnum::FLYING)
        ->and((int) $flight->detour_distance_km)->toBe(0);

    // Place a convective storm right ahead along the flight's remaining path
    $live = app(TrajectoryEvaluator::class)->evaluate($flight);
    $destAp = $aFra->homeAirport->airport;
    $stormLat = (((float) $live['lat']) + ((float) $destAp->latitude)) * 0.5;
    $stormLng = (((float) $live['lng']) + ((float) $destAp->longitude)) * 0.5;
    $storm = [
        'id' => 'cb-test-regression-1',
        'lat' => round($stormLat, 4),
        'lng' => round($stormLng, 4),
        'radius_km' => 220,
        'top_fl' => 450,
        'severity' => 'severe',
        'ends_at' => now()->addHours(2)->toIso8601String(),
    ];

    $ws = $weather->ensureAndTickWeather($match->fresh());
    $ws->update(['enroute_storms_json' => [$storm]]);
    WeatherAndWindService::clearCache($match->id);

    $wxReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::WEATHER_DEVIATION, ['storm' => $storm]);

    expect($wxReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and((int) $flight->fresh()->detour_distance_km)->toBeGreaterThan(0)
        ->and((int) $flight->fresh()->detour_fuel_cost)->toBeGreaterThan(0);

    // Verify clean English emergency phrases (MAYDAY FUEL & AVIONICS FAULT — zero raw snake_case!)
    $divAirports = DiversionAirport::orderBy('id')->take(2)->get();
    expect($divAirports)->toHaveCount(2);

    $flight->fresh()->update(['atc_cooldowns_json' => null]);
    $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::MAYDAY_DIVERSION, [
        'emergency_type' => 'mayday_fuel',
        'target_type' => 'diversion',
        'target_id' => $divAirports[0]->id,
    ]);

    $flight->fresh()->update(['atc_cooldowns_json' => null, 'status' => FlightStatusEnum::FLYING]);
    $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::PAN_PAN_DIVERSION, [
        'emergency_type' => 'avionics_fault',
        'target_type' => 'diversion',
        'target_id' => $divAirports[1]->id,
    ]);

    $englishLogs = AtcTransmission::where('flight_id', $flight->id)
        ->pluck('message_en')
        ->filter()
        ->implode("\n");

    expect($englishLogs)->toContain('MAYDAY FUEL')
        ->and($englishLogs)->toContain('AVIONICS FAULT')
        ->and($englishLogs)->not->toContain('mayday_fuel')
        ->and($englishLogs)->not->toContain('avionics_fault')
        ->and($englishLogs)->not->toContain('MAYDAY_FUEL')
        ->and($englishLogs)->not->toContain('AVIONICS_FAULT');
});

test('SingleplayerMatchService assigns Grandmaster bot ELOs strictly within 1440..1680 without cross-difficulty mutation', function (): void {
    $spService = app(SingleplayerMatchService::class);
    $user = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    // First spin up an Amateur match so we verify Grandmaster bots are isolated and never inherit Amateur ELOs
    $spService->createAndStart(
        player: $user,
        playerAirportId: $ika->id,
        customAirlineName: 'تست آماتور',
        aiCount: 19,
        difficultyMode: 'amateur',
        durationMinutes: 20,
        startPreset: 'standard',
    );

    $gmMatch = $spService->createAndStart(
        player: $user,
        playerAirportId: $ika->id,
        customAirlineName: 'تست استادبزرگ',
        aiCount: 19,
        difficultyMode: 'grandmaster',
        durationMinutes: 20,
        startPreset: 'standard',
    );

    $gmBots = $gmMatch->airlines()
        ->where('is_ai', true)
        ->with('user')
        ->get();

    expect($gmBots)->toHaveCount(19);

    foreach ($gmBots as $botAirline) {
        expect($botAirline->user)->not->toBeNull()
            ->and((bool) $botAirline->user->is_bot)->toBeTrue()
            ->and((int) $botAirline->user->elo_rating)->toBeGreaterThanOrEqual(1440)
            ->and((int) $botAirline->user->elo_rating)->toBeLessThanOrEqual(1680);
    }
});

test('rendered Blade and Livewire views enforce Phase 4 UI/UX, RTL, A11y, and NOTAM breakdown fixes', function (): void {
    $spService = app(SingleplayerMatchService::class);
    $user = User::factory()->create(['name' => 'فرمانده تست رابط کاربری']);
    $user->forceFill(['email_verified_at' => now()])->save();

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $match = $spService->createAndStart(
        player: $user,
        playerAirportId: $ika->id,
        customAirlineName: 'ایران UI تست',
        aiCount: 5,
        difficultyMode: 'professional',
        durationMinutes: 20,
        startPreset: 'standard',
    );

    $this->actingAs($user);

    // 1. /singleplayer range slider has dir="ltr"
    $spResponse = $this->get(route('singleplayer.setup'));
    $spResponse->assertOk();
    $spHtml = $spResponse->getContent();
    expect($spHtml)->toMatch('/<input[^>]*id="sp_ai_count"[^>]*type="range"[^>]*dir="ltr"/')
        ->and(Livewire::test(SingleplayerSetup::class)->html())->toContain('id="sp_ai_count"');

    // 2. finance-and-leaderboard loan input has valid max= (never max="0" when credit available) and no -$0
    $financeHtml = Livewire::test(FinanceAndLeaderboard::class, ['match' => $match])->html();
    expect($financeHtml)->not->toContain('-$0')
        ->and($financeHtml)->not->toContain('max="0"');

    preg_match('/<input[^>]*id="loan_amount_input"[^>]*max="(\d+)"/', $financeHtml, $loanMaxMatch);
    expect($loanMaxMatch)->not->toBeEmpty()
        ->and((int) $loanMaxMatch[1])->toBeGreaterThanOrEqual(50_000);

    // 3. airport-management displays all 5 NOTAM cost breakdown lines
    $airportHtml = Livewire::test(AirportManagement::class, ['match' => $match])->html();
    expect($airportHtml)
        ->toContain('هزینه پایه')
        ->toContain('ضریب سطح هاب')
        ->toContain('اختلال پروازها')
        ->toContain('قراردادهای فعال')
        ->toContain('ضریب ارزش خالص');

    // 4. toast-stack has 'warning' style at z-[90]
    $toastHtml = Blade::render('<x-toast-stack />');
    expect($toastHtml)
        ->toContain('z-[90]')
        ->toContain("toast.type === 'warning'")
        ->toContain('bg-amber-950/95');

    // 5. navigation renders 2-tier match sub-nav with all 7 operational tabs
    $matchPageHtml = $this->get(route('match.finance', $match))->assertOk()->getContent();
    expect($matchPageHtml)
        ->toContain('role="navigation" aria-label="بخش‌های مسابقه"')
        ->toContain('رادار زنده')
        ->toContain('پروازها')
        ->toContain('قراردادها')
        ->toContain('ناوگان')
        ->toContain('بار و VIP')
        ->toContain('فرودگاه')
        ->toContain('مالی و رتبه')
        ->and($matchPageHtml)->not->toContain('fixed bottom-4 right-4');

    // 6. flight-academy has explicit <label for= matching calculator inputs
    $academyHtml = Livewire::test(FlightAcademy::class)->html();
    expect($academyHtml)
        ->toContain('<label for="calc_fuel_preset"')
        ->toContain('<label for="calc_fuel_distance"')
        ->toContain('<label for="calc_fuel_reserve"')
        ->toContain('<label for="calc_fuel_wind"')
        ->toContain('<label for="calc_fuel_index"')
        ->toContain('<label for="calc_rwy_base"')
        ->toContain('<label for="calc_rwy_avail"')
        ->toContain('<label for="calc_rwy_elev"')
        ->toContain('<label for="calc_rwy_surface"')
        ->toContain('<label for="calc_rwy_emergency"');

    // 7. onboarding-guide no longer renders the obstructive fixed bottom-4 right-4 floating banner
    $onboardingHtml = Livewire::test(OnboardingGuide::class, ['match' => $match])->html();
    expect($onboardingHtml)->not->toContain('fixed bottom-4 right-4');
});

test('market-leased aircraft cannot be sold via sellInstantToMarket or listForUsedSale and wallet balance stays unchanged', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $fleet = app(FleetManagementService::class);
    $finance = app(FinanceLedgerService::class);

    $u1 = User::factory()->create(['name' => 'تست ضد اکسپلویت لیزینگ']);
    $u2 = User::factory()->create(['name' => 'رقیب لیزینگ']);

    $match = $lifecycle->createMatch($u1, 'آزمون مسدودسازی فروش لیزینگ', MatchTypeEnum::PRIVATE, 4, 14);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $airline = $lifecycle->joinMatch($match, $u1, $dxb->id, 'امارات لیزینگ');
    $lifecycle->joinMatch($match, $u2, $ika->id, 'تهران لیزینگ');
    $lifecycle->startMatch($match);

    $finance->deposit($airline->fresh(), 40_000_000, 'test_capital', 'تزریق سرمایه تست لیزینگ');

    $expensiveModel = Airplane::where('purchase_price', '>=', 20_000_000)
        ->orderByDesc('purchase_price')
        ->firstOrFail();

    $lease = $fleet->leaseFromMarket($airline->fresh(), $expensiveModel, 30, null, LeaseTypeEnum::DRY);
    $leasedPlane = $lease->airlineAirplane->fresh();

    expect((int) $leasedPlane->purchase_value)->toBe(0)
        ->and($leasedPlane->activeLease()->exists())->toBeTrue();

    $balanceAfterLease = $airline->fresh()->balanceInt;

    expect(fn () => $fleet->sellInstantToMarket($airline->fresh(), $leasedPlane->fresh()))
        ->toThrow(RuntimeException::class, 'هواپیمای استیجاری متعلق به بازار لیزینگ است');

    expect($airline->fresh()->balanceInt)->toBe($balanceAfterLease)
        ->and($leasedPlane->fresh())->not->toBeNull()
        ->and($leasedPlane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::IDLE);

    expect(fn () => $fleet->listForUsedSale($airline->fresh(), $leasedPlane->fresh(), $leasedPlane->depreciatedValue()))
        ->toThrow(RuntimeException::class, 'هواپیمای استیجاری متعلق به بازار لیزینگ است');

    expect($airline->fresh()->balanceInt)->toBe($balanceAfterLease)
        ->and($leasedPlane->fresh()->status)->toBe(AirlineAirplaneStatusEnum::IDLE);
});

test('mid-flight NOTAM closure on a low-fuel flight past halfway diverts safely to a reachable alternate instead of forcing impossible RTB', function (): void {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $notams = app(NotamService::class);
    $safety = app(TcasAndFuelSafetyService::class);
    $emergencies = app(EmergencyDiversionService::class);

    $u1 = User::factory()->create(['name' => 'تست سوخت نوتام ۱']);
    $u2 = User::factory()->create(['name' => 'تست سوخت نوتام ۲']);

    $match = $lifecycle->createMatch($u1, 'آزمون ایمنی سوخت نوتام', MatchTypeEnum::PRIVATE, 4, 14);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aIka = $lifecycle->joinMatch($match, $u1, $ika->id, 'تهران ایمن');
    $aFra = $lifecycle->joinMatch($match, $u2, $fra->id, 'فرانکفورت نوتام');
    $match = $lifecycle->startMatch($match);

    $contract = $contracts->proposeContract($aIka->fresh(), $aFra->homeAirport, 100_000, 14, 0.0, false, true, 60, null, true, false);
    $contracts->accept($aFra->fresh(), $contract);

    $plane = $aIka->operatedAirplanes()->with('airplane')->firstOrFail();
    $sched = $ops->createRecurringSchedule($aIka->fresh(), $contract->fresh(), $plane, 280, 680, 1400, 0, 0, 10);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();

    // Place flight past halfway (~78% along IKA -> FRA) with tight fuel so RTB to IKA is impossible
    // while nearby European alternates (VIE/MUC/PRG/etc.) are easily reachable!
    $flight->update([
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'trajectory_json' => null,
        'departed_at' => now()->subSeconds(156),
        'airborne_at' => now()->subSeconds(150),
        'touchdown_at' => now()->addSeconds(36),
        'arrived_gate_at' => now()->addSeconds(40),
        'landed_at' => now()->addSeconds(44),
    ]);
    GameTickEngine::invalidateFlightEvalCache($flight->id);

    $preFuel = $safety->computeLiveFuelState($flight->fresh());
    expect($preFuel['remaining_kg'])->toBeGreaterThan(1_500);

    // Destination FRA closes its airspace via NOTAM while flight is past point-of-no-return
    $notams->issueNotam($aFra->fresh(), 15, 'military_exercise', 'بستن ناگهانی حریم هوایی فرانکفورت');

    $afterNotam = $flight->fresh();

    expect($afterNotam->status)->toBe(FlightStatusEnum::DIVERTING)
        ->and($afterNotam->return_reason)->toBeNull()
        ->and($afterNotam->diverted_from_match_airport_id)->toBe($aFra->homeAirport->id)
        ->and($afterNotam->emergency_type)->toBeIn([EmergencyTypeEnum::MAYDAY_FUEL, EmergencyTypeEnum::MINIMUM_FUEL])
        ->and($afterNotam->diverted_to_diversion_airport_id !== null || $afterNotam->diverted_to_match_airport_id !== null)->toBeTrue()
        ->and($afterNotam->diverted_to_match_airport_id)->not->toBe($aFra->homeAirport->id)
        ->and($afterNotam->diverted_to_match_airport_id)->not->toBe($aIka->homeAirport->id);

    // Verify fuel monitoring does NOT crash the safely diverted flight, and it completes emergency landing cleanly
    $safety->processFuelMonitoring($match->fresh());
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::DIVERTING);

    $flight->fresh()->update(['landed_at' => now()->subSecond()]);
    $settled = $emergencies->completeEmergencyLanding($flight->fresh());

    expect($settled->status)->toBeIn([FlightStatusEnum::EMERGENCY_LANDED, FlightStatusEnum::INCIDENT])
        ->and($settled->status)->not->toBe(FlightStatusEnum::CRASHED)
        ->and($plane->fresh()->status)->not->toBe(AirlineAirplaneStatusEnum::CRASHED);
});

test('diverted ferry recovery flight resolves real DiversionAirport origin instead of GRU to GRU in radar snapshot', function (): void {
    $this->seed([AirportSeeder::class, AirplaneSeeder::class, DiversionAirportSeeder::class]);

    $lifecycle = app(MatchLifecycleService::class);
    $ops = app(FlightOperationsService::class);
    $radar = app(RadarSnapshotService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $match = $lifecycle->createMatch($u1, 'آزمون مبدأ بازگشت اضطراری', MatchTypeEnum::PRIVATE, 4, 14);
    $gru = Airport::where('iata_code', 'GRU')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();

    $aGru = $lifecycle->joinMatch($match, $u1, $gru->id, 'برزیل ایر');
    $lifecycle->joinMatch($match, $u2, $ika->id, 'ایران ایر');
    $match = $lifecycle->startMatch($match);

    $eze = DiversionAirport::where('iata_code', 'EZE')->firstOrFail();
    $plane = $aGru->operatedAirplanes()->firstOrFail();
    $plane->update([
        'status' => AirlineAirplaneStatusEnum::DIVERTED_GROUNDED,
        'current_match_airport_id' => $aGru->homeAirport->id,
        'current_diversion_airport_id' => $eze->id,
    ]);

    $ferry = $ops->dispatchFerryFromDiversion($aGru->fresh(), $plane->fresh(), $aGru->homeAirport->fresh());

    expect($ferry->flight_type)->toBe(FlightTypeEnum::FERRY)
        ->and($ferry->origin_match_airport_id)->toBe($aGru->homeAirport->id)
        ->and($ferry->destination_match_airport_id)->toBe($aGru->homeAirport->id)
        ->and($ferry->trajectory_json['origin_iata'] ?? null)->toBe('EZE');

    $snapshot = $radar->buildSnapshot($match->fresh(), $aGru->fresh(), includeStatic: false);
    $flightRow = collect($snapshot['flights'])->firstWhere('id', $ferry->id);
    $gruHub = collect($snapshot['airports'])->firstWhere('iata', 'GRU');

    expect($flightRow)->not->toBeNull()
        ->and($flightRow['origin']['iata'])->toBe('EZE')
        ->and($flightRow['origin']['city_fa'])->toBe($eze->city_fa)
        ->and($flightRow['origin']['lat'])->toEqualWithDelta((float) $eze->latitude, 0.001)
        ->and($flightRow['origin']['lng'])->toEqualWithDelta((float) $eze->longitude, 0.001)
        ->and($flightRow['destination']['iata'])->toBe('GRU')
        ->and($flightRow['diverted_to_iata'])->toBeNull()
        ->and($flightRow['bearing'])->toBeGreaterThan(0.0);

    expect(collect($gruHub['departures'])->firstWhere('flight_id', $ferry->id))->toBeNull();
    $arrivalRow = collect($gruHub['arrivals'])->firstWhere('flight_id', $ferry->id);
    expect($arrivalRow)->not->toBeNull()
        ->and($arrivalRow['from_iata'])->toBe('EZE')
        ->and($arrivalRow['from_city'])->toBe($eze->city_fa);
});

test('ILS visibility error formats CAT I without underscores and UI polish copy/steps stay consistent', function (): void {
    $this->seed([AirportSeeder::class, AirplaneSeeder::class, DiversionAirportSeeder::class]);

    $lifecycle = app(MatchLifecycleService::class);
    $ops = app(FlightOperationsService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $match = $lifecycle->createMatch($u1, 'آزمون خطای ILS و رابط کاربری', MatchTypeEnum::PRIVATE, 4, 14);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $aIka = $lifecycle->joinMatch($match, $u1, $ika->id, 'تهران پولیش');
    $lifecycle->joinMatch($match, $u2, $dxb->id, 'دبی پولیش');
    $match = $lifecycle->startMatch($match);

    $plane = $aIka->operatedAirplanes()->with('airplane')->firstOrFail()->airplane;
    $check = $ops->validateRunwayLengthForAirport($plane, $aIka->homeAirport->fresh(), true, ['visibility_m' => 250, 'surface' => 'DRY']);

    expect($check['ok'])->toBeFalse()
        ->and((string) $check['reason_fa'])->toContain('CAT I')
        ->and((string) $check['reason_fa'])->not->toContain('CAT_I');

    Livewire::actingAs($u1)
        ->test(SingleplayerSetup::class)
        ->assertSeeHtml('<bdi dir="ltr">$30M</bdi>')
        ->assertSeeHtml('<bdi dir="ltr">$150M</bdi>')
        ->assertSeeHtml('<bdi dir="ltr">737-800</bdi>')
        ->assertSeeHtml('<bdi dir="ltr">767-300F</bdi>');

    Livewire::actingAs($u1)
        ->test(FinanceAndLeaderboard::class, ['match' => $match])
        ->assertSeeHtml('id="loan_amount_input"')
        ->assertSeeHtml('step="50000"');

    Livewire::actingAs($u1)
        ->test(FlightAcademy::class)
        ->assertSee('95% × Airport Upgrades')
        ->assertDontSee('85% × Airport Upgrades')
        ->call('selectChapter', 'airports-ils')
        ->assertSee('۹۵٪ کل سرمایه‌گذاری ارتقا')
        ->assertDontSee('۸۵٪ کل سرمایه‌گذاری ارتقا');
});
