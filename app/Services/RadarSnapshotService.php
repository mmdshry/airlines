<?php

namespace App\Services;

use App\Enums\AtcRequestStatusEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightTypeEnum;
use App\Models\Airline;
use App\Models\AtcRequest;
use App\Models\AtcTransmission;
use App\Models\DiversionAirport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;

class RadarSnapshotService
{
    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly AirspaceRoutingService $airspace,
        private readonly FlightOperationsService $flightOps,
        private readonly RunwayGeometryService $runways,
        private readonly TcasAndFuelSafetyService $safety,
        private readonly WeatherAndWindService $weather,
    ) {}

    /**
     * Builds the Flightradar24-grade 60fps live radar payload for MapLibre GL v6:
     * - Deterministic segmented trajectories + preserved flown_history + route_version
     * - Full live 4D telemetry (vs_fpm, ias_kts, tas_kts, gs_kts, mach, wind_component_kts, bank_deg)
     * - Strict 2-mode tags (flight_mode, service_tier), active runways & typed gates
     * - Active emergencies, diversions, holding patterns & scoped pending ATC requests
     * - Real METARs, Jetstream state, en-route convective storm cells, and 77 DiversionAirports
     *
     * Supports `?compact=1` ($includeStatic = false) and delta trajectory caching ($knownFlightVersions)
     * so 10-second mobile radar polls shrink from ~2.5 MB to ~65-120 KB with zero data loss.
     *
     * @param  array<int, string>  $knownFlightVersions  Map of flight_id => "{route_version}:{end_ms}"
     */
    public function buildSnapshot(
        GameMatch $match,
        Airline $viewerAirline,
        bool $includeStatic = true,
        array $knownFlightVersions = [],
    ): array {
        $now = ($match->is_paused && $match->paused_at) ? $match->paused_at : now();
        $weatherState = $this->weather->ensureAndTickWeather($match, 0.0);
        $hubMetars = is_array($weatherState->hub_metars_json) ? $weatherState->hub_metars_json : [];
        $divMetars = is_array($weatherState->diversion_metars_json) ? $weatherState->diversion_metars_json : [];
        $activeStorms = $weatherState->activeStorms();
        $jetstream = is_array($weatherState->jetstream_json) ? $weatherState->jetstream_json : [];

        $airports = $match->matchAirports()
            ->with(['airport', 'ownerAirline'])
            ->get();

        $viewerOwnedAirportIds = $airports
            ->where('owner_airline_id', $viewerAirline->id)
            ->pluck('id')
            ->all();

        $activeFlights = $match->flights()
            ->with([
                'airline',
                'airlineAirplane.airplane',
                'originAirport.airport',
                'destinationAirport.airport',
                'divertedToMatchAirport.airport',
                'divertedToDiversionAirport',
                'freightOrder',
                'atcTransmissions' => fn ($q) => $q->reorder('id', 'desc')->limit(30),
            ])
            ->whereIn('status', [
                FlightStatusEnum::BOARDING,
                FlightStatusEnum::DELAYED,
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
                FlightStatusEnum::OFFBOARDING,
            ])
            ->orderBy('departed_at')
            ->get();

        $recentArrivals = $match->flights()
            ->with(['airline', 'originAirport.airport', 'destinationAirport.airport', 'divertedToMatchAirport.airport', 'divertedToDiversionAirport'])
            ->whereIn('status', [
                FlightStatusEnum::LANDED,
                FlightStatusEnum::RETURNED,
                FlightStatusEnum::DIVERTED,
                FlightStatusEnum::EMERGENCY_LANDED,
            ])
            ->where('landed_at', '>=', now()->subMinutes(15))
            ->latest('landed_at')
            ->limit(40)
            ->get();

        // Batch-resolve DiversionAirport origin records for recovery FERRY flights departing one of the 77 alternate airfields
        $ferryDiversionOriginIatas = [];
        foreach ($activeFlights->concat($recentArrivals) as $fl) {
            if ($fl->flight_type !== FlightTypeEnum::FERRY || ! is_array($fl->trajectory_json)) {
                continue;
            }
            $trajOrigIata = strtoupper((string) ($fl->trajectory_json['origin_iata'] ?? ''));
            $hubOrigIata = strtoupper((string) ($fl->originAirport?->airport?->iata_code ?? ''));
            if ($trajOrigIata === '' || $trajOrigIata === $hubOrigIata) {
                continue;
            }
            if ($fl->divertedToDiversionAirport
                && strtoupper((string) $fl->divertedToDiversionAirport->iata_code) === $trajOrigIata) {
                continue;
            }
            $ferryDiversionOriginIatas[$trajOrigIata] = true;
        }
        $ferryDiversionOriginsByIata = empty($ferryDiversionOriginIatas)
            ? collect()
            : DiversionAirport::whereIn('iata_code', array_keys($ferryDiversionOriginIatas))
                ->get()
                ->keyBy(static fn (DiversionAirport $d): string => strtoupper((string) $d->iata_code));

        $resolveFerryDiversionOrigin = static function (Flight $f) use ($ferryDiversionOriginsByIata): ?DiversionAirport {
            if ($f->flight_type !== FlightTypeEnum::FERRY || ! is_array($f->trajectory_json)) {
                return null;
            }
            $trajOrigIata = strtoupper((string) ($f->trajectory_json['origin_iata'] ?? ''));
            $hubOrigIata = strtoupper((string) ($f->originAirport?->airport?->iata_code ?? ''));
            if ($trajOrigIata === '' || $trajOrigIata === $hubOrigIata) {
                return null;
            }
            if ($f->divertedToDiversionAirport
                && strtoupper((string) $f->divertedToDiversionAirport->iata_code) === $trajOrigIata) {
                return $f->divertedToDiversionAirport;
            }

            return $ferryDiversionOriginsByIata->get($trajOrigIata);
        };

        // Separate Crimson personal Sanctions vs Amber match-wide NOTAMs
        $rawSanctionZones = $this->airspace->activeSanctionZonesForAirline($match, $viewerAirline);
        $rawNotamZones = $this->airspace->activeNotamZonesForMatch($match);

        $sanctioningAirportIds = collect($rawSanctionZones)->pluck('match_airport_id')->all();
        $viewerSanctionIatas = collect($rawSanctionZones)->pluck('iata')->all();
        $notamByAirportId = collect($rawNotamZones)->keyBy('match_airport_id');
        $notamIatas = collect($rawNotamZones)->pluck('iata')->all();

        $noFlyZones = array_map(fn (array $z) => [
            'zone_type' => 'sanction',
            'sanction_id' => $z['sanction_id'],
            'imposer_airline_id' => $z['imposer_airline_id'],
            'imposer_name' => $z['imposer_name'],
            'imposer_logo' => $z['imposer_logo'],
            'match_airport_id' => $z['match_airport_id'],
            'iata' => $z['iata'],
            'country_fa' => $z['country_fa'],
            'city_fa' => $z['city_fa'],
            'lat' => $z['lat'],
            'lng' => $z['lng'],
            'buffer_km' => $z['buffer_km'],
            'border_polygons' => $z['border_polygons'],
            'nofly_polygons' => $z['nofly_polygons'],
        ], $rawSanctionZones);

        $activeNotams = array_map(fn (array $z) => [
            'zone_type' => 'notam',
            'notam_id' => $z['notam_id'],
            'notam_code' => $z['notam_code'],
            'reason_code' => $z['reason_code'],
            'reason_fa' => $z['reason_fa'],
            'notes' => $z['notes'],
            'ends_at_ms' => $z['ends_at_ms'],
            'affected_flights_count' => $z['affected_flights_count'],
            'imposer_airline_id' => $z['imposer_airline_id'],
            'imposer_name' => $z['imposer_name'],
            'imposer_logo' => $z['imposer_logo'],
            'is_mine' => $z['imposer_airline_id'] === $viewerAirline->id,
            'match_airport_id' => $z['match_airport_id'],
            'iata' => $z['iata'],
            'country_fa' => $z['country_fa'],
            'city_fa' => $z['city_fa'],
            'lat' => $z['lat'],
            'lng' => $z['lng'],
            'buffer_km' => $z['buffer_km'],
            'border_polygons' => $z['border_polygons'],
            'nofly_polygons' => $z['nofly_polygons'],
        ], $rawNotamZones);

        // Attach real country polygons for third-party countries avoided by rival flights
        $rivalAirspacePolygons = [];
        foreach ($activeFlights as $af) {
            if (! is_array($af->avoided_countries_json)) {
                continue;
            }
            foreach ($af->avoided_countries_json as $ac) {
                $code = strtoupper((string) ($ac['iata'] ?? ''));
                if ($code === ''
                    || in_array($code, $viewerSanctionIatas, true)
                    || in_array($code, $notamIatas, true)
                    || isset($rivalAirspacePolygons[$code])) {
                    continue;
                }
                $poly = $this->airspace->countryPolygonData($code);
                if ($poly) {
                    $rivalAirspacePolygons[$code] = [
                        'iata' => $code,
                        'country_fa' => $ac['country_fa'] ?? $poly['country_fa'],
                        'imposer_name' => $ac['airline_name'] ?? '',
                        'lat' => (float) ($poly['label_point'][1] ?? 0),
                        'lng' => (float) ($poly['label_point'][0] ?? 0),
                        'buffer_km' => (int) ($poly['buffer_km'] ?? 60),
                        'border_polygons' => $poly['border_polygons'],
                        'nofly_polygons' => $poly['nofly_polygons'],
                    ];
                }
            }
        }

        // Recent crash markers (kept on radar for 5 minutes)
        $recentCrashes = $match->flights()
            ->with(['airline', 'airlineAirplane.airplane'])
            ->where('status', FlightStatusEnum::CRASHED)
            ->where('crashed_at', '>=', now()->subMinutes(5))
            ->whereNotNull('crash_lat')
            ->whereNotNull('crash_lng')
            ->latest('crashed_at')
            ->limit(10)
            ->get()
            ->map(fn (Flight $cf) => [
                'id' => $cf->id,
                'flight_number' => $cf->flight_number,
                'airline_name' => $cf->airline->name,
                'aircraft_name' => $cf->airlineAirplane->airplane->name,
                'crash_reason' => $cf->crash_reason,
                'crash_reason_fa' => $cf->crash_reason_fa,
                'lat' => (float) $cf->crash_lat,
                'lng' => (float) $cf->crash_lng,
                'crashed_at_iso' => $cf->crashed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        // Latest live match-wide ATC radio transmissions
        $recentAtc = AtcTransmission::where('game_match_id', $match->id)
            ->with(['flight:id,flight_number', 'airline:id,name'])
            ->latest('id')
            ->limit(32)
            ->get()
            ->map(fn (AtcTransmission $tx) => [
                'id' => $tx->id,
                'atc_request_id' => $tx->atc_request_id,
                'flight_id' => $tx->flight_id,
                'flight_number' => $tx->flight?->flight_number ?? '---',
                'airline_id' => $tx->airline_id,
                'airline_name' => $tx->airline?->name ?? '',
                'is_mine' => $tx->airline_id === $viewerAirline->id,
                'match_airport_id' => $tx->match_airport_id,
                'phase' => $tx->phase,
                'station_name' => $tx->station_name,
                'frequency_mhz' => ($tx->frequency ?: '118.100').' MHz',
                'speaker' => $tx->speaker,
                'message_en' => $tx->message_en,
                'message_fa' => $tx->message_fa,
                'severity' => $tx->severity,
                'time_hi' => $tx->created_at?->format('H:i:s') ?? now()->format('H:i:s'),
            ])
            ->values()
            ->all();

        // Pending interactive ATC requests scoped cleanly for viewer's airline AND viewer-owned towers
        $pendingAtcRequests = AtcRequest::where('game_match_id', $match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->where(function ($q) use ($viewerAirline, $viewerOwnedAirportIds): void {
                $q->where('airline_id', $viewerAirline->id)
                    ->orWhere('responder_airline_id', $viewerAirline->id);
                if (! empty($viewerOwnedAirportIds)) {
                    $q->orWhereIn('target_match_airport_id', $viewerOwnedAirportIds);
                }
            })
            ->with([
                'flight:id,flight_number,status,emergency_type,squawk_code',
                'flight.airlineAirplane:id,callsign',
                'airline:id,name,logo_url',
                'targetMatchAirport.airport:id,iata_code,city_fa',
                'targetDiversionAirport:id,iata_code,icao_code,city_fa',
            ])
            ->orderByDesc('priority')
            ->orderBy('requested_at')
            ->limit(30)
            ->get()
            ->map(function (AtcRequest $req) use ($viewerAirline, $viewerOwnedAirportIds): array {
                $isMyTower = $req->responder_airline_id === $viewerAirline->id
                    || ($req->target_match_airport_id !== null && in_array($req->target_match_airport_id, $viewerOwnedAirportIds, true));

                $targetIata = $req->targetDiversionAirport?->iata_code
                    ?? $req->targetMatchAirport?->airport?->iata_code
                    ?? 'ATC';
                $targetCityFa = $req->targetDiversionAirport?->city_fa
                    ?? $req->targetMatchAirport?->airport?->city_fa
                    ?? 'کنترل منطقه‌ای';

                return [
                    'id' => $req->id,
                    'flight_id' => $req->flight_id,
                    'flight_number' => $req->flight?->flight_number ?? '---',
                    'callsign' => $req->flight?->airlineAirplane?->callsign ?? '',
                    'airline_id' => $req->airline_id,
                    'airline_name' => $req->airline?->name ?? '',
                    'is_mine' => $req->airline_id === $viewerAirline->id,
                    'is_my_tower' => $isMyTower,
                    'request_type' => $req->request_type?->value,
                    'request_type_fa' => $req->request_type?->labelFa() ?? '',
                    'category' => $req->request_type?->category() ?? 'enroute',
                    'priority' => (int) $req->priority,
                    'status' => $req->status?->value,
                    'status_fa' => $req->status?->labelFa() ?? '',
                    'initiator' => $req->initiator,
                    'responder_type' => $req->responder_type,
                    'target_match_airport_id' => $req->target_match_airport_id,
                    'target_diversion_airport_id' => $req->target_diversion_airport_id,
                    'target_iata' => $targetIata,
                    'target_city_fa' => $targetCityFa,
                    'is_emergency' => $req->isEmergency(),
                    'payload' => $req->payload_json ?? [],
                    'requested_at_iso' => $req->requested_at?->toIso8601String(),
                    'expires_at_iso' => $req->expires_at?->toIso8601String(),
                    'expires_at_ms' => $req->expires_at?->getTimestampMs(),
                    'remaining_seconds' => $req->remainingSeconds(),
                ];
            })
            ->values()
            ->all();

        $airportPayload = $airports->map(function (MatchAirport $ma) use ($activeFlights, $recentArrivals, $viewerAirline, $sanctioningAirportIds, $notamByAirportId, $hubMetars, $includeStatic, $resolveFerryDiversionOrigin): array {
            $ap = $ma->airport;
            $iata = strtoupper((string) $ap->iata_code);
            $liveSlots = $this->flightOps->liveOperationalSlotStats($ma);
            $notamInfo = $notamByAirportId->get($ma->id);
            $runwayGeom = $includeStatic ? $this->runways->forIata($iata) : null;
            $metar = $hubMetars[$iata] ?? null;

            $departures = $activeFlights
                ->where('origin_match_airport_id', $ma->id)
                ->whereNotIn('status', [FlightStatusEnum::RETURNING, FlightStatusEnum::OFFBOARDING])
                ->reject(fn (Flight $f): bool => $resolveFerryDiversionOrigin($f) !== null)
                ->take(8)
                ->map(fn (Flight $f) => [
                    'flight_id' => $f->id,
                    'flight_number' => $f->flight_number,
                    'airline' => $f->airline->name,
                    'flight_mode' => $f->flight_mode?->value ?? ($f->isCargo() ? 'cargo' : 'passenger'),
                    'to_iata' => $f->destinationAirport->airport->iata_code,
                    'to_city' => $f->destinationAirport->airport->city_fa,
                    'status_fa' => $f->status->labelFa(),
                    'status' => $f->status->value,
                    'time_iso' => $f->departed_at->toIso8601String(),
                ])->values()->all();

            $arrivals = $activeFlights
                ->filter(function (Flight $f) use ($ma): bool {
                    if ($f->status === FlightStatusEnum::RETURNING) {
                        return $f->origin_match_airport_id === $ma->id;
                    }
                    if ($f->status === FlightStatusEnum::DIVERTING) {
                        return $f->diverted_to_match_airport_id === $ma->id;
                    }

                    return $f->destination_match_airport_id === $ma->id;
                })
                ->merge($recentArrivals->filter(function (Flight $f) use ($ma): bool {
                    if ($f->status === FlightStatusEnum::RETURNED) {
                        return $f->origin_match_airport_id === $ma->id;
                    }
                    if (in_array($f->status, [FlightStatusEnum::DIVERTED, FlightStatusEnum::EMERGENCY_LANDED], true)
                        && ($f->diverted_to_match_airport_id !== null || $f->diverted_to_diversion_airport_id !== null)) {
                        return $f->diverted_to_match_airport_id === $ma->id;
                    }

                    return $f->destination_match_airport_id === $ma->id;
                }))
                ->take(8)
                ->map(function (Flight $f) use ($resolveFerryDiversionOrigin): array {
                    $divOrig = $resolveFerryDiversionOrigin($f);

                    return [
                        'flight_id' => $f->id,
                        'flight_number' => $f->flight_number,
                        'airline' => $f->airline->name,
                        'flight_mode' => $f->flight_mode?->value ?? ($f->isCargo() ? 'cargo' : 'passenger'),
                        'from_iata' => $divOrig?->iata_code ?? $f->originAirport->airport->iata_code,
                        'from_city' => $divOrig?->city_fa ?? $f->originAirport->airport->city_fa,
                        'status_fa' => $f->status->labelFa(),
                        'status' => $f->status->value,
                        'time_iso' => $f->landed_at->toIso8601String(),
                    ];
                })->values()->all();

            return [
                'id' => $ma->id,
                'airport_id' => $ap->id,
                'iata' => $iata,
                'icao' => $ap->icao_code,
                'name_fa' => $ap->name_fa,
                'city_fa' => $ap->city_fa,
                'country_fa' => $ap->country_fa,
                'lat' => (float) $ap->latitude,
                'lng' => (float) $ap->longitude,
                'elevation_ft' => (int) ($ap->elevation_ft ?? 0),
                'runway_length_m' => $ma->runwayLengthM(),
                'ils_category' => $ma->ilsCategory(),
                'active_runway_id' => $ma->active_runway_id ?: ($metar['active_runway_id'] ?? ($runwayGeom['runway_id'] ?? null)),
                'owner_airline_id' => $ma->owner_airline_id,
                'owner_name' => $ma->ownerAirline?->name ?? 'دولت بی‌طرف',
                'owner_logo' => $ma->ownerAirline?->logo_url,
                'owner_is_ai' => (bool) ($ma->ownerAirline?->is_ai ?? false),
                'owner_ai_badge' => $ma->ownerAirline?->aiBadgeLabel(),
                'is_mine' => $ma->owner_airline_id === $viewerAirline->id,
                'is_neutral' => $ma->isNeutral(),
                'is_sanctioning_viewer' => in_array($ma->id, $sanctioningAirportIds, true),
                'is_under_notam' => $notamInfo !== null,
                'active_notam_code' => $notamInfo['notam_code'] ?? null,
                'active_notam_reason_fa' => $notamInfo['reason_fa'] ?? null,
                'airspace_radius_km' => $this->airspace->airspaceRadiusKm($ap),
                'runway_level' => $ma->runway_level,
                'ils_level' => (int) $ma->ils_level,
                'passenger_terminal_level' => $ma->passenger_terminal_level,
                'cargo_terminal_level' => $ma->cargo_terminal_level,
                'transit_hub_level' => $ma->transit_hub_level,
                'mro_level' => $ma->effectiveMroLevel(),
                'used_slots' => $ma->used_slots,
                'max_slots' => $ma->max_slots,
                'pax_slots' => (int) $ma->pax_slots,
                'cargo_slots' => (int) $ma->cargo_slots,
                'used_pax_slots' => (int) $ma->used_pax_slots,
                'used_cargo_slots' => (int) $ma->used_cargo_slots,
                'live_ops_occupied' => $liveSlots['occupied'],
                'live_ops_max' => $liveSlots['max'],
                'live_ops_available' => $liveSlots['available'],
                'live_ops_status' => $liveSlots['status'],
                'is_storm' => $ma->isUnderStorm() || (bool) ($metar['is_storm'] ?? false),
                'has_boost' => $ma->event_boost_until?->isFuture() ?? false,
                'metar' => $metar,
                ...($includeStatic ? ['runway' => $runwayGeom] : []),
                'departures' => $departures,
                'arrivals' => $arrivals,
            ];
        })->values()->all();

        // Index pending request types by flight_id so UI disables duplicate requests cleanly
        $pendingTypesByFlight = [];
        foreach ($pendingAtcRequests as $pr) {
            $fid = (int) ($pr['flight_id'] ?? 0);
            $rtype = (string) ($pr['request_type'] ?? '');
            if ($fid > 0 && $rtype !== '') {
                $pendingTypesByFlight[$fid][] = $rtype;
            }
        }

        $flightsPayload = $activeFlights->map(function (Flight $f) use ($viewerAirline, $now, $match, $hubMetars, $divMetars, $activeStorms, $pendingTypesByFlight, $knownFlightVersions, $resolveFerryDiversionOrigin): array {
            $orig = $f->originAirport->airport;
            $dest = $f->destinationAirport->airport;
            $plane = $f->airlineAirplane->airplane;
            $isReturning = $f->status === FlightStatusEnum::RETURNING;
            $isDiverting = $f->status === FlightStatusEnum::DIVERTING;
            $isHolding = $f->isHolding();
            $isFerry = $f->flight_type === FlightTypeEnum::FERRY;
            $ferryDivOrigin = $resolveFerryDiversionOrigin($f);

            $tier = 'rival';
            if ($isReturning || $isDiverting || $f->hasActiveEmergency()) {
                $tier = 'returning';
            } elseif ($isFerry) {
                $tier = 'ferry';
            } elseif ($f->flight_type?->isCharter() ?? false) {
                $tier = 'charter';
            } elseif ($f->airline_id === $viewerAirline->id) {
                $tier = 'own';
            } elseif ($viewerAirline->alliance_id && $f->airline->alliance_id === $viewerAirline->alliance_id) {
                $tier = 'ally';
            }

            $waypoints = $this->airspace->flightWaypoints($f);
            $live = TrajectoryEvaluator::evaluate($f, $now);
            $onGround = (bool) ($live['on_ground'] ?? TrajectoryEvaluator::isGroundPhase((string) $live['phase']));
            $isAirborne = (bool) ($live['is_airborne'] ?? ! $onGround);
            $remWaypoints = is_array($live['remaining_waypoints'] ?? null) ? $live['remaining_waypoints'] : [];

            $fuel = $this->safety->computeLiveFuelState($f, $now);
            $tcasActive = (bool) ($f->tcas_alert_until?->isFuture() ?? false);
            $maxCruiseAltFt = min(60000, max(9000, (int) ($plane->cruise_altitude_ft ?: 41000)));
            $minCruiseAltFt = ((int) ($plane->cruise_altitude_ft ?: 41000)) <= 12500 ? 5000 : 9000;
            $assignedCruiseAlt = (int) ($f->cleared_cruise_alt_ft ?: $f->assigned_cruise_alt_ft ?: $plane->cruise_altitude_ft);

            $isRecoveryFerryFromDiversion = $ferryDivOrigin !== null && ! $isDiverting;
            $divertedToIata = $isRecoveryFerryFromDiversion
                ? null
                : ($f->divertedToDiversionAirport?->iata_code
                    ?? $f->divertedToMatchAirport?->airport?->iata_code);
            $divertedToNameFa = $isRecoveryFerryFromDiversion
                ? null
                : ($f->divertedToDiversionAirport?->city_fa
                    ?? $f->divertedToMatchAirport?->airport?->city_fa);

            $originPayload = $ferryDivOrigin !== null
                ? [
                    'iata' => $ferryDivOrigin->iata_code,
                    'city_fa' => $ferryDivOrigin->city_fa,
                    'lat' => (float) $ferryDivOrigin->latitude,
                    'lng' => (float) $ferryDivOrigin->longitude,
                ]
                : [
                    'iata' => $orig->iata_code,
                    'city_fa' => $orig->city_fa,
                    'lat' => (float) $orig->latitude,
                    'lng' => (float) $orig->longitude,
                ];

            $origIata = strtoupper((string) $originPayload['iata']);
            $destIata = strtoupper((string) $dest->iata_code);
            $effectiveDestIata = $isReturning
                ? $origIata
                : ($isDiverting && $divertedToIata ? strtoupper((string) $divertedToIata) : $destIata);

            $originMetar = $ferryDivOrigin !== null
                ? ($divMetars[$origIata] ?? $hubMetars[$origIata] ?? null)
                : ($hubMetars[$origIata] ?? null);
            $destMetar = $divMetars[$effectiveDestIata] ?? $hubMetars[$effectiveDestIata] ?? null;

            $isStormAhead = false;
            if ($isAirborne && ! empty($activeStorms) && count($remWaypoints) >= 2) {
                $isStormAhead = $this->weather->checkStormIntersection($match, $remWaypoints) !== null;
            }

            $isDirectAlready = $onGround
                || ((float) ($live['remaining_km'] ?? 0.0) < 60.0)
                || (count($remWaypoints) <= 2 && (int) $f->detour_distance_km <= 5 && count($waypoints) <= 2);

            $cooldownKeys = ['step_climb_fl', 'speed_change', 'direct_to', 'weather_deviation', 'priority_approach', 'holding_release', 'emergency'];
            if (is_array($f->atc_cooldowns_json)) {
                foreach (array_keys($f->atc_cooldowns_json) as $ck) {
                    if (! in_array($ck, $cooldownKeys, true)) {
                        $cooldownKeys[] = (string) $ck;
                    }
                }
            }
            $commandCooldowns = [];
            foreach ($cooldownKeys as $ck) {
                $commandCooldowns[$ck] = $f->cooldownRemainingSeconds($ck, $now);
            }

            // Latest 30 transmissions reversed into chronological order
            $atcLogs = $f->atcTransmissions
                ->sortBy('id')
                ->values()
                ->map(fn (AtcTransmission $tx) => [
                    'id' => $tx->id,
                    'atc_request_id' => $tx->atc_request_id,
                    'phase' => $tx->phase,
                    'station_name' => $tx->station_name,
                    'frequency_mhz' => ($tx->frequency ?: '118.100').' MHz',
                    'speaker' => $tx->speaker,
                    'message_en' => $tx->message_en,
                    'message_fa' => $tx->message_fa,
                    'severity' => $tx->severity,
                    'time_hi' => $tx->created_at?->format('H:i:s') ?? '',
                ])
                ->all();

            $routeVersion = max(1, (int) ($f->route_version ?? 1));
            $rawTraj = is_array($f->trajectory_json) ? $f->trajectory_json : null;
            $trajEndMs = (int) ($rawTraj['end_ms'] ?? $f->landed_at->getTimestampMs());
            $versionKey = "{$routeVersion}:{$trajEndMs}";
            $trajectoryUnchanged = isset($knownFlightVersions[$f->id]) && $knownFlightVersions[$f->id] === $versionKey;

            $flightRow = [
                'id' => $f->id,
                'flight_number' => $f->flight_number,
                'callsign' => $f->airlineAirplane->callsign,
                'airline_id' => $f->airline_id,
                'airline_name' => $f->airline->name,
                'airline_logo' => $f->airline->logo_url,
                'is_ai' => (bool) $f->airline->is_ai,
                'ai_badge' => $f->airline->aiBadgeLabel(),
                'tier' => $tier,
                'flight_type' => $f->flight_type->value,
                'flight_type_fa' => $f->flight_type->labelFa(),
                'flight_mode' => $f->flight_mode?->value ?? ($f->isCargo() ? 'cargo' : 'passenger'),
                'flight_mode_fa' => $f->flight_mode?->labelFa() ?? ($f->isCargo() ? 'باری اختصاصی (Cargo)' : 'مسافری / VIP'),
                'service_tier' => $f->service_tier?->value ?? ($f->isCargo() ? 'cargo' : ($f->isVip() ? 'vip' : 'regular')),
                'status' => $f->status->value,
                'status_fa' => $f->status->labelFa(),
                'flight_phase' => $live['phase_key'] ?: ($f->flight_phase ?: 'cruise'),
                'phase' => $live['phase'],
                'on_ground' => $onGround,
                'is_airborne' => $isAirborne,
                'speed_mode' => $f->activeSpeedMode(),
                'has_priority_approach' => $f->hasPriorityApproach(),
                'max_cruise_alt_ft' => $maxCruiseAltFt,
                'min_cruise_alt_ft' => $minCruiseAltFt,
                'is_storm_ahead' => $isStormAhead,
                'is_direct_already' => $isDirectAlready,
                'command_cooldowns' => $commandCooldowns,
                'pending_request_types' => array_values(array_unique($pendingTypesByFlight[$f->id] ?? [])),
                'origin_metar' => $originMetar,
                'dest_metar' => $destMetar,
                'squawk_code' => $f->squawk_code ?: '2401',
                'gate_index' => (int) $f->gate_index,
                'assigned_gate_code' => $f->assigned_gate_code ?: ($rawTraj['dep_gate'] ?? null),
                'active_runway_dep' => $f->active_runway_dep ?: ($rawTraj['dep_runway'] ?? null),
                'active_runway_arr' => $f->active_runway_arr ?: ($rawTraj['arr_runway'] ?? null),
                'is_returning' => $isReturning,
                'is_diverting' => $isDiverting,
                'is_holding' => $isHolding,
                'holding_until' => $f->holding_until?->toIso8601String(),
                'holding_until_ms' => $f->holding_until?->getTimestampMs(),
                'return_reason' => $f->return_reason,
                'return_reason_fa' => $f->return_reason_fa,
                'is_ferry' => $isFerry,
                'emergency_type' => $f->emergency_type?->value,
                'emergency_type_fa' => $f->emergency_type?->labelFa(),
                'emergency_severity' => $f->emergency_severity,
                'emergency_deadline_at' => $f->emergency_deadline_at?->toIso8601String(),
                'emergency_deadline_ms' => $f->emergency_deadline_at?->getTimestampMs(),
                'diverted_to_iata' => $divertedToIata,
                'diverted_to_name_fa' => $divertedToNameFa,
                'aircraft_name' => $plane->name,
                'aircraft_era' => $plane->era->labelFa(),
                'aircraft_image' => $plane->image_url,
                'aircraft_condition' => round((float) $f->airlineAirplane->condition, 1),
                'icon_class' => $plane->icon_class,
                'landing_runway_m' => (int) ($plane->landing_runway_m ?: 1800),
                'speed_kmh' => $plane->speed_kmh,
                'speed_kts' => (int) round($plane->speed_kmh * 0.539957),
                'cruise_alt_ft' => $assignedCruiseAlt,
                'cleared_cruise_alt_ft' => $assignedCruiseAlt,
                'tcas_altitude_offset_ft' => (int) $f->tcas_altitude_offset_ft,
                'tcas_target_alt_ft' => $f->tcas_target_alt_ft,
                'tcas_active' => $tcasActive,
                'vs_fpm' => (int) ($live['vs_fpm'] ?? $f->live_vs_fpm ?? 0),
                'ias_kts' => (int) ($live['ias_kts'] ?? $f->live_ias_kts ?? 0),
                'tas_kts' => (int) ($live['tas_kts'] ?? 0),
                'gs_kts' => (int) ($live['gs_kts'] ?? $f->live_gs_kts ?? 0),
                'mach' => (float) ($live['mach'] ?? $f->live_mach ?? 0.0),
                'wind_kts' => (float) ($live['wind_kts'] ?? $f->wind_component_kts ?? 0.0),
                'wind_component_kts' => (float) ($f->wind_component_kts ?? ($rawTraj['wind_component_kts'] ?? 0.0)),
                'bank_deg' => (float) ($live['bank_deg'] ?? 0.0),
                'fuel' => $fuel,
                'distance_km' => $f->distance_km,
                'direct_distance_km' => $f->direct_distance_km ?? $f->distance_km,
                'detour_distance_km' => (int) $f->detour_distance_km,
                'detour_fuel_cost' => (int) $f->detour_fuel_cost,
                'detour_minutes' => (int) $f->detour_minutes,
                'avoided_countries' => is_array($f->avoided_countries_json) ? $f->avoided_countries_json : [],
                'waypoints' => $waypoints,
                'route_version' => $routeVersion,
                'trajectory_end_ms' => $trajEndMs,
                'trajectory_unchanged' => $trajectoryUnchanged,
                'duration_sec' => max(30, $f->duration_game_minutes),
                'origin' => $originPayload,
                'destination' => [
                    'iata' => $dest->iata_code,
                    'city_fa' => $dest->city_fa,
                    'lat' => (float) $dest->latitude,
                    'lng' => (float) $dest->longitude,
                ],
                'bearing' => round($this->geo->bearingFromCoords($originPayload['lat'], $originPayload['lng'], (float) $dest->latitude, (float) $dest->longitude), 1),
                'taxi_out_at_ms' => $f->taxi_out_at?->getTimestampMs(),
                'departed_at_ms' => $f->departed_at->getTimestampMs(),
                'airborne_at_ms' => $f->airborne_at?->getTimestampMs(),
                'touchdown_at_ms' => $f->touchdown_at?->getTimestampMs(),
                'arrived_gate_at_ms' => $f->arrived_gate_at?->getTimestampMs(),
                'landed_at_ms' => $f->landed_at->getTimestampMs(),
                'pax' => $f->totalPassengers(),
                'seat_cap' => $f->airlineAirplane->effectiveTotalSeats(),
                'cargo_kg' => $f->totalCargoKg(),
                'cargo_cap_kg' => $f->airlineAirplane->effectiveCargoCapacityKg(),
                'transit_pax' => $f->transit_pax,
                'delay_minutes' => $f->delay_minutes,
                'delay_reason' => $f->delay_reason,
                'is_mine' => $f->airline_id === $viewerAirline->id,
                'atc_logs' => $atcLogs,
            ];

            if (! $trajectoryUnchanged) {
                $flightRow['trajectory'] = $this->compactTrajectoryForRadar($rawTraj);
                $flightRow['flown_history'] = $this->compactFlownHistory(is_array($f->flown_history_json) ? $f->flown_history_json : []);
            }

            return $flightRow;
        })->values()->all();

        $mergedMetars = array_merge($divMetars, $hubMetars);

        $payload = [
            'compact' => ! $includeStatic,
            'server_now_ms' => $now->getTimestampMs(),
            'is_paused' => (bool) $match->is_paused,
            'speed_multiplier' => (float) $match->speed_multiplier,
            'effective_time_scale' => $match->effectiveTimeScale(),
            'speed_label' => $match->effectiveSpeedLabel(),
            'game_clock' => $match->formattedGameClock(),
            'season_fa' => $match->current_season->labelFa(),
            'fuel_index' => (float) $match->global_fuel_index,
            'no_fly_zones' => $noFlyZones,
            'active_notams' => $activeNotams,
            'rival_airspace_polygons' => $rivalAirspacePolygons,
            'recent_crashes' => $recentCrashes,
            'recent_atc' => $recentAtc,
            'pending_atc_requests' => $pendingAtcRequests,
            'active_storms' => $activeStorms,
            'metars' => $mergedMetars,
            'jetstream' => $jetstream,
            'airports' => $airportPayload,
            'flights' => $flightsPayload,
        ];

        if ($includeStatic) {
            $payload['diversion_airports'] = $this->diversionAirportsPayload($divMetars);
        }

        return $payload;
    }

    /**
     * Compresses trajectory coordinates to 5 decimals (~1.1 m accuracy) for lean JSON serialization.
     *
     * @param  array<string, mixed>|null  $traj
     * @return array<string, mixed>|null
     */
    private function compactTrajectoryForRadar(?array $traj): ?array
    {
        if (! is_array($traj) || empty($traj['segments']) || ! is_array($traj['segments'])) {
            return $traj;
        }

        $compactSegments = [];
        foreach ($traj['segments'] as $seg) {
            if (! is_array($seg)) {
                continue;
            }
            if (isset($seg['points']) && is_array($seg['points'])) {
                $roundedPts = [];
                foreach ($seg['points'] as $pt) {
                    if (is_array($pt) && count($pt) >= 2) {
                        $roundedPts[] = [round((float) $pt[0], 5), round((float) $pt[1], 5)];
                    }
                }
                $seg['points'] = $roundedPts;
            }
            if (isset($seg['cum_pts_km']) && is_array($seg['cum_pts_km'])) {
                $seg['cum_pts_km'] = array_map(static fn ($v) => round((float) $v, 3), $seg['cum_pts_km']);
            }
            $compactSegments[] = $seg;
        }
        $traj['segments'] = $compactSegments;

        return $traj;
    }

    /**
     * Rounds preserved flown trail histories to 5 decimals (~1.1 m accuracy).
     *
     * @param  array<int, mixed>  $history
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    private function compactFlownHistory(array $history): array
    {
        $out = [];
        foreach ($history as $track) {
            if (! is_array($track)) {
                continue;
            }
            $pts = [];
            foreach ($track as $pt) {
                if (is_array($pt) && count($pt) >= 2) {
                    $pts[] = [round((float) $pt[0], 5), round((float) $pt[1], 5)];
                }
            }
            if (count($pts) >= 2) {
                $out[] = $pts;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $divMetars
     * @return array<int, array<string, mixed>>
     */
    private function diversionAirportsPayload(array $divMetars): array
    {
        return DiversionAirport::all()
            ->map(static function (DiversionAirport $d) use ($divMetars): array {
                $iata = strtoupper((string) $d->iata_code);

                return [
                    'id' => $d->id,
                    'iata' => $iata,
                    'icao' => strtoupper((string) $d->icao_code),
                    'name' => $d->name,
                    'name_fa' => $d->name_fa,
                    'city_fa' => $d->city_fa,
                    'country_fa' => $d->country_fa,
                    'region' => $d->region,
                    'lat' => (float) $d->latitude,
                    'lng' => (float) $d->longitude,
                    'elevation_ft' => (int) $d->elevation_ft,
                    'runway_id' => $d->runway_id,
                    'reciprocal_id' => $d->reciprocal_id,
                    'runway_heading_deg' => (float) $d->runway_heading_deg,
                    'runway_length_m' => (int) $d->runway_length_m,
                    'runway_width_m' => (int) $d->runway_width_m,
                    'threshold_start' => $d->threshold_start_json,
                    'threshold_end' => $d->threshold_end_json,
                    'ils_category' => $d->ils_category,
                    'tower_freq' => $d->tower_freq,
                    'approach_freq' => $d->approach_freq,
                    'ground_freq' => $d->ground_freq,
                    'is_etops_critical' => (bool) $d->is_etops_critical,
                    'metar' => $divMetars[$iata] ?? null,
                ];
            })
            ->values()
            ->all();
    }
}
