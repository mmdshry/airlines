<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Match\MatchDashboard;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\User;
use App\Services\Ai\MatchAiContext;
use App\Services\AirspaceRoutingService;
use App\Services\ContractNegotiationService;
use App\Services\EmergencyDiversionService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\TcasAndFuelSafetyService;
use App\Services\TrajectoryBuilderService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

function bootRegressionMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);

    $u1 = User::factory()->create(['name' => 'تست دبی']);
    $u2 = User::factory()->create(['name' => 'تست تهران']);
    $u3 = User::factory()->create(['name' => 'تست فرانکفورت']);

    $match = $lifecycle->createMatch($u1, 'تست رگرسیون پروداکشن', MatchTypeEnum::PRIVATE, 4, 14);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aDxb = $lifecycle->joinMatch($match, $u1, $dxb->id, 'دبی ایر');
    $aIka = $lifecycle->joinMatch($match, $u2, $ika->id, 'تهران ایر');
    $aFra = $lifecycle->joinMatch($match, $u3, $fra->id, 'آلمان ایر');
    $match = $lifecycle->startMatch($match);

    $c = $contracts->proposeContract($aDxb->fresh(), $aIka->homeAirport, 80_000, 14, 0.0, false, true, 60, null, true, true);
    $c = $contracts->accept($aIka->fresh(), $c);

    $plane = $aDxb->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($aDxb->fresh(), $c->fresh(), $plane, 240, 580, 1200, 0, 0);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();

    return [$match->fresh(), $aDxb->fresh(), $aIka->fresh(), $aFra->fresh(), $u1, $flight];
}

test('Bug #1: MatchDashboard Livewire snapshot stays tiny without initialSnapshot and compact radar poll shrinks payload', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $flight] = bootRegressionMatch();
    $this->actingAs($u1);

    $component = Livewire::test(MatchDashboard::class, ['match' => $match]);
    $snapshotData = $component->snapshot['data'] ?? [];
    $serializedBytes = strlen(json_encode($component->snapshot, JSON_UNESCAPED_UNICODE));

    expect(array_key_exists('initialSnapshot', $snapshotData))->toBeFalse()
        ->and($serializedBytes)->toBeLessThan(15_000);

    // Triggering simulation step via Livewire must never re-bloat snapshot
    $component->call('triggerSimulationStep')
        ->assertHasNoErrors();
    $afterBytes = strlen(json_encode($component->snapshot, JSON_UNESCAPED_UNICODE));
    expect($afterBytes)->toBeLessThan(15_000);

    // Full snapshot (default, backward compatible) includes static runways, 77 diversion airports & full trajectory
    $fullResp = $this->getJson(route('match.radar.snapshot', $match));
    $fullResp->assertOk();
    $fullJson = $fullResp->getContent();
    $fullData = $fullResp->json();

    expect($fullData['diversion_airports'])->toHaveCount(77)
        ->and($fullData['airports'][0])->toHaveKey('runway')
        ->and($fullData['flights'])->not->toBeEmpty()
        ->and($fullData['flights'][0]['trajectory'])->toBeArray();

    // Build delta rv param (id:route_version:end_ms) from full response
    $rvParts = [];
    foreach ($fullData['flights'] as $fl) {
        $endMs = (int) ($fl['trajectory']['end_ms'] ?? $fl['landed_at_ms'] ?? 0);
        $rvParts[] = "{$fl['id']}:{$fl['route_version']}:{$endMs}";
    }

    $compactResp = $this->getJson(route('match.radar.snapshot', $match).'?compact=1&rv='.implode(',', $rvParts));
    $compactResp->assertOk();
    $compactJson = $compactResp->getContent();
    $compactData = $compactResp->json();

    expect($compactData['compact'] ?? false)->toBeTrue()
        ->and(array_key_exists('diversion_airports', $compactData))->toBeFalse()
        ->and(array_key_exists('runway', $compactData['airports'][0]))->toBeFalse()
        ->and($compactData['flights'][0]['trajectory_unchanged'] ?? false)->toBeTrue()
        ->and(array_key_exists('trajectory', $compactData['flights'][0]))->toBeFalse()
        ->and(strlen($compactJson))->toBeLessThan((int) round(strlen($fullJson) * 0.35));
});

