<?php

use App\Enums\FlightStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('game tick runs full takeoff->landing settlement idempotently without infinite money bug and fixes Carbon 3 delay math', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);
    $geo = app(GeoCalculator::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'تست چرخه پرواز', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $dxbAp = $match->matchAirports()->where('airport_id', $dxb->id)->firstOrFail();
    $c = $contracts->proposeContract($a1, $dxbAp, 100_000, 15, 10.0);
    $c = $contracts->accept($a2, $c);

    $p1 = $a1->operatedAirplanes()->with('airplane')->firstOrFail();
    $p2 = $a2->operatedAirplanes()->with('airplane')->firstOrFail();
    $ref = $geo->referencePrices($geo->distanceKm($ika, $dxb));

    // Security IDOR check: A1 CANNOT schedule using A2's aircraft!
    expect(fn () => $ops->createRecurringSchedule($a1, $c, $p2, $ref['economy'], $ref['business'], $ref['vip'], $ref['general_cargo'], $ref['express_cargo']))
        ->toThrow(RuntimeException::class);

    $schedule = $ops->createRecurringSchedule($a1, $c, $p1, $ref['economy'], $ref['business'], $ref['vip'], $ref['general_cargo'], $ref['express_cargo']);
    $schedule->update(['next_departure_at' => now()->subSeconds(5)]);

    // Tick 1: spawn boarding flight and allocate pax/cargo
    $tick->tickMatch($match, 5);
    /** @var Flight $flight */
    $flight = $match->flights()->firstOrFail();
    expect($flight->status)->toBe(FlightStatusEnum::BOARDING)
        ->and($flight->totalPassengers())->toBeGreaterThan(0);

    // Carbon 3 positive delay math check: landed_at MUST stay strictly AFTER departed_at!
    $delayed = $ops->delayFlight($a1, $flight, 30, 'تست تأخیر');
    expect($delayed->landed_at->gt($delayed->departed_at))->toBeTrue();

    // Advance flight to takeoff
    $delayed->update(['departed_at' => now()->subSeconds(5), 'landed_at' => now()->addSeconds(60)]);
    $tick->tickMatch($match, 5);
    expect($delayed->fresh()->status)->toBe(FlightStatusEnum::FLYING)
        ->and($delayed->fresh()->fuel_cost)->toBeGreaterThan(0);

    // Advance flight to landing -> settles revenue + pays A2 real MTOW landing & terminal fees (ZERO revenue share!) ONCE!
    $a2BeforeLanding = $a2->fresh()->balanceInt;
    $delayed->update(['landed_at' => now()->subSeconds(5)]);
    $tick->tickMatch($match, 5);

    $settled = $delayed->fresh();
    expect($settled->status)->toBe(FlightStatusEnum::LANDED)
        ->and($settled->is_revenue_settled)->toBeTrue()
        ->and($settled->landing_fee_cost)->toBeGreaterThan(0)
        ->and($settled->pax_terminal_fee_cost)->toBeGreaterThan(0)
        ->and($settled->overflight_nav_fee_cost)->toBeGreaterThan(0)
        ->and($settled->catering_handling_cost)->toBeGreaterThan(0)
        ->and($settled->gate_parking_fee_cost)->toBeGreaterThan(0)
        ->and($settled->crew_cost)->toBeGreaterThan(0)
        ->and($settled->service_fee_cost)->toBe(0)
        ->and($a2->fresh()->balanceInt)->toBeGreaterThan($a2BeforeLanding)
        ->and($p1->fresh()->condition)->toBeLessThan(100.0)
        ->and($p1->fresh()->total_flight_cycles)->toBe(1);

    // Idempotency: running another tick MUST NOT double-pay the landed flight!
    $a1BalanceAfterLanding = $a1->fresh()->balanceInt;
    $schedule->update(['is_active' => false]);
    $tick->tickMatch($match, 5);
    expect($a1->fresh()->balanceInt)->toBe($a1BalanceAfterLanding);
});
