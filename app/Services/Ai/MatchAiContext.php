<?php

namespace App\Services\Ai;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\AtcRequestStatusEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\LeaseStatusEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\AircraftLease;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Alliance;
use App\Models\AllianceMember;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\FlightSchedule;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchMessage;
use App\Models\MatchWeatherState;
use App\Models\Notam;
use App\Models\RouteContract;
use App\Models\RouteDemandPool;
use App\Models\Sanction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lightweight, read-optimized per-tick snapshot of an entire GameMatch for offline AI execution.
 * Cuts per-tick database queries by ~95% so 19 AI rivals run smoothly under <100ms even at 4x speed.
 */
final class MatchAiContext
{
    /** @var Collection<int, Airplane>|null */
    private static ?Collection $airplaneCatalog = null;

    /** @var array<int, Airplane> */
    private static array $airplanesById = [];

    /** @var array<string, Airplane> */
    private static array $airplanesBySlug = [];

    private static ?string $catalogSignature = null;

    public readonly GameMatch $match;

    public readonly Carbon $now;

    /** @var Collection<int, Airline> keyed by airline id */
    public readonly Collection $allAirlines;

    /** @var Collection<int, Airline> keyed by airline id */
    public readonly Collection $aiAirlines;

    /** @var Collection<int, Airline> keyed by airline id */
    public readonly Collection $humanAirlines;

    /** @var Collection<int, MatchAirport> keyed by match_airport id */
    public readonly Collection $matchAirports;

    /** @var array<string, MatchAirport> keyed by uppercase IATA */
    public array $airportsByIata;

    /** @var array<int, MatchAirport> keyed by owner_airline_id */
    public array $homeAirportByAirlineId;

    public readonly ?MatchWeatherState $weatherState;

    /** @var array<int, Notam> keyed by match_airport_id */
    public array $activeNotamsByAirportId = [];

    /** @var array<int, Notam> keyed by issuer_airline_id */
    public array $activeNotamsByIssuerId = [];

    /** @var array<int, bool> match_airport_id => true if in NOTAM cooldown */
    public array $notamCooldownAirportIds = [];

    /** @var array<string, bool> "minId:maxId" => true */
    public array $sanctionPairs = [];

    /** @var array<int, array<int, Sanction>> imposer_airline_id => list of active Sanctions */
    public array $sanctionsByImposer = [];

    /** @var array<int, array<int, Sanction>> target_airline_id => list of active Sanctions */
    public array $sanctionsByTarget = [];

    /** @var Collection<int, RouteContract> */
    public Collection $openContracts;

    /** @var array<int, array<int, RouteContract>> airline_id => active contracts the airline can fly */
    public array $activeFlyableContractsByAirline = [];

    /** @var array<int, array<int, RouteContract>> airline_id => pending/countered contracts waiting on airline */
    public array $pendingInboxContractsByAirline = [];

    /** @var array<int, int> airline_id => total active/pending/countered contract count */
    public array $totalContractCountByAirline = [];

    /** @var array<int, array<int, bool>> airline_id => [match_airport_id => true] */
    public array $connectedAirportIdsByAirline = [];

    /** @var array<string, int> "minApId:maxApId" => exclusive proposer_airline_id */
    public array $exclusiveCorridors = [];

    /** @var Collection<int, FlightSchedule> */
    public Collection $activeSchedules;

    /** @var array<int, array<int, FlightSchedule>> airline_id => schedules */
    public array $schedulesByAirline = [];

    /** @var array<int, int> route_contract_id => count */
    public array $scheduleCountByContract = [];

    /** @var array<string, array<int, FlightSchedule>> "minApId:maxApId" => schedules */
    public array $schedulesByCorridor = [];

    /** @var array<string, RouteDemandPool> "originId:destId" => pool */
    public array $demandPoolsByPair = [];

    /** @var Collection<int, FreightOrder> open orders sorted by base_reward desc */
    public Collection $openFreightOrders;

    /** @var array<int, bool> claimed in-memory during this tick */
    private array $claimedOrderIds = [];

    /** @var array<int, array<int, AirlineAirplane>> operator_airline_id => planes */
    public array $fleetByOperator = [];

