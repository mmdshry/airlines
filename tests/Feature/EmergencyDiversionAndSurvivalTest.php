<?php

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Enums\MatchTypeEnum;
use App\Events\FlightEmergencyDeclared;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\AtcRequest;
use App\Models\AtcTransmission;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\User;
use App\Services\AtcRequestService;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\EmergencyDiversionService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\MatchLifecycleService;
use App\Services\NotamService;
use App\Services\TcasAndFuelSafetyService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Database\Seeders\DiversionAirportSeeder;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
    $this->seed(DiversionAirportSeeder::class);
});

function createEmergencyMatch(): array
{
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $ops = app(FlightOperationsService::class);
    $tick = app(GameTickEngine::class);

    $u1 = User::factory()->create(['name' => 'ایرلاین دبی']);
    $u2 = User::factory()->create(['name' => 'ایرلاین ایران']);
    $u3 = User::factory()->create(['name' => 'ایرلاین آلمان']);

    $match = $lifecycle->createMatch($u1, 'آزمون فرود اضطراری', MatchTypeEnum::PRIVATE, 4, 20);
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $aDxb = $lifecycle->joinMatch($match, $u1, $dxb->id, 'دبی ایر');
    $aIka = $lifecycle->joinMatch($match, $u2, $ika->id, 'تهران ایر');
    $aFra = $lifecycle->joinMatch($match, $u3, $fra->id, 'آلمان ایر');
    $match = $lifecycle->startMatch($match);

    $c = $contracts->proposeContract($aDxb->fresh(), $aFra->homeAirport, 100_000, 14, 0.0, false, true, 60, null, true, true);
    $c = $contracts->accept($aFra->fresh(), $c);

    $plane = $aDxb->operatedAirplanes()->firstOrFail();
    $sched = $ops->createRecurringSchedule($aDxb->fresh(), $c->fresh(), $plane, 280, 680, 1500, 0, 0);
    $sched->update(['next_departure_at' => now()->subSeconds(5)]);
    $ops->spawnScheduledFlights($match);

    $flight = Flight::where('flight_schedule_id', $sched->id)->firstOrFail();
    $tick->fastForwardMatch($match, 60); // Cruise mid-way over Iran/Turkey corridor!
    $flight->refresh();

    return [$match->fresh(), $aDxb->fresh(), $aIka->fresh(), $aFra->fresh(), $u1, $u2, $u3, $flight];
}

test('77 real diversion airports and 20 hubs (97 total) are scanned and ranked by fuel, meter runway, hydraulic factor, ILS, METAR, and NOTAM', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $u2, $u3, $flight] = createEmergencyMatch();
    $emergencies = app(EmergencyDiversionService::class);

    expect(DiversionAirport::count())->toBe(77);

    // limit = 0 returns ALL 97 candidates (20 hubs + 77 real diversion airports)!
    $allCandidates = $emergencies->findRankedAlternateAirports($flight, null, EmergencyTypeEnum::ENGINE_FAILURE, [], 0);
    expect($allCandidates)->toHaveCount(97);

    $hubCount = collect($allCandidates)->where('type', 'hub')->count();
    $divCount = collect($allCandidates)->where('type', 'diversion')->count();
    expect($hubCount)->toBe(20)
        ->and($divCount)->toBe(77);

    // Top option is ranked highest with complete suitability metadata
    $top = $allCandidates[0];
    expect($top)->toHaveKeys([
        'type', 'id', 'iata', 'distance_km', 'eta_game_minutes',
        'fuel_needed_kg', 'fuel_remaining_at_dest_kg', 'is_fuel_reachable',
        'runway_length_m', 'required_runway_m', 'is_runway_suitable',
        'ils_category', 'is_ils_suitable', 'metar', 'score', 'suitability_label_fa',
    ])->and($top['score'])->toBeGreaterThanOrEqual($allCandidates[1]['score']);

    // Hydraulic fault requires 1.30x longer landing runway than normal engine/medical emergency!
    $normalMap = collect($allCandidates)->keyBy(fn ($c) => $c['type'].':'.$c['id']);
    $hydCandidates = $emergencies->findRankedAlternateAirports($flight, null, EmergencyTypeEnum::HYDRAULIC_FAULT, [], 0);
    $hydMap = collect($hydCandidates)->keyBy(fn ($c) => $c['type'].':'.$c['id']);
    $sampleKey = $top['type'].':'.$top['id'];
    expect($hydMap[$sampleKey]['required_runway_m'])->toBeGreaterThan($normalMap[$sampleKey]['required_runway_m']);

    // HTTP GET /m/{match}/flights/{flight}/diversion-options returns ranked list cleanly
    $this->actingAs($u1)
        ->getJson(route('match.radar.diversion-options', [$match, $flight]).'?emergency_type=hydraulic_fault&limit=15')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(15, 'options');
});

