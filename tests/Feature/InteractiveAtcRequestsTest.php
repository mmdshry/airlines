<?php

use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Events\AtcRequestCreated;
use App\Events\AtcRequestResolved;
use App\Models\Airport;
use App\Models\AtcTransmission;
use App\Models\Flight;
use App\Models\User;
use App\Services\AtcRequestService;
use App\Services\ContractNegotiationService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\TrajectoryBuilderService;
use App\Services\TrajectoryEvaluator;
use App\Services\WeatherAndWindService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

function shiftFlightToAirborneProgress(Flight $flight, float $targetProgress): Flight
{
    $flight->refresh();
    $traj = $flight->trajectory_json;
    $airborneMs = (int) ($traj['airborne_ms'] ?? $flight->airborne_at->getTimestampMs());
    $touchdownMs = (int) ($traj['touchdown_ms'] ?? $flight->touchdown_at->getTimestampMs());
    $nowMs = (int) now()->getTimestampMs();
    $desiredMs = (int) round($airborneMs + (($touchdownMs - $airborneMs) * $targetProgress));
    $shiftBackSec = (int) round(($desiredMs - $nowMs) / 1000.0);

    if ($shiftBackSec === 0) {
        return $flight;
    }

    $shifted = app(TrajectoryBuilderService::class)->shiftTrajectoryForPause($flight, -$shiftBackSec);
    $tz = config('app.timezone');
    $flight->update([
        'status' => FlightStatusEnum::FLYING,
        'trajectory_json' => $shifted,
        'taxi_out_at' => Carbon::createFromTimestampMs((int) $shifted['taxi_out_at_ms'], $tz),
        'departed_at' => Carbon::createFromTimestampMs((int) $shifted['departed_at_ms'], $tz),
        'airborne_at' => Carbon::createFromTimestampMs((int) $shifted['airborne_ms'], $tz),
        'touchdown_at' => Carbon::createFromTimestampMs((int) $shifted['touchdown_ms'], $tz),
        'arrived_gate_at' => Carbon::createFromTimestampMs((int) $shifted['arrived_gate_ms'], $tz),
        'landed_at' => Carbon::createFromTimestampMs((int) $shifted['end_ms'], $tz),
    ]);

    return $flight->fresh();
}

function createAtcInteractionMatch(int $advanceGameMinutes = 35): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    $u1 = User::factory()->create(['name' => 'خلبان تهران']);
    $u2 = User::factory()->create(['name' => 'برج دبی']);
    $u3 = User::factory()->create(['name' => 'برج فرانکفورت']);

    $match = $lifecycle->createMatch($u1, 'آزمون تعامل دوطرفه ATC', MatchTypeEnum::PRIVATE, 4, 20);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aIka = $lifecycle->joinMatch($match, $u1, $ika->id, 'تهران ایر');
    $aDxb = $lifecycle->joinMatch($match, $u2, $dxb->id, 'دبی تاور');
    $aFra = $lifecycle->joinMatch($match, $u3, $fra->id, 'فرانکفورت تاور');
    $match = $lifecycle->startMatch($match);

    $c = $contracts->proposeContract($aIka->fresh(), $aDxb->homeAirport, 100_000, 14, 0.0);
    $c = $contracts->accept($aDxb->fresh(), $c);

    $plane = $aIka->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($aIka->fresh(), $c->fresh(), $plane, 190, 500, 1100, 0, 0);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();
    $tick->fastForwardMatch($match, $advanceGameMinutes); // Advance cleanly into airborne FLYING with full trajectory
    $flight->refresh();

    return [$match->fresh(), $aIka->fresh(), $aDxb->fresh(), $aFra->fresh(), $u1, $u2, $u3, $flight];
}