test('Bug #2: low-fuel FLYING flight on ground phase (FLARE_ROLLOUT / TAXI_IN) never throws RuntimeException during tick', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $flight] = bootRegressionMatch();
    $traj = $flight->trajectory_json;
    expect($traj)->toBeArray();

    // Find the FLARE_ROLLOUT or TAXI_IN segment and shift trajectory so "now" sits right inside it while DB status is still FLYING
    $groundSeg = collect($traj['segments'])->first(fn (array $s) => in_array($s['phase'] ?? '', ['FLARE_ROLLOUT', 'TAXI_IN'], true));
    expect($groundSeg)->not->toBeNull();

    $segMidMs = (int) round(((int) $groundSeg['start_ms'] + (int) $groundSeg['end_ms']) / 2);
    $shiftSec = (int) round((now()->getTimestampMs() - $segMidMs) / 1000);
    $shiftedTraj = app(TrajectoryBuilderService::class)->shiftTrajectoryForPause($flight, $shiftSec);

    $flight->update([
        'status' => FlightStatusEnum::FLYING,
        'fuel_loaded_kg' => 12_000,
        'fuel_extra_burned_kg' => 0,
        'trajectory_json' => $shiftedTraj,
        'landed_at' => now()->addSeconds(30),
    ]);
    // Set fuel_extra_burned_kg so remaining fuel is ~500 kg (~4% => is_mayday=true, yet enough to reach nearby hub!)
    $safety = app(TcasAndFuelSafetyService::class);
    $probe = $safety->computeLiveFuelState($flight->fresh());
    $flight->update([
        'fuel_extra_burned_kg' => max(0, $probe['loaded_kg'] - $probe['burned_kg'] - 500),
    ]);

    $emergencies = app(EmergencyDiversionService::class);

    // Neither direct proactive trigger nor full match evaluation may throw RuntimeException!
    $res = $emergencies->triggerFuelEmergencyIfNeeded($flight->fresh());
    expect($res)->toBeNull();

    $emergencies->evaluateAndTriggerMidFlightEmergencies($match->fresh(), 1.0);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING);
});

test('Bug #3: MatchAiContext::recordAirportRefresh mutates cached airport maps cleanly without PHP 8.5 readonly fatal', function (): void {
    [$match, $aDxb] = bootRegressionMatch();

    $ctx = MatchAiContext::build($match->fresh(), now());
    $home = $aDxb->homeAirport->fresh()->load('airport');
    $iata = strtoupper((string) $home->airport->iata_code);
    $newLevel = $home->runway_level + 1;
    $home->update(['runway_level' => $newLevel]);

    $ctx->recordAirportRefresh($home->fresh());

    expect($ctx->homeAirportByAirlineId[$aDxb->id]->runway_level)->toBe($newLevel)
        ->and($ctx->airportsByIata[$iata]->runway_level)->toBe($newLevel);
});

test('Bug #4: emergency landing at own home hub settles to IDLE (or Check A if damaged) instead of DIVERTED_GROUNDED', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $flight] = bootRegressionMatch();
    $emergencies = app(EmergencyDiversionService::class);
    $aircraft = $flight->airlineAirplane;

    // Sub-case A: Healthy landing at own home hub -> directly IDLE (never DIVERTED_GROUNDED!)
    $aircraft->update(['condition' => 88.0]);
    $flight->update([
        'status' => FlightStatusEnum::DIVERTING,
        'emergency_type' => EmergencyTypeEnum::MAYDAY_FUEL,
        'emergency_severity' => 'critical',
        'diverted_from_match_airport_id' => $aIka->homeAirport->id,
        'diverted_to_match_airport_id' => $aDxb->homeAirport->id,
        'diverted_to_diversion_airport_id' => null,
        'landed_at' => now()->subSeconds(5),
    ]);

    $emergencies->completeEmergencyLanding($flight->fresh());
    $aircraft->refresh();

    expect($aircraft->status)->toBe(AirlineAirplaneStatusEnum::IDLE)
        ->and($aircraft->current_match_airport_id)->toBe($aDxb->homeAirport->id)
        ->and($aircraft->current_diversion_airport_id)->toBeNull();

    // Sub-case B: Damaged landing (condition < 45%) at own home hub -> auto Check A MAINTENANCE
    $aircraft->update([
        'status' => AirlineAirplaneStatusEnum::FLYING,
        'condition' => 36.0,
    ]);
    $flight->refresh();
    $flight->update([
        'status' => FlightStatusEnum::DIVERTING,
        'is_revenue_settled' => false,
        'diverted_to_match_airport_id' => $aDxb->homeAirport->id,
        'diverted_to_diversion_airport_id' => null,
        'landed_at' => now()->subSeconds(5),
    ]);

    $emergencies->completeEmergencyLanding($flight->fresh());
    $aircraft->refresh();

    expect($aircraft->status)->toBe(AirlineAirplaneStatusEnum::MAINTENANCE)
        ->and($aircraft->current_match_airport_id)->toBe($aDxb->homeAirport->id);

    // Sub-case C: Landing at one of the 77 diversion airports STILL sets DIVERTED_GROUNDED
    $divAp = DiversionAirport::firstOrFail();
    $aircraft->update([
        'status' => AirlineAirplaneStatusEnum::FLYING,
        'condition' => 88.0,
    ]);
    $flight->refresh();
    $flight->update([
        'status' => FlightStatusEnum::DIVERTING,
        'is_revenue_settled' => false,
        'diverted_to_match_airport_id' => null,
        'diverted_to_diversion_airport_id' => $divAp->id,
        'landed_at' => now()->subSeconds(5),
    ]);

    $emergencies->completeEmergencyLanding($flight->fresh());
    $aircraft->refresh();

    expect($aircraft->status)->toBe(AirlineAirplaneStatusEnum::DIVERTED_GROUNDED)
        ->and($aircraft->current_diversion_airport_id)->toBe($divAp->id);
});