test('proactive pre-crash fuel diversion triggers before 0kg and medical emergency is strictly PASSENGER-only', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $u2, $u3, $flight] = createEmergencyMatch();
    $safety = app(TcasAndFuelSafetyService::class);
    $emergencies = app(EmergencyDiversionService::class);
    $fleet = app(FleetManagementService::class);

    // 1. Put flight in severe low fuel (~6% left, still > 0 kg!) -> proactive fuel monitoring triggers MAYDAY + diversion BEFORE crash!
    $flight->update([
        'fuel_loaded_kg' => 12_000,
        'fuel_extra_burned_kg' => 10_200,
    ]);
    $safety->processFuelMonitoring($match);
    $flight->refresh();

    expect($flight->status)->not->toBe(FlightStatusEnum::CRASHED)
        ->and($flight->squawk_code)->toBe('7700')
        ->and($flight->emergency_type)->toBeIn([EmergencyTypeEnum::MAYDAY_FUEL, EmergencyTypeEnum::MINIMUM_FUEL]);

    // 2. MEDICAL_EMERGENCY is strictly PASSENGER-ONLY -> rejected on a CARGO flight!
    $cargoPlane = $fleet->buyNewOrClassicFromMarket($aDxb->fresh(), Airplane::where('slug', 'boeing-737-400sf')->firstOrFail());
    $cargoFlight = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aDxb->id,
        'airline_airplane_id' => $cargoPlane->id,
        'origin_match_airport_id' => $aDxb->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'flight_number' => 'CRG991',
        'flight_type' => FlightTypeEnum::SCHEDULED_CARGO,
        'flight_mode' => FlightModeEnum::CARGO,
        'distance_km' => 4800,
        'duration_game_minutes' => 360,
        'status' => FlightStatusEnum::FLYING,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(240),
    ]);

    $divAlt = DiversionAirport::where('iata_code', 'SYZ')->firstOrFail();
    expect(fn () => $emergencies->initiateEmergencyDiversion($cargoFlight, 'diversion', $divAlt->id, EmergencyTypeEnum::MEDICAL_EMERGENCY))
        ->toThrow(RuntimeException::class, 'مسافری');

    // 3. CABIN_DEPRESSURIZATION drops cleared_cruise_alt_ft to FL100 (10,000 ft) & ONBOARD_FIRE sets emergency_deadline_at!
    $depReq = $emergencies->initiateEmergencyDiversion($cargoFlight, 'diversion', $divAlt->id, EmergencyTypeEnum::CABIN_DEPRESSURIZATION);
    expect($cargoFlight->fresh()->cleared_cruise_alt_ft)->toBe(10000)
        ->and($depReq->status)->toBe(AtcRequestStatusEnum::APPROVED);
});