test('full lifecycle of Pilot to ATC requests across all 4 categories executes real flight physics and RVSM checks', function (): void {
    [$match, $aIka, $aDxb, $aFra, $u1, $u2, $u3, $flight] = createAtcInteractionMatch(35);
    $atcSvc = app(AtcRequestService::class);
    $weather = app(WeatherAndWindService::class);
    $tick = app(GameTickEngine::class);

    expect($flight->status)->toBe(FlightStatusEnum::FLYING);
    $plane = $flight->airlineAirplane->airplane;
    $maxAlt = min(60000, (int) ($plane->cruise_altitude_ft ?: 41000));
    $origAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: 34000);
    $origBurn = (float) $flight->fuel_burn_rate_kg_per_km;

    // Category 2a: STEP_CLIMB_FL (En-route Center -> resolves swiftly offline & updates cleared_cruise_alt_ft + fuel burn!)
    $targetAlt = ($origAlt + 2000) <= $maxAlt ? ($origAlt + 2000) : ($origAlt - 2000);
    $stepReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => $targetAlt]);
    expect($stepReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and((int) $flight->fresh()->cleared_cruise_alt_ft)->toBe($targetAlt);
    if ($targetAlt > $origAlt) {
        expect((float) $flight->fresh()->fuel_burn_rate_kg_per_km)->toBeLessThanOrEqual($origBurn);
    }

    // RVSM 1000ft conflict check: clear step-climb cooldown & request a different altitude blocked on target and ±2000ft!
    $flight->fresh()->update(['atc_cooldowns_json' => null]);
    $rvsmTargetAlt = ($targetAlt - 2000) >= 20000 ? ($targetAlt - 2000) : ($targetAlt + 2000);
    $livePos = app(TrajectoryEvaluator::class)->evaluate($flight->fresh());
    $blockerPlane = $aFra->operatedAirplanes()->firstOrFail();
    foreach ([$rvsmTargetAlt - 2000, $rvsmTargetAlt, $rvsmTargetAlt + 2000] as $idx => $blockAlt) {
        Flight::create([
            'game_match_id' => $match->id,
            'airline_id' => $aFra->id,
            'airline_airplane_id' => $blockerPlane->id,
            'origin_match_airport_id' => $aFra->homeAirport->id,
            'destination_match_airport_id' => $aDxb->homeAirport->id,
            'flight_number' => 'RVSM'.$idx,
            'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
            'flight_mode' => FlightModeEnum::PASSENGER,
            'distance_km' => 1200,
            'duration_game_minutes' => 100,
            'waypoints_json' => [[$livePos['lng'], $livePos['lat']], [$livePos['lng'] + 0.05, $livePos['lat']]],
            'assigned_cruise_alt_ft' => $blockAlt,
            'cleared_cruise_alt_ft' => $blockAlt,
            'status' => FlightStatusEnum::FLYING,
            'departed_at' => now()->subSeconds(50),
            'landed_at' => now()->addSeconds(50),
        ]);
    }
    $rvsmDenied = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::STEP_CLIMB_FL, ['target_alt_ft' => $rvsmTargetAlt]);
    expect($rvsmDenied->status)->toBe(AtcRequestStatusEnum::DENIED);

    // Category 2b: DIRECT_TO on a detoured multi-waypoint route (rebuilds trajectory smoothly, preserves flown_history_json, increments route_version!)
    $doglegLng = (($livePos['lng'] + (float) $aDxb->homeAirport->airport->longitude) / 2) + 2.2;
    $doglegLat = (($livePos['lat'] + (float) $aDxb->homeAirport->airport->latitude) / 2) + 1.4;
    $flight->fresh()->update([
        'waypoints_json' => [
            [(float) $aIka->homeAirport->airport->longitude, (float) $aIka->homeAirport->airport->latitude],
            [round($doglegLng, 4), round($doglegLat, 4)],
            [(float) $aDxb->homeAirport->airport->longitude, (float) $aDxb->homeAirport->airport->latitude],
        ],
        'detour_distance_km' => 140,
    ]);
    $verBefore = (int) $flight->fresh()->route_version;
    $dctReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::DIRECT_TO);
    expect($dctReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and((int) $flight->fresh()->route_version)->toBeGreaterThan($verBefore)
        ->and($flight->fresh()->flown_history_json)->not->toBeEmpty();

    // Category 2c: SPEED_CHANGE (ECON reduces burn rate, HIGH_SPEED raises burn rate; cooldown cleared between transitions)
    $econReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'econ']);
    expect($econReq->status)->toBe(AtcRequestStatusEnum::APPROVED);
    $econBurn = (float) $flight->fresh()->fuel_burn_rate_kg_per_km;

    $flight->fresh()->update(['atc_cooldowns_json' => null]);
    $fastReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::SPEED_CHANGE, ['speed_mode' => 'high_speed']);
    expect($fastReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and((float) $flight->fresh()->fuel_burn_rate_kg_per_km)->toBeGreaterThan($econBurn);

    // Category 3a: WEATHER_DEVIATION around an active storm cell positioned strictly ahead of aircraft
    $wxState = $weather->ensureAndTickWeather($match);
    $liveAfterDct = app(TrajectoryEvaluator::class)->evaluate($flight->fresh());
    $midLat = ($liveAfterDct['lat'] + (float) $aDxb->homeAirport->airport->latitude) / 2;
    $midLng = ($liveAfterDct['lng'] + (float) $aDxb->homeAirport->airport->longitude) / 2;
    $storm = [
        'id' => 'storm_dev_1',
        'name_fa' => 'سلول تندری تست',
        'lat' => $midLat,
        'lng' => $midLng,
        'radius_km' => 110,
        'severity' => 'severe',
        'expires_at' => now()->addMinutes(30)->toIso8601String(),
    ];
    $wxState->update(['enroute_storms_json' => [$storm]]);
    $wxReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::WEATHER_DEVIATION, ['storm' => $storm]);
    expect($wxReq->status)->toBe(AtcRequestStatusEnum::APPROVED);

    // Advance flight cleanly into second half (~60% airborne) for PRIORITY_APPROACH & HOLDING
    $flight = shiftFlightToAirborneProgress($flight->fresh(), 0.60);
    expect($flight->status)->toBe(FlightStatusEnum::FLYING);

    // Category 1 & 3b: Human Tower (aDxb owns DXB!) receives PRIORITY_APPROACH -> Hold -> HOLDING_RELEASE -> Approve!
    $prioReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::PRIORITY_APPROACH);
    expect($prioReq->status)->toBe(AtcRequestStatusEnum::PENDING)
        ->and($prioReq->responder_type)->toBe('player_tower')
        ->and($prioReq->responder_airline_id)->toBe($aDxb->id);

    // Tower puts flight into HOLDING racetrack!
    $heldRes = $atcSvc->respondToRequest($prioReq, 'hold', ['reason_fa' => 'ترافیک باند — ورود به مدار انتظار'], $aDxb, 'player_tower');
    expect($heldRes->status)->toBe(AtcRequestStatusEnum::HOLDING)
        ->and($flight->fresh()->status)->toBe(FlightStatusEnum::HOLDING)
        ->and($flight->fresh()->holding_until)->not->toBeNull();

    // Pilot requests HOLDING_RELEASE -> Tower approves -> flight resumes FLYING!
    $relReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::HOLDING_RELEASE);
    expect($relReq->status)->toBe(AtcRequestStatusEnum::PENDING);
    $relRes = $atcSvc->respondToRequest($relReq, 'approve', [], $aDxb, 'player_tower');
    expect($relRes->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and($flight->fresh()->status)->toBe(FlightStatusEnum::FLYING)
        ->and($flight->fresh()->holding_until)->toBeNull();

    // Advance cleanly into final STAR approach window (>= 75% airborne) for LANDING_CLEARANCE!
    $flight = shiftFlightToAirborneProgress($flight->fresh(), 0.78);

    // Category 1 (Ground/Runway): LANDING_CLEARANCE -> Human Tower approves!
    $landReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::LANDING_CLEARANCE);
    expect($landReq->status)->toBe(AtcRequestStatusEnum::PENDING);
    $landRes = $atcSvc->respondToRequest($landReq, 'approve', [], $aDxb, 'player_tower');
    expect($landRes->status)->toBe(AtcRequestStatusEnum::APPROVED);

    // Category 4: PAN_PAN_DIVERSION to neutral hub resolves cleanly
    $neutralHub = $match->matchAirports()->whereNull('owner_airline_id')->firstOrFail();
    $panReq = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::PAN_PAN_DIVERSION, [
        'target_type' => 'hub',
        'target_id' => $neutralHub->id,
        'target_match_airport_id' => $neutralHub->id,
    ]);
    expect($panReq->status)->toBe(AtcRequestStatusEnum::APPROVED)
        ->and($flight->fresh()->status)->toBe(FlightStatusEnum::DIVERTING);
});

