<?php

use App\Enums\FlightModeEnum;
use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\DiversionAirport;
use App\Models\User;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

test('all 136 audited real-world aircraft models, 20 global hubs, and 77 diversion airports seed cleanly', function () {
    expect(Airport::count())->toBe(20);
    expect(DiversionAirport::count())->toBe(77);
    expect(Airplane::count())->toBe(136);
    expect(Airport::where('iata_code', 'CAN')->value('default_airline_iata'))->toBe('CZ');
    expect(Airport::whereIn('iata_code', ['DEL', 'GRU', 'CAI', 'LAX', 'AMS', 'HKG'])->count())->toBe(6);
    expect(Airplane::where('slug', 'boeing-777-300er')->exists())->toBeTrue();
    expect(Airplane::whereIn('slug', ['airbus-a350-800', 'boeing-c-17'])->exists())->toBeFalse();
    expect(Airplane::where('slug', 'concorde')->value('is_used_market_only'))->toBeTrue();
    expect(Airplane::where('slug', 'concorde')->value('range_km'))->toBe(6230);
    expect(Airplane::where('slug', 'boeing-737-700')->value('range_km'))->toBe(5570);
    expect(Airplane::where('is_used_market_only', true)->count())->toBeGreaterThan(30);
});

test('match creates symmetric chess start for all players with real $50M economy and updates multiplayer ELO on finish', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create(['elo_rating' => 1000]);
    $u2 = User::factory()->create(['elo_rating' => 1000]);

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست لیگ شطرنج', MatchTypeEnum::PRIVATE, 4, 20);
    expect($match->matchAirports()->count())->toBe(20);

    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);

    // 100% symmetric real-world start: $50M cash + 1x B737-700 (pure PASSENGER, 0 belly cargo) + L1 airport (6 slots, 0% rev share)
    $startingCash = (int) config('game.starting_cash', 50_000_000);
    $starter1 = $a1->ownedAirplanes()->firstOrFail();
    expect($a1->balanceInt)->toBe($startingCash)
        ->and($a2->balanceInt)->toBe($startingCash)
        ->and($a1->ownedAirplanes()->count())->toBe(1)
        ->and($a2->ownedAirplanes()->count())->toBe(1)
        ->and($starter1->flight_mode)->toBe(FlightModeEnum::PASSENGER)
        ->and($starter1->cargo_capacity_kg)->toBe(0)
        ->and($a1->homeAirport->max_slots)->toBe(6)
        ->and($a1->homeAirport->pax_slots)->toBe(4)
        ->and($a1->homeAirport->cargo_slots)->toBe(2)
        ->and((float) $a1->homeAirport->default_revenue_share_pct)->toBe(0.0);

    $match = $lifecycle->startMatch($match);
    expect($match->status)->toBe(MatchStatusEnum::ACTIVE)
        ->and($match->demandPools()->count())->toBe(20 * 19);

    // Give airline 1 extra cash so it wins Net Worth cleanly
    $a1->deposit(2_000_000);
    $finished = $lifecycle->finishMatch($match);

    expect($finished->status)->toBe(MatchStatusEnum::FINISHED)
        ->and($finished->winner_airline_id)->toBe($a1->id)
        ->and($u1->fresh()->elo_rating)->toBeGreaterThan(1000)
        ->and($u2->fresh()->elo_rating)->toBeLessThan(1000)
        ->and($u1->fresh()->matches_won)->toBe(1);
});