test('ICAO MAYDAY overrides political NOTAM and sanctions, volcanic_weather hard-denies, and deliberate human Tower MAYDAY denial penalizes -25 diplomacy/-15 rep and retargets 2nd alternate', function (): void {
    Event::fake([FlightEmergencyDeclared::class]);

    [$match, $aDxb, $aIka, $aFra, $u1, $u2, $u3, $flight] = createEmergencyMatch();
    $notams = app(NotamService::class);
    $diplomacy = app(DiplomacyService::class);
    $emergencies = app(EmergencyDiversionService::class);
    $atcSvc = app(AtcRequestService::class);

    // 1. Volcanic ash NOTAM on FRA -> physical hazard HARD-DENIES even MAYDAY!
    $notams->issueNotam($aFra->fresh(), 15, 'volcanic_weather', 'خاکستر آتشفشانی شدید');
    expect(fn () => $emergencies->initiateEmergencyDiversion($flight->fresh(), 'hub', $aFra->homeAirport->id, EmergencyTypeEnum::ONBOARD_FIRE))
        ->toThrow(RuntimeException::class, 'خطر فیزیکی');

    // 2. Political NOTAM (military_exercise) + Sanction on IKA -> ICAO MAYDAY OVERRIDES both!
    $diplomacy->imposeSanction($aIka->fresh(), $aDxb->fresh(), 'تحریم سیاسی');
    // Re-set flight status to FLYING in case overflight detour happened cleanly
    $flight->refresh();
    $notams->issueNotam($aIka->fresh(), 15, 'military_exercise', 'رزمایش هوایی');

    $ranked = $emergencies->findRankedAlternateAirports($flight->fresh(), null, EmergencyTypeEnum::ONBOARD_FIRE, [], 0);
    $ikaOption = collect($ranked)->first(fn ($c) => $c['type'] === 'hub' && $c['id'] === $aIka->homeAirport->id);
    expect($ikaOption['has_notam'])->toBeTrue()
        ->and($ikaOption['notam_is_physical_hazard'])->toBeFalse()
        ->and($ikaOption['is_sanctioned'])->toBeTrue()
        ->and($ikaOption['icao_mayday_override'])->toBeTrue();

    // Pilot declares MAYDAY (ONBOARD_FIRE) targeting human-owned IKA Tower!
    $maydayReq = $emergencies->initiateEmergencyDiversion($flight->fresh(), 'hub', $aIka->homeAirport->id, EmergencyTypeEnum::ONBOARD_FIRE, 'player_command');
    expect($maydayReq->status)->toBe(AtcRequestStatusEnum::PENDING)
        ->and($maydayReq->request_type)->toBe(AtcRequestTypeEnum::MAYDAY_DIVERSION)
        ->and($flight->fresh()->squawk_code)->toBe('7700')
        ->and($flight->fresh()->emergency_deadline_at)->not->toBeNull();

    Event::assertDispatched(FlightEmergencyDeclared::class);

    // 3. Human IKA Tower DELIBERATELY DENIES the MAYDAY -> -25 diplomacy & -15 reputation penalty AND pilot immediately retargets 2nd nearest suitable airport!
    $dipBefore = (float) $aIka->fresh()->diplomatic_score;
    $repBefore = (float) $aIka->fresh()->reputation;

    $atcSvc->respondToRequest($maydayReq, 'deny', ['reason_fa' => 'رد عمدی فرود اضطراری'], $aIka->fresh(), 'player_tower');

    $aIka->refresh();
    expect((float) $aIka->diplomatic_score)->toBe(max(0.0, round($dipBefore - 25.0, 2)))
        ->and((float) $aIka->reputation)->toBe(max(10.0, round($repBefore - 15.0, 2)));

    // Pilot immediately filed a 2nd emergency diversion request to a DIFFERENT airport (and non-human alternate approves -> DIVERTING!)
    $followUpReqs = AtcRequest::where('flight_id', $flight->id)
        ->where('id', '!=', $maydayReq->id)
        ->whereIn('request_type', [AtcRequestTypeEnum::MAYDAY_DIVERSION, AtcRequestTypeEnum::PAN_PAN_DIVERSION])
        ->get();

    expect($followUpReqs->count())->toBeGreaterThanOrEqual(1);
    $secondReq = $followUpReqs->first();
    expect($secondReq->target_match_airport_id)->not->toBe($aIka->homeAirport->id);
    expect($flight->fresh()->status)->toBe(FlightStatusEnum::DIVERTING);
});