test('human Tower Approve/Hold/Deny via HTTP endpoints enforces authorization, emits broadcast events, and links bilingual AtcTransmissions', function (): void {
    Event::fake([AtcRequestCreated::class, AtcRequestResolved::class]);

    [$match, $aIka, $aDxb, $aFra, $u1, $u2, $u3, $flight] = createAtcInteractionMatch(35);
    $flight = shiftFlightToAirborneProgress($flight, 0.78);

    // 1. Unauthorized player (u2) CANNOT submit ATC request for u1's flight (403)
    $this->actingAs($u2)
        ->postJson(route('match.radar.atc-request', [$match, $flight]), [
            'request_type' => AtcRequestTypeEnum::PRIORITY_APPROACH->value,
        ])
        ->assertForbidden();

    // 2. Owner (u1) submits PRIORITY_APPROACH via HTTP -> routed to u2's Tower Queue as PENDING!
    $res = $this->actingAs($u1)
        ->postJson(route('match.radar.atc-request', [$match, $flight]), [
            'request_type' => AtcRequestTypeEnum::PRIORITY_APPROACH->value,
            'payload' => ['reason_fa' => 'تأخیر در برنامه'],
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('atc_request.status', 'pending')
        ->assertJsonPath('atc_request.responder_type', 'player_tower');

    $reqId = (int) $res->json('atc_request.id');
    Event::assertDispatched(AtcRequestCreated::class, fn ($e) => $e->requestId === $reqId);

    // 3. Non-Tower owner (u3 / FRA) CANNOT respond to DXB Tower request (422)!
    $this->actingAs($u3)
        ->postJson(route('match.radar.atc-respond', [$match, $reqId]), [
            'decision' => 'approve',
        ])
        ->assertStatus(422);

    // 4. DXB Tower owner (u2) approves via HTTP -> AtcRequestResolved dispatched + bilingual radio logs linked!
    $this->actingAs($u2)
        ->postJson(route('match.radar.atc-respond', [$match, $reqId]), [
            'decision' => 'approve',
            'reason' => 'باند آزاد است — اولویت فرود تأیید شد',
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('atc_request.status', 'approved');

    Event::assertDispatched(AtcRequestResolved::class, fn ($e) => $e->requestId === $reqId);

    // Verify bilingual AtcTransmission linkage (pilot call + Tower response both carry atc_request_id!)
    $linkedTransmissions = AtcTransmission::where('atc_request_id', $reqId)->get();
    expect($linkedTransmissions->count())->toBeGreaterThanOrEqual(2);
    expect($linkedTransmissions->pluck('message_en')->every(fn ($m) => ! empty($m)))->toBeTrue();
    expect($linkedTransmissions->pluck('message_fa')->every(fn ($m) => ! empty($m)))->toBeTrue();

    // 5. Tower Deny via HTTP works cleanly on another request
    $goAroundRes = $this->actingAs($u1)
        ->postJson(route('match.radar.atc-request', [$match, $flight]), [
            'request_type' => AtcRequestTypeEnum::LANDING_CLEARANCE->value,
        ])
        ->assertOk();
    $req2Id = (int) $goAroundRes->json('atc_request.id');

    $this->actingAs($u2)
        ->postJson(route('match.radar.atc-respond', [$match, $req2Id]), [
            'decision' => 'deny',
            'reason' => 'اشغال موقت باند',
        ])
        ->assertOk()
        ->assertJsonPath('atc_request.status', 'denied');
});

test('expired human-Tower ATC request auto-resolves safely via offline AI fallback after timeout', function (): void {
    [$match, $aIka, $aDxb, $aFra, $u1, $u2, $u3, $flight] = createAtcInteractionMatch(35);
    $flight = shiftFlightToAirborneProgress($flight, 0.60);
    $atcSvc = app(AtcRequestService::class);

    // Pilot sends PRIORITY_APPROACH to human-owned DXB Tower -> stays PENDING with 20s timeout
    $req = $atcSvc->createRequest($flight->fresh(), AtcRequestTypeEnum::PRIORITY_APPROACH);
    expect($req->status)->toBe(AtcRequestStatusEnum::PENDING)
        ->and($req->responder_type)->toBe('player_tower')
        ->and($req->expires_at->isFuture())->toBeTrue();

    // Simulate human player ignoring Tower Queue past expires_at!
    $req->update(['expires_at' => now()->subSeconds(5)]);

    $atcSvc->processPendingAndAutoPilotRequests($match);

    $resolved = $req->fresh();
    expect($resolved->isPending())->toBeFalse()
        ->and($resolved->responder_type)->toBe('ai_fallback')
        ->and($resolved->responded_at)->not->toBeNull()
        ->and($resolved->status)->toBeIn([
            AtcRequestStatusEnum::AUTO_RESOLVED,
            AtcRequestStatusEnum::HOLDING,
            AtcRequestStatusEnum::DENIED,
        ])
        ->and($resolved->response_json['auto_fallback'] ?? false)->toBeTrue();

    // Verify fallback Tower reply was logged on radio!
    expect(AtcTransmission::where('atc_request_id', $resolved->id)->count())->toBeGreaterThanOrEqual(2);
});