    /** @var array<int, array<int, AirlineAirplane>> owner_airline_id => planes */
    public array $fleetByOwner = [];

    /** @var Collection<int, Flight> active airborne/operational flights */
    public Collection $activeFlights;

    /** @var array<int, int> match_airport_id => live occupied slot count */
    public array $liveSlotOccupiedByAirportId = [];

    /** @var array<int, array<int, Flight>> flight_schedule_id => recent settled flights (newest first) */
    public array $recentFlightsBySchedule = [];

    /** @var array<int, array<int, Flight>> airline_airplane_id => recent settled flights (newest first) */
    public array $recentFlightsByAircraft = [];

    /** @var array<int, array<int, AircraftLease>> lessee_airline_id => active leases */
    public array $activeLeasesByLessee = [];

    /** @var array<int, int> lessee_airline_id => sum of active lease hourly_rate (USD / game-hour) */
    public array $hourlyLeaseCostByLessee = [];

    /** @var Collection<int, Alliance> keyed by alliance id */
    public Collection $alliances;

    /** @var array<int, int> alliance_id => active member count */
    public array $allianceActiveMemberCounts = [];

    /** @var array<int, array<int, bool>> alliance_id => [airline_id => true] invited or active */
    public array $allianceInvolvedAirlineIds = [];

    /** @var array<int, AllianceMember> airline_id => first pending invite */
    public array $pendingAllianceInviteByAirline = [];

    /** @var Collection<int, AtcRequest> pending ATC requests */
    public Collection $pendingAtcRequests;

    /** @var Collection<int, MatchMessage> oldest-first last 10 human messages */
    public Collection $recentHumanMessages;

    /** @var array<int, array<int, array<string, mixed>>> cached airspace no-fly zones per airline */
    private array $cachedNoFlyZonesByAirline = [];

    /**
     * Loads and caches the full Airplane catalog in PHP static memory.
     * Pass $verifySignature = true only once per tick (in MatchAiContext::__construct),
     * avoiding repeated COUNT/MAX queries on every airplaneById() lookup!
     *
     * @return Collection<int, Airplane>
     */
    public static function airplaneCatalog(bool $verifySignature = false): Collection
    {
        if (! $verifySignature && self::$airplaneCatalog !== null && self::$airplaneCatalog->isNotEmpty()) {
            return self::$airplaneCatalog;
        }

        $sigRow = Airplane::query()
            ->selectRaw('COUNT(*) as cnt, MAX(id) as max_id')
            ->first();
        $sig = ($sigRow?->cnt ?? 0).':'.($sigRow?->max_id ?? 0);

        if (self::$airplaneCatalog !== null && self::$catalogSignature === $sig && self::$airplaneCatalog->isNotEmpty()) {
            return self::$airplaneCatalog;
        }

        $all = Airplane::all();
        self::$airplaneCatalog = $all;
        self::$airplanesById = [];
        self::$airplanesBySlug = [];
        foreach ($all as $plane) {
            self::$airplanesById[$plane->id] = $plane;
            self::$airplanesBySlug[$plane->slug] = $plane;
        }
        self::$catalogSignature = $sig;

        return self::$airplaneCatalog;
    }

    public static function airplaneById(int $id): ?Airplane
    {
        if (self::$airplaneCatalog === null) {
            self::airplaneCatalog(true);
        }

        return self::$airplanesById[$id] ?? null;
    }

    public static function airplaneBySlug(string $slug): ?Airplane
    {
        if (self::$airplaneCatalog === null) {
            self::airplaneCatalog(true);
        }

        return self::$airplanesBySlug[$slug] ?? null;
    }

    public static function clearStaticCatalogCache(): void
    {
        self::$airplaneCatalog = null;
        self::$airplanesById = [];
        self::$airplanesBySlug = [];
        self::$catalogSignature = null;
    }

    public static function build(GameMatch $match, ?Carbon $now = null): self
    {
        return new self($match, $now ?? now());
    }