test('Bug #5: all 136 aircraft specs satisfy fuel-tank-to-range consistency and short flights with legal ICAO reserve never fire false MAYDAY', function (): void {
    $specs = json_decode((string) file_get_contents(database_path('data/aircraft_specs.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($specs)->toHaveCount(136);

    $violations = [];
    foreach ($specs as $spec) {
        $range = (float) ($spec['range_km'] ?? 0);
        $burn = (float) ($spec['fuel_burn_kg_per_km'] ?? 0);
        $maxFuel = (float) ($spec['max_fuel_kg'] ?? 0);
        $ratio = ($range * $burn) > 0 ? $maxFuel / ($range * $burn) : 0.0;
        if ($ratio < 1.15) {
            $violations[] = sprintf('%s (ratio=%.3f, range=%d, burn=%.2f, maxFuel=%d)', $spec['slug'], $ratio, $range, $burn, $maxFuel);
        }
    }
    expect($violations)->toBeEmpty('Aircraft with max_fuel_kg < 1.15 * range * burn: '.implode(', ', $violations));

    // DC-3 flying 1,200 km fits cleanly in its fuel tank with full ICAO reserves!
    $dc3 = Airplane::where('slug', 'douglas-dc-3')->firstOrFail();
    $safety = app(TcasAndFuelSafetyService::class);
    $dc3Plan = $safety->calculateIcaoFuelPlan(1200, $dc3, 0.0, 0);
    expect($dc3Plan['total_required_kg'])->toBeLessThanOrEqual($dc3Plan['max_fuel_kg']);

    // Short jet flight on approach carrying FULL legal 30-min ICAO holding reserve must NOT trigger false MAYDAY_FUEL!
    [$match, $aDxb, $aIka, $aFra, $u1, $flight] = bootRegressionMatch();
    app(GameTickEngine::class)->fastForwardMatch($match, 20);
    $flight->refresh();
    $plane = $flight->airlineAirplane->airplane;

    // Set remaining fuel right above (fuel_needed_to_dest + final_reserve + 150 kg margin)
    $baseline = $safety->computeLiveFuelState($flight);
    $targetRemaining = $baseline['fuel_needed_to_dest_kg'] + $baseline['final_reserve_kg'] + 180;
    $loadedNeeded = max($targetRemaining + $baseline['burned_kg'], $baseline['final_reserve_kg'] * 3);
    $flight->update([
        'status' => FlightStatusEnum::FLYING,
        'fuel_loaded_kg' => $loadedNeeded,
        'fuel_extra_burned_kg' => max(0, $loadedNeeded - $targetRemaining - ($baseline['burned_kg'] - (int) $flight->fuel_extra_burned_kg)),
    ]);

    $checked = $safety->computeLiveFuelState($flight->fresh());
    expect($checked['remaining_kg'])->toBeGreaterThanOrEqual($checked['fuel_needed_to_dest_kg'] + $checked['final_reserve_kg'])
        ->and($checked['is_mayday'])->toBeFalse();

    // Pre-flight route planner must mark within_range = false when fuel tank cannot carry ICAO fuel for distance
    $routing = app(AirspaceRoutingService::class);
    $jfk = Airport::where('iata_code', 'JFK')->firstOrFail();
    $syd = Airport::where('iata_code', 'SYD')->firstOrFail();
    $dc3PlanLong = $routing->planRoute($match, $aDxb, $jfk, $syd, $dc3);
    expect($dc3PlanLong['within_range'])->toBeFalse();
});