test('safe emergency landing at DiversionAirport grounds aircraft physically with ZERO teleport and dispatchFerryFromDiversion flies it back cleanly', function (): void {
    [$match, $aDxb, $aIka, $aFra, $u1, $u2, $u3, $flight] = createEmergencyMatch();
    $emergencies = app(EmergencyDiversionService::class);
    $ops = app(FlightOperationsService::class);

    // Divert via HTTP POST /m/{match}/flights/{flight}/emergency-divert to Shiraz (SYZ — long 4200m runway DiversionAirport!)
    $syz = DiversionAirport::where('iata_code', 'SYZ')->firstOrFail();

    $this->actingAs($u1)
        ->postJson(route('match.radar.emergency-divert', [$match, $flight]), [
            'target_type' => 'diversion',
            'target_id' => $syz->id,
            'emergency_type' => EmergencyTypeEnum::ENGINE_FAILURE->value,
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('flight.status', FlightStatusEnum::DIVERTING->value)
        ->assertJsonPath('flight.squawk_code', '7700')
        ->assertJsonPath('flight.diverted_to_diversion_airport_id', $syz->id);

    $flight->refresh();
    expect($flight->flown_history_json)->not->toBeEmpty();

    // Complete emergency landing -> aircraft is saved and PHYSICALLY GROUNDED at SYZ (DIVERTED_GROUNDED, ZERO teleport!)
    $settled = $emergencies->completeEmergencyLanding($flight);
    $aircraft = $flight->airlineAirplane->fresh();

    expect($settled->status)->toBeIn([FlightStatusEnum::EMERGENCY_LANDED, FlightStatusEnum::INCIDENT])
        ->and($settled->is_revenue_settled)->toBeTrue()
        ->and($aircraft->status)->toBe(AirlineAirplaneStatusEnum::DIVERTED_GROUNDED)
        ->and($aircraft->current_diversion_airport_id)->toBe($syz->id)
        ->and($aircraft->isGroundedAtDiversion())->toBeTrue();

    // Dispatch recovery Ferry via HTTP POST /m/{match}/airplanes/{airplane}/ferry-from-diversion back to DXB!
    $ferryRes = $this->actingAs($u1)
        ->postJson(route('match.radar.ferry-from-diversion', [$match, $aircraft]), [
            'target_match_airport_id' => $aDxb->homeAirport->id,
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('flight.destination_match_airport_id', $aDxb->homeAirport->id);

    $ferryId = (int) $ferryRes->json('flight.id');
    $ferry = Flight::findOrFail($ferryId);
    expect($ferry->flight_type)->toBe(FlightTypeEnum::FERRY)
        ->and($aircraft->fresh()->status)->toBe(AirlineAirplaneStatusEnum::FLYING);

    // Complete ferry takeoff + landing -> aircraft physically back at DXB as IDLE!
    $ferry->update(['departed_at' => now()->subSeconds(60), 'landed_at' => now()->subSeconds(2)]);
    $ops->processTakeoffs($match);
    $ops->processLandings($match);

    $aircraft->refresh();
    expect($ferry->fresh()->status)->toBe(FlightStatusEnum::LANDED)
        ->and($aircraft->status)->toBe(AirlineAirplaneStatusEnum::IDLE)
        ->and($aircraft->current_match_airport_id)->toBe($aDxb->homeAirport->id)
        ->and($aircraft->current_diversion_airport_id)->toBeNull();
});

test('realistic TCAS II enforces 5.0 NM / 1000 ft RA envelope, smooth ±2000 fpm climb/descent, and Clear-of-Conflict recovery to cleared_cruise_alt_ft', function (): void {
    [$match, $aDxb, $aIka, $aFra] = createEmergencyMatch();
    $safety = app(TcasAndFuelSafetyService::class);

    $p1 = $aIka->operatedAirplanes()->firstOrFail();
    $p2 = $aFra->operatedAirplanes()->firstOrFail();

    // Two healthy flights 3.0 NM apart (< 5.0 NM RA threshold!) at same FL350 (0 ft vertical sep < 1000 ft!)
    // 3.0 NM ≈ 5.56 km ≈ 0.05 deg latitude at equator/mid-lat
    $f1 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aIka->id,
        'airline_airplane_id' => $p1->id,
        'origin_match_airport_id' => $aIka->homeAirport->id,
        'destination_match_airport_id' => $aFra->homeAirport->id,
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'flight_number' => 'TCAS1',
        'distance_km' => 1000,
        'duration_game_minutes' => 120,
        'waypoints_json' => [[50.0, 32.00], [50.2, 32.00]],
        'assigned_cruise_alt_ft' => 35000,
        'cleared_cruise_alt_ft' => 35000,
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'fuel_loaded_kg' => 20000,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(60),
    ]);

    $f2 = Flight::create([
        'game_match_id' => $match->id,
        'airline_id' => $aFra->id,
        'airline_airplane_id' => $p2->id,
        'origin_match_airport_id' => $aFra->homeAirport->id,
        'destination_match_airport_id' => $aIka->homeAirport->id,
        'flight_type' => FlightTypeEnum::SCHEDULED_PASSENGER,
        'flight_mode' => FlightModeEnum::PASSENGER,
        'flight_number' => 'TCAS2',
        'distance_km' => 1000,
        'duration_game_minutes' => 120,
        'waypoints_json' => [[50.0, 32.04], [50.2, 32.04]], // ~2.4 NM north of f1
        'assigned_cruise_alt_ft' => 35000,
        'cleared_cruise_alt_ft' => 35000,
        'status' => FlightStatusEnum::FLYING,
        'flight_phase' => 'cruise',
        'fuel_loaded_kg' => 20000,
        'departed_at' => now()->subSeconds(60),
        'landed_at' => now()->addSeconds(60),
    ]);

    // 1. TCAS II RA fires smoothly (±1000 ft targets, ±2000 fpm climb/descent rate, NO crash!)
    $safety->processTcasAndCollisions($match, 0.5);
    $f1->refresh();
    $f2->refresh();

    expect($f1->status)->toBe(FlightStatusEnum::FLYING)
        ->and($f2->status)->toBe(FlightStatusEnum::FLYING)
        ->and(abs($f1->tcas_altitude_offset_ft - $f2->tcas_altitude_offset_ft))->toBeGreaterThanOrEqual(2000)
        ->and(abs((int) $f1->live_vs_fpm))->toBe(2000)
        ->and(abs((int) $f2->live_vs_fpm))->toBe(2000)
        ->and($f1->tcas_target_alt_ft)->not->toBeNull()
        ->and($f2->tcas_target_alt_ft)->not->toBeNull();

    // 2. Move traffic > 20 NM apart and expire tcas_alert_until -> Clear-of-Conflict recovery at ±1000 fpm back to 0 offset!
    $f2->update(['waypoints_json' => [[55.0, 36.0], [55.2, 36.0]]]);
    $f1->update(['tcas_alert_until' => now()->subSeconds(5)]);
    $f2->update(['tcas_alert_until' => now()->subSeconds(5)]);

    // Run 3 recovery steps (0.5 game min each -> 500ft/step at 1000 fpm -> fully recovers 1000ft offset!)
    for ($i = 0; $i < 3; $i++) {
        $safety->processTcasAndCollisions($match, 0.5);
    }

    $f1->refresh();
    $f2->refresh();
    expect($f1->tcas_altitude_offset_ft)->toBe(0)
        ->and($f2->tcas_altitude_offset_ft)->toBe(0)
        ->and($f1->tcas_target_alt_ft)->toBeNull()
        ->and($f2->tcas_target_alt_ft)->toBeNull()
        ->and(AtcTransmission::whereIn('flight_id', [$f1->id, $f2->id])->where('phase', 'tcas_clear')->exists())->toBeTrue();
});