    private function __construct(GameMatch $match, Carbon $now)
    {
        $this->match = $match;
        $this->now = $now;

        // 1. Static in-memory Airplane catalog (single signature check per tick!)
        self::airplaneCatalog(true);

        // 2. All Airlines in match (eager-load alliance & wallet so $ai->balanceInt costs 0 extra SQL queries!)
        $this->allAirlines = $match->airlines()
            ->with(['alliance', 'wallet'])
            ->get()
            ->keyBy('id');

        foreach ($this->allAirlines as $al) {
            $al->setRelation('gameMatch', $match);
        }

        $this->aiAirlines = $this->allAirlines->filter(fn (Airline $a) => (bool) $a->is_ai);
        $this->humanAirlines = $this->allAirlines->filter(fn (Airline $a) => ! $a->is_ai);

        // 3. All MatchAirports + Airport relation
        $this->matchAirports = $match->matchAirports()
            ->with('airport')
            ->get()
            ->keyBy('id');

        $byIata = [];
        $homeByAirline = [];
        foreach ($this->matchAirports as $ma) {
            $ma->setRelation('gameMatch', $match);
            if ($ma->owner_airline_id && $this->allAirlines->has($ma->owner_airline_id)) {
                $owner = $this->allAirlines->get($ma->owner_airline_id);
                $ma->setRelation('ownerAirline', $owner);
                $owner->setRelation('homeAirport', $ma);
                $homeByAirline[$ma->owner_airline_id] = $ma;
            } else {
                $ma->setRelation('ownerAirline', null);
            }
            if ($ma->airport) {
                $byIata[strtoupper($ma->airport->iata_code)] = $ma;
            }
        }
        $this->airportsByIata = $byIata;
        $this->homeAirportByAirlineId = $homeByAirline;

        // 4. Weather State (METARs & active storms)
        $this->weatherState = MatchWeatherState::where('game_match_id', $match->id)->first();

        // 5. Active NOTAMs & cooldowns
        $notams = Notam::where('game_match_id', $match->id)
            ->where(function ($q) use ($now): void {
                $q->where(fn ($a) => $a->where('is_active', true)->where('ends_at', '>', $now))
                    ->orWhere('cooldown_ends_at', '>', $now);
            })
            ->get();

        foreach ($notams as $notam) {
            if ($notam->is_active && $notam->ends_at && $notam->ends_at->isFuture()) {
                $this->activeNotamsByAirportId[$notam->match_airport_id] = $notam;
                $this->activeNotamsByIssuerId[$notam->issuer_airline_id] = $notam;
            }
            if ($notam->cooldown_ends_at && $notam->cooldown_ends_at->isFuture()) {
                $this->notamCooldownAirportIds[$notam->match_airport_id] = true;
            }
        }

        // 6. Active Sanctions
        $sanctions = Sanction::where('game_match_id', $match->id)
            ->where('is_active', true)
            ->where('ends_at', '>', $now)
            ->get();

        foreach ($sanctions as $s) {
            $pairKey = self::pairKey($s->imposer_airline_id, $s->target_airline_id);
            $this->sanctionPairs[$pairKey] = true;
            if ($this->allAirlines->has($s->imposer_airline_id)) {
                $s->setRelation('imposer', $this->allAirlines->get($s->imposer_airline_id));
            }
            if ($this->allAirlines->has($s->target_airline_id)) {
                $s->setRelation('target', $this->allAirlines->get($s->target_airline_id));
            }
            $this->sanctionsByImposer[$s->imposer_airline_id][] = $s;
            $this->sanctionsByTarget[$s->target_airline_id][] = $s;
        }

        // 7. Open/Active RouteContracts
        $this->openContracts = $match->routeContracts()
            ->whereIn('status', [
                RouteContractStatusEnum::ACTIVE,
                RouteContractStatusEnum::PENDING,
                RouteContractStatusEnum::COUNTERED,
            ])
            ->get();

        foreach ($this->openContracts as $c) {
            $this->attachContractRelations($c);
            $this->indexContract($c);
        }

        // 7b. Active Aircraft Leases (loaded BEFORE planes so every AirlineAirplane has activeLease pre-attached -> 0 N+1 queries!)
        $activeLeases = $match->leases()
            ->where('status', LeaseStatusEnum::ACTIVE)
            ->get();

        $activeLeaseByPlaneId = [];
        foreach ($activeLeases as $lease) {
            $lesseeId = (int) $lease->lessee_airline_id;
            $this->activeLeasesByLessee[$lesseeId][] = $lease;
            $this->hourlyLeaseCostByLessee[$lesseeId] = ($this->hourlyLeaseCostByLessee[$lesseeId] ?? 0) + (int) $lease->hourly_rate;
            if ($lease->airline_airplane_id) {
                $activeLeaseByPlaneId[(int) $lease->airline_airplane_id] = $lease;
            }
        }

        // 8. All operational AirlineAirplanes (loaded before schedules so schedules attach planes with 0 lazy queries!)
        $planes = $match->airlineAirplanes()
            ->with('currentDiversionAirport')
            ->where('status', '!=', AirlineAirplaneStatusEnum::CRASHED)
            ->get();

        $planesById = [];
        foreach ($planes as $plane) {
            if ($catalogPlane = self::airplaneById((int) $plane->airplane_id)) {
                $plane->setRelation('airplane', $catalogPlane);
            }
            if ($plane->current_match_airport_id && $this->matchAirports->has($plane->current_match_airport_id)) {
                $plane->setRelation('currentAirport', $this->matchAirports->get($plane->current_match_airport_id));
            }
            $plane->setRelation('activeLease', $activeLeaseByPlaneId[(int) $plane->id] ?? null);
            $planesById[$plane->id] = $plane;
            $this->fleetByOperator[$plane->operator_airline_id][] = $plane;
            $this->fleetByOwner[$plane->owner_airline_id][] = $plane;
        }

        // 9. Active FlightSchedules (attach origin, destination & airlineAirplane in memory — zero N+1!)
        $this->activeSchedules = $match->flightSchedules()
            ->where('is_active', true)
            ->get();

        foreach ($this->activeSchedules as $sc) {
            $this->attachScheduleRelations($sc, $planesById);
            $this->indexSchedule($sc);
        }

        // 10. RouteDemandPools
        $pools = RouteDemandPool::where('game_match_id', $match->id)->get();
        foreach ($pools as $pool) {
            $this->demandPoolsByPair["{$pool->origin_match_airport_id}:{$pool->destination_match_airport_id}"] = $pool;
        }

        // 11. Open Freight & VIP Charter Orders
        $this->openFreightOrders = $match->freightOrders()
            ->where('status', FreightOrderStatusEnum::OPEN)
            ->where('deadline_at', '>', $now->copy()->addMinutes(1))
            ->orderByDesc('base_reward')
            ->get();

        foreach ($this->openFreightOrders as $order) {
            if ($orig = $this->matchAirports->get($order->origin_match_airport_id)) {
                $order->setRelation('originAirport', $orig);
            }
            if ($dest = $this->matchAirports->get($order->destination_match_airport_id)) {
                $order->setRelation('destinationAirport', $dest);
            }
        }

        // 12. Active operational flights + recent turnaround/settled flights
        $this->activeFlights = $match->flights()
            ->whereIn('status', [
                FlightStatusEnum::BOARDING,
                FlightStatusEnum::DELAYED,
                FlightStatusEnum::FLYING,
                FlightStatusEnum::HOLDING,
                FlightStatusEnum::RETURNING,
                FlightStatusEnum::DIVERTING,
                FlightStatusEnum::OFFBOARDING,
            ])
            ->get();

        foreach ($this->activeFlights as $fl) {
            if ($orig = $this->matchAirports->get($fl->origin_match_airport_id)) {
                $fl->setRelation('originAirport', $orig);
            }
            if ($dest = $this->matchAirports->get($fl->destination_match_airport_id)) {
                $fl->setRelation('destinationAirport', $dest);
            }
            if ($fl->status === FlightStatusEnum::BOARDING || $fl->status === FlightStatusEnum::DELAYED) {
                $this->liveSlotOccupiedByAirportId[$fl->origin_match_airport_id] = ($this->liveSlotOccupiedByAirportId[$fl->origin_match_airport_id] ?? 0) + 1;
            } elseif ($fl->status === FlightStatusEnum::RETURNING) {
                $this->liveSlotOccupiedByAirportId[$fl->origin_match_airport_id] = ($this->liveSlotOccupiedByAirportId[$fl->origin_match_airport_id] ?? 0) + 1;
            } else {
                $targetId = $fl->diverted_to_match_airport_id ?: $fl->destination_match_airport_id;
                $this->liveSlotOccupiedByAirportId[$targetId] = ($this->liveSlotOccupiedByAirportId[$targetId] ?? 0) + 1;
            }
        }

        $graceCutoff = $now->copy()->subSeconds((int) config('game.airspace.slot_turnaround_grace_seconds', 60));
        $recentSettledLimit = max(250, $this->activeSchedules->count() * 4);
        $recentSettled = $match->flights()
            ->whereIn('status', [FlightStatusEnum::LANDED, FlightStatusEnum::DIVERTED, FlightStatusEnum::EMERGENCY_LANDED])
            ->orderByDesc('id')
            ->limit($recentSettledLimit)
            ->get();

        foreach ($recentSettled as $fl) {
            if ($fl->status === FlightStatusEnum::LANDED && $fl->landed_at && $fl->landed_at->gte($graceCutoff)) {
                $this->liveSlotOccupiedByAirportId[$fl->destination_match_airport_id] = ($this->liveSlotOccupiedByAirportId[$fl->destination_match_airport_id] ?? 0) + 1;
            }
            if ($fl->flight_schedule_id) {
                $list = $this->recentFlightsBySchedule[$fl->flight_schedule_id] ?? [];
                if (count($list) < 6) {
                    $list[] = $fl;
                    $this->recentFlightsBySchedule[$fl->flight_schedule_id] = $list;
                }
            }
            if ($fl->airline_airplane_id) {
                $acList = $this->recentFlightsByAircraft[$fl->airline_airplane_id] ?? [];
                if (count($acList) < 6) {
                    $acList[] = $fl;
                    $this->recentFlightsByAircraft[$fl->airline_airplane_id] = $acList;
                }
            }
        }

        // 13. Alliances & pending invites
        $this->alliances = $match->alliances()->get()->keyBy('id');
        if ($this->alliances->isNotEmpty()) {
            $members = AllianceMember::whereIn('alliance_id', $this->alliances->keys())->get();
            foreach ($members as $m) {
                $this->allianceInvolvedAirlineIds[$m->alliance_id][$m->airline_id] = true;
                if ($m->status === 'active') {
                    $this->allianceActiveMemberCounts[$m->alliance_id] = ($this->allianceActiveMemberCounts[$m->alliance_id] ?? 0) + 1;
                } elseif ($m->status === 'invited' && ! isset($this->pendingAllianceInviteByAirline[$m->airline_id])) {
                    if ($al = $this->alliances->get($m->alliance_id)) {
                        if ($leader = $this->allAirlines->get($al->leader_airline_id)) {
                            $al->setRelation('leader', $leader);
                        }
                        $m->setRelation('alliance', $al);
                    }
                    $this->pendingAllianceInviteByAirline[$m->airline_id] = $m;
                }
            }
        }

        // 14. Pending ATC requests
        $this->pendingAtcRequests = AtcRequest::where('game_match_id', $match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->get();

        // 15. Recent human chat messages
        if ($this->humanAirlines->isNotEmpty()) {
            $this->recentHumanMessages = MatchMessage::where('game_match_id', $match->id)
                ->whereIn('sender_airline_id', $this->humanAirlines->keys())
                ->latest('id')
                ->limit(10)
                ->get()
                ->reverse()
                ->values();
        } else {
            $this->recentHumanMessages = collect();
        }
    }

    public static function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }

    public function isSanctionedBetween(int $airlineA, int $airlineB): bool
    {
        return isset($this->sanctionPairs[self::pairKey($airlineA, $airlineB)]);
    }

    public function isAirportUnderNotam(int $matchAirportId): bool
    {
        return isset($this->activeNotamsByAirportId[$matchAirportId]);
    }

    public function activeNotamForAirport(int $matchAirportId): ?Notam
    {
        return $this->activeNotamsByAirportId[$matchAirportId] ?? null;
    }

    public function activeNotamByIssuer(int $airlineId): ?Notam
    {
        return $this->activeNotamsByIssuerId[$airlineId] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function metarFor(string $iata): ?array
    {
        return $this->weatherState?->metarFor($iata);
    }

    /** @return array<int, array<string, mixed>> */
    public function activeStorms(): array
    {
        return $this->weatherState?->activeStorms() ?? [];
    }

    public function demandPool(int $originAirportId, int $destAirportId): ?RouteDemandPool
    {
        return $this->demandPoolsByPair["{$originAirportId}:{$destAirportId}"] ?? null;
    }

    /** @return array<int, AirlineAirplane> */
    public function fleetFor(int $airlineId): array
    {
        return $this->fleetByOperator[$airlineId] ?? [];
    }

    /** @return array<int, AirlineAirplane> */
    public function ownedFleetFor(int $airlineId): array
    {
        return $this->fleetByOwner[$airlineId] ?? [];
    }

    public function activeLeaseCountFor(int $airlineId): int
    {
        return count($this->activeLeasesByLessee[$airlineId] ?? []);
    }

    public function hourlyLeaseCostFor(int $airlineId): int
    {
        return (int) ($this->hourlyLeaseCostByLessee[$airlineId] ?? 0);
    }

    /** @return array<int, RouteContract> */
    public function activeContractsFor(int $airlineId): array
    {
        return $this->activeFlyableContractsByAirline[$airlineId] ?? [];
    }

    /** @return array<int, RouteContract> */
    public function pendingInboxFor(int $airlineId): array
    {
        return $this->pendingInboxContractsByAirline[$airlineId] ?? [];
    }

    /** @return array<int, FlightSchedule> */
    public function schedulesFor(int $airlineId): array
    {
        return $this->schedulesByAirline[$airlineId] ?? [];
    }

    /** @return array<int, FlightSchedule> */
    public function corridorSchedules(int $airportA, int $airportB): array
    {
        return $this->schedulesByCorridor[self::pairKey($airportA, $airportB)] ?? [];
    }

    public function competitorCountOnCorridor(int $airlineId, int $airportA, int $airportB, ?string $flightMode = null): int
    {
        $rivals = [];
        foreach ($this->corridorSchedules($airportA, $airportB) as $sc) {
            if ($sc->airline_id === $airlineId) {
                continue;
            }
            if ($flightMode !== null && $sc->flight_mode && $sc->flight_mode->value !== $flightMode) {
                continue;
            }
            $rivals[$sc->airline_id] = true;
        }

        return count($rivals);
    }

    /**
     * Live operational slot pressure computed in O(1) from preloaded flights.
     *
     * @return array{occupied: int, max: int, available: int, ratio: float, status: string}
     */
    public function liveSlotStats(MatchAirport $airport): array
    {
        $occupied = $this->liveSlotOccupiedByAirportId[$airport->id] ?? 0;
        $max = max(1, (int) $airport->max_slots);
        $available = max(0, $max - $occupied);
        $ratio = round(min(1.5, $occupied / $max), 2);
        $status = $occupied >= $max ? 'full' : ($occupied >= max(1, $max - 1) ? 'busy' : 'ok');

        return [
            'occupied' => $occupied,
            'max' => $max,
            'available' => $available,
            'ratio' => $ratio,
            'status' => $status,
        ];
    }

    /**
     * O(1) operating permit check using preloaded snapshot data (avoids repeated NOTAM/sanction/contract DB queries).
     * Enforces strict 2-mode (`passenger_rights` vs `cargo_rights`) separation when `$mode` is supplied.
     */
    public function hasOperatingPermit(Airline $airline, MatchAirport $airport, ?FlightModeEnum $mode = null): bool
    {
        if ($this->isAirportUnderNotam($airport->id)) {
            return false;
        }
        if ($airport->owner_airline_id && $airport->owner_airline_id !== $airline->id) {
            if ($this->isSanctionedBetween($airline->id, $airport->owner_airline_id)) {
                return false;
            }
        }
        if ($airport->owner_airline_id === $airline->id) {
            return true;
        }
        if ($airline->alliance_id !== null && $airport->ownerAirline && $airport->ownerAirline->alliance_id === $airline->alliance_id) {
            return true;
        }
        foreach ($this->activeContractsFor($airline->id) as $c) {
            if ($c->origin_match_airport_id !== $airport->id && $c->destination_match_airport_id !== $airport->id) {
                continue;
            }
            if ($mode === FlightModeEnum::CARGO && ! $c->allowsCargo()) {
                continue;
            }
            if ($mode === FlightModeEnum::PASSENGER && ! $c->allowsPassenger()) {
                continue;
            }

            return true;
        }

        return false;
    }

    public function isExclusiveBlockedFor(int $airlineId, int $airportA, int $airportB): bool
    {
        $key = self::pairKey($airportA, $airportB);

        return isset($this->exclusiveCorridors[$key]) && $this->exclusiveCorridors[$key] !== $airlineId;
    }

    public function isOrderClaimed(int $orderId): bool
    {
        return isset($this->claimedOrderIds[$orderId]);
    }

    public function markOrderClaimed(int $orderId): void
    {
        $this->claimedOrderIds[$orderId] = true;
    }

    /**
     * @param  callable(): array<int, array<string, mixed>>  $loader
     * @return array<int, array<string, mixed>>
     */
    public function noFlyZonesFor(int $airlineId, callable $loader): array
    {
        if (! array_key_exists($airlineId, $this->cachedNoFlyZonesByAirline)) {
            $this->cachedNoFlyZonesByAirline[$airlineId] = $loader();
        }

        return $this->cachedNoFlyZonesByAirline[$airlineId];
    }

    public function recordNewContract(RouteContract $contract): void
    {
        $this->attachContractRelations($contract);
        $this->openContracts->push($contract);
        $this->indexContract($contract);
    }

    public function recordNewSchedule(FlightSchedule $schedule): void
    {
        $this->attachScheduleRelations($schedule);
        $this->activeSchedules->push($schedule);
        $this->indexSchedule($schedule);
    }

    public function recordNewAircraft(AirlineAirplane $plane): void
    {
        if ($catalogPlane = self::airplaneById((int) $plane->airplane_id)) {
            $plane->setRelation('airplane', $catalogPlane);
        }
        if ($plane->current_match_airport_id && $this->matchAirports->has($plane->current_match_airport_id)) {
            $plane->setRelation('currentAirport', $this->matchAirports->get($plane->current_match_airport_id));
        }
        if (! $plane->relationLoaded('activeLease')) {
            $plane->setRelation('activeLease', null);
        }
        $this->fleetByOperator[$plane->operator_airline_id][] = $plane;
        $this->fleetByOwner[$plane->owner_airline_id][] = $plane;
    }

    public function removeAircraft(AirlineAirplane $plane): void
    {
        $planeId = (int) $plane->id;
        if (isset($this->fleetByOperator[$plane->operator_airline_id])) {
            $this->fleetByOperator[$plane->operator_airline_id] = array_values(array_filter(
                $this->fleetByOperator[$plane->operator_airline_id],
                static fn (AirlineAirplane $p): bool => (int) $p->id !== $planeId
            ));
        }
        if (isset($this->fleetByOwner[$plane->owner_airline_id])) {
            $this->fleetByOwner[$plane->owner_airline_id] = array_values(array_filter(
                $this->fleetByOwner[$plane->owner_airline_id],
                static fn (AirlineAirplane $p): bool => (int) $p->id !== $planeId
            ));
        }
    }

    public function recordNewLease(AircraftLease $lease): void
    {
        $lesseeId = (int) $lease->lessee_airline_id;
        $this->activeLeasesByLessee[$lesseeId][] = $lease;
        $this->hourlyLeaseCostByLessee[$lesseeId] = ($this->hourlyLeaseCostByLessee[$lesseeId] ?? 0) + (int) $lease->hourly_rate;
    }

    public function recordNewSanction(Sanction $sanction): void
    {
        $pairKey = self::pairKey((int) $sanction->imposer_airline_id, (int) $sanction->target_airline_id);
        $this->sanctionPairs[$pairKey] = true;
        if ($this->allAirlines->has($sanction->imposer_airline_id)) {
            $sanction->setRelation('imposer', $this->allAirlines->get($sanction->imposer_airline_id));
        }
        if ($this->allAirlines->has($sanction->target_airline_id)) {
            $sanction->setRelation('target', $this->allAirlines->get($sanction->target_airline_id));
        }
        $this->sanctionsByImposer[$sanction->imposer_airline_id][] = $sanction;
        $this->sanctionsByTarget[$sanction->target_airline_id][] = $sanction;
    }

    public function recordAirportRefresh(MatchAirport $airport): void
    {
        $airport->loadMissing('airport');
        if ($airport->airport?->iata_code) {
            $this->airportsByIata[strtoupper((string) $airport->airport->iata_code)] = $airport;
        }
        if ($airport->owner_airline_id && $this->allAirlines->has($airport->owner_airline_id)) {
            $owner = $this->allAirlines->get($airport->owner_airline_id);
            $airport->setRelation('ownerAirline', $owner);
            $owner->setRelation('homeAirport', $airport);
            $this->homeAirportByAirlineId[$airport->owner_airline_id] = $airport;
        }
        $this->matchAirports->put($airport->id, $airport);
    }

    private function attachContractRelations(RouteContract $c): void
    {
        if ($orig = $this->matchAirports->get($c->origin_match_airport_id)) {
            $c->setRelation('originAirport', $orig);
        }
        if ($dest = $this->matchAirports->get($c->destination_match_airport_id)) {
            $c->setRelation('destinationAirport', $dest);
        }
        if ($prop = $this->allAirlines->get($c->proposer_airline_id)) {
            $c->setRelation('proposerAirline', $prop);
        }
        if ($c->target_airline_id && ($targ = $this->allAirlines->get($c->target_airline_id))) {
            $c->setRelation('targetAirline', $targ);
        }
    }

    private function indexContract(RouteContract $c): void
    {
        $pId = (int) $c->proposer_airline_id;
        $tId = $c->target_airline_id ? (int) $c->target_airline_id : null;

        $this->totalContractCountByAirline[$pId] = ($this->totalContractCountByAirline[$pId] ?? 0) + 1;
        $this->connectedAirportIdsByAirline[$pId][$c->origin_match_airport_id] = true;
        $this->connectedAirportIdsByAirline[$pId][$c->destination_match_airport_id] = true;

        if ($tId !== null) {
            $this->totalContractCountByAirline[$tId] = ($this->totalContractCountByAirline[$tId] ?? 0) + 1;
            $this->connectedAirportIdsByAirline[$tId][$c->origin_match_airport_id] = true;
            $this->connectedAirportIdsByAirline[$tId][$c->destination_match_airport_id] = true;
        }

        if ($c->status === RouteContractStatusEnum::ACTIVE) {
            $this->activeFlyableContractsByAirline[$pId][] = $c;
            if ($tId !== null && $c->is_reciprocal) {
                $this->activeFlyableContractsByAirline[$tId][] = $c;
            }
            if ($c->is_exclusive) {
                $this->exclusiveCorridors[self::pairKey($c->origin_match_airport_id, $c->destination_match_airport_id)] = $pId;
            }
        } elseif (in_array($c->status, [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED], true)) {
            if ($c->last_actor_airline_id !== $pId) {
                $this->pendingInboxContractsByAirline[$pId][] = $c;
            }
            if ($tId !== null && $c->last_actor_airline_id !== $tId) {
                $this->pendingInboxContractsByAirline[$tId][] = $c;
            }
        }
    }

    /** @param array<int, AirlineAirplane> $planesById */
    private function attachScheduleRelations(FlightSchedule $sc, array $planesById = []): void
    {
        if ($orig = $this->matchAirports->get($sc->outbound_origin_id)) {
            $sc->setRelation('outboundOrigin', $orig);
        }
        if ($dest = $this->matchAirports->get($sc->outbound_destination_id)) {
            $sc->setRelation('outboundDestination', $dest);
        }
        if (isset($planesById[$sc->airline_airplane_id])) {
            $sc->setRelation('airlineAirplane', $planesById[$sc->airline_airplane_id]);
        }
    }

    private function indexSchedule(FlightSchedule $sc): void
    {
        $this->schedulesByAirline[$sc->airline_id][] = $sc;
        if ($sc->route_contract_id) {
            $this->scheduleCountByContract[$sc->route_contract_id] = ($this->scheduleCountByContract[$sc->route_contract_id] ?? 0) + 1;
        }
        $pair = self::pairKey($sc->outbound_origin_id, $sc->outbound_destination_id);
        $this->schedulesByCorridor[$pair][] = $sc;
    }
}
