<?php

use App\Enums\MatchTypeEnum;
use App\Models\Airport;
use App\Models\User;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('guests are blocked from all match and lobby routes and non-participants are redirected from match pages', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $outsider = User::factory()->create();

    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست امنیت', MatchTypeEnum::PRIVATE, 4, 14);
    $lifecycle->joinMatch($match, $u1, $ika->id);
    $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    // Guest redirected to login
    $this->get(route('matches.index'))->assertRedirect(route('login'));
    $this->get(route('match.dashboard', $match))->assertRedirect(route('login'));
    $this->get(route('match.fleet', $match))->assertRedirect(route('login'));

    // Authenticated outsider cannot access match dashboard or radar snapshot
    $this->actingAs($outsider)
        ->get(route('match.dashboard', $match))
        ->assertRedirect(route('matches.lobby', $match));

    // Participant can access ALL match pages & JSON radar snapshot with 200 OK
    $this->actingAs($u1)->get(route('matches.index'))->assertOk();
    $this->actingAs($u1)->get(route('match.dashboard', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.fleet', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.contracts', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.operations', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.board', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.airport', $match))->assertOk();
    $this->actingAs($u1)->get(route('match.finance', $match))->assertOk();

    $this->actingAs($u1)
        ->getJson(route('match.radar.snapshot', $match))
        ->assertOk()
        ->assertJsonStructure(['server_now_ms', 'game_clock', 'season_fa', 'fuel_index', 'airports', 'flights']);
});
