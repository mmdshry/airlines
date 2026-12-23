<?php

namespace App\Livewire\Match;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Flight;
use App\Models\FlightSchedule;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\RouteContract;
use App\Services\DemandAndCompetitionEngine;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\RouteAnalyticsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class FlightOperations extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    public int|string|null $selectedContractId = null;

    public int|string|null $selectedAircraftId = null;

    public float|int|string|null $ecoPrice = 200;

    public float|int|string|null $bizPrice = 550;

    public float|int|string|null $vipPrice = 1400;

    public float|int|string|null $genCargoRate = 1.6;

    public float|int|string|null $expCargoRate = 3.8;

    public int $fuelReservePct = 15;

    /** @var array<int, int|string> */
    public array $diversionTargetHubByAircraft = [];

    // Inline schedule pricing editor
    public ?int $editingScheduleId = null;

    public string $editMode = 'passenger'; // passenger | cargo

    public string $editTier = 'regular'; // regular | vip | cargo

    public float|int|string|null $editEco = 0;

    public float|int|string|null $editBiz = 0;

    public float|int|string|null $editVip = 0;

    public float|int|string|null $editGenCargo = 0;

    public float|int|string|null $editExpCargo = 0;

    public int $editFuelReservePct = 15;

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
        $this->fuelReservePct = (int) config('game.fuel.default_reserve_pct', 15);
    }

    public function updatedSelectedContractId(GeoCalculator $geo): void
    {
        if (! $this->selectedContractId) {
            return;
        }
        $contract = RouteContract::with(['originAirport.airport', 'destinationAirport.airport'])->find((int) $this->selectedContractId);
        if (! $contract) {
            return;
        }
        $dist = $geo->distanceKm($contract->originAirport->airport, $contract->destinationAirport->airport);
        $ref = $geo->referencePrices($dist);
        $this->ecoPrice = $ref['economy'];
        $this->bizPrice = $ref['business'];
        $this->vipPrice = $ref['vip'];
        $this->genCargoRate = $ref['general_cargo'];
        $this->expCargoRate = $ref['express_cargo'];
    }

    public function createSchedule(FlightOperationsService $ops): void
    {
        $validated = $this->validate([
            'selectedContractId' => ['required', 'integer'],
            'selectedAircraftId' => ['required', 'integer'],
            'ecoPrice' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'bizPrice' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'vipPrice' => ['nullable', 'numeric', 'min:0', 'max:250000'],
            'genCargoRate' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'expCargoRate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'fuelReservePct' => ['required', 'integer', 'in:10,15,25'],
        ], [
            'selectedContractId.required' => 'لطفاً ابتدا یک قرارداد مسیر فعال را انتخاب کنید.',
            'selectedAircraftId.required' => 'لطفاً یک هواپیمای آماده (Idle) انتخاب کنید.',
        ]);

        try {
            $contract = RouteContract::findOrFail((int) $validated['selectedContractId']);
            $aircraft = AirlineAirplane::with('airplane')->findOrFail((int) $validated['selectedAircraftId']);
            $mode = $aircraft->effectiveFlightMode();
            $tier = $aircraft->effectiveSubMode();

            $eco = ($mode === FlightModeEnum::PASSENGER && $tier === FlightSubModeEnum::REGULAR) ? (float) ($validated['ecoPrice'] ?? 0) : 0.0;
            $biz = ($mode === FlightModeEnum::PASSENGER && $tier === FlightSubModeEnum::REGULAR) ? (float) ($validated['bizPrice'] ?? 0) : 0.0;
            $vip = ($mode === FlightModeEnum::PASSENGER) ? (float) ($validated['vipPrice'] ?? 0) : 0.0;
            $gen = ($mode === FlightModeEnum::CARGO) ? (float) ($validated['genCargoRate'] ?? 0) : 0.0;
            $exp = ($mode === FlightModeEnum::CARGO) ? (float) ($validated['expCargoRate'] ?? 0) : 0.0;

            $ops->createRecurringSchedule(
                $this->airline->fresh(),
                $contract,
                $aircraft,
                $eco,
                $biz,
                $vip,
                $gen,
                $exp,
                (int) $validated['fuelReservePct'],
            );
            $this->selectedAircraftId = null;
            $this->notifySuccess('خط پروازی خودکار رفت‌وبرگشت با موفقیت راه‌اندازی شد! پرواز اول ظرف چند ثانیه آماده می‌شود.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function startEditSchedule(int $scheduleId): void
    {
        $s = FlightSchedule::with('airlineAirplane.airplane')->findOrFail($scheduleId);
        $this->clearModalError();
        $this->resetErrorBag();
        $this->editingScheduleId = $s->id;
        $this->editMode = ($s->airlineAirplane?->effectiveFlightMode() ?? ($s->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER))->value;
        $this->editTier = ($s->airlineAirplane?->effectiveSubMode() ?? ($s->isCargo() ? FlightSubModeEnum::CARGO : ($s->isVip() ? FlightSubModeEnum::VIP : FlightSubModeEnum::REGULAR)))->value;
        $this->editEco = $s->eco_price;
        $this->editBiz = $s->biz_price;
        $this->editVip = $s->vip_price;
        $this->editGenCargo = $s->general_cargo_rate_per_kg;
        $this->editExpCargo = $s->express_cargo_rate_per_kg;
        $this->editFuelReservePct = (int) ($s->fuel_reserve_pct ?: config('game.fuel.default_reserve_pct', 15));
    }

    public function closeEditSchedule(): void
    {
        $this->editingScheduleId = null;
        $this->clearModalError();
        $this->resetErrorBag();
    }

    public function saveSchedulePricing(FlightOperationsService $ops): void
    {
        $validated = $this->validate([
            'editEco' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'editBiz' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'editVip' => ['nullable', 'numeric', 'min:0', 'max:250000'],
            'editGenCargo' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'editExpCargo' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'editFuelReservePct' => ['required', 'integer', 'in:10,15,25'],
        ]);

        try {
            $s = FlightSchedule::findOrFail($this->editingScheduleId);
            $ops->updateSchedulePricing(
                $this->airline->fresh(),
                $s,
                (float) ($validated['editEco'] ?? 0),
                (float) ($validated['editBiz'] ?? 0),
                (float) ($validated['editVip'] ?? 0),
                (float) ($validated['editGenCargo'] ?? 0),
                (float) ($validated['editExpCargo'] ?? 0),
                (int) $validated['editFuelReservePct'],
            );
            $this->closeEditSchedule();
            $this->notifySuccess('نرخ عملیات این خط پروازی به‌روزرسانی شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function stopSchedule(int $scheduleId, FlightOperationsService $ops): void
    {
        try {
            $s = FlightSchedule::findOrFail($scheduleId);
            $ops->stopSchedule($this->airline->fresh(), $s);
            $this->notifySuccess('خط پروازی متوقف شد و هواپیما آزاد گردید.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function delayFlight(int $flightId, FlightOperationsService $ops): void
    {
        try {
            $flight = Flight::findOrFail($flightId);
            $ops->delayFlight($this->airline->fresh(), $flight, 30, 'تأخیر عملیاتی توسط مرکز کنترل ایرلاین');
            $this->notifySuccess("پرواز {$flight->flight_number} به مدت ۳۰ دقیقه بازی به تعویق افتاد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function cancelFlight(int $flightId, FlightOperationsService $ops): void
    {
        try {
            $flight = Flight::findOrFail($flightId);
            $ops->cancelFlight($this->airline->fresh(), $flight, 'لغو دستی توسط ایرلاین');
            $this->notifySuccess("پرواز {$flight->flight_number} لغو شد و خسارت مسافران کسر گردید.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function quickFerryToRoute(int $aircraftId, int $destAirportId, FlightOperationsService $ops): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $dest = MatchAirport::findOrFail($destAirportId);
            $flight = $ops->dispatchFerryFlight($this->airline->fresh(), $aircraft, $dest);
            $this->selectedAircraftId = null;
            $this->notifySuccess("پرواز انتقال خالی {$flight->flight_number} به سمت {$dest->airport->city_fa} ({$dest->airport->iata_code}) اعزام شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function dispatchFerryFromDiversion(int $aircraftId, FlightOperationsService $ops): void
    {
        try {
            $freshAirline = $this->airline->fresh();
            $aircraft = AirlineAirplane::with(['currentDiversionAirport', 'currentAirport.airport'])->findOrFail($aircraftId);
            $targetId = (int) ($this->diversionTargetHubByAircraft[$aircraftId] ?? 0);
            $targetHub = $targetId > 0
                ? MatchAirport::where('game_match_id', $this->match->id)->with('airport')->findOrFail($targetId)
                : $freshAirline->homeAirport()->with('airport')->firstOrFail();

            $flight = $ops->dispatchFerryFromDiversion($freshAirline, $aircraft, $targetHub);
            unset($this->diversionTargetHubByAircraft[$aircraftId]);
            $this->notifySuccess("پرواز Ferry بازگشت {$flight->flight_number} از فرودگاه جایگزین به مقصد {$targetHub->airport->city_fa} ({$targetHub->airport->iata_code}) روی رادار اعزام شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(
        DemandAndCompetitionEngine $competition,
        GameTickEngine $tickEngine,
        RouteAnalyticsService $analytics,
        FlightOperationsService $ops,
    ): View {
        $tickEngine->tickIfDue($this->match, 10);
        $this->match->refresh();
        $this->airline->refresh();

        $activeContracts = $this->match->routeContracts()
            ->with(['originAirport.airport', 'destinationAirport.airport'])
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->where(function ($q): void {
                $q->where('proposer_airline_id', $this->airline->id)
                    ->orWhere(fn ($r) => $r->where('target_airline_id', $this->airline->id)->where('is_reciprocal', true));
            })
            ->get();

        $idleAircraft = AirlineAirplane::with(['airplane', 'currentAirport.airport', 'activeLease'])
            ->where('game_match_id', $this->match->id)
            ->where('operator_airline_id', $this->airline->id)
            ->where('status', AirlineAirplaneStatusEnum::IDLE)
            ->get();

        $divertedGroundedAircraft = AirlineAirplane::with(['airplane', 'currentAirport.airport', 'currentDiversionAirport'])
            ->where('game_match_id', $this->match->id)
            ->where('operator_airline_id', $this->airline->id)
            ->where(function ($q): void {
                $q->where('status', AirlineAirplaneStatusEnum::DIVERTED_GROUNDED)
                    ->orWhereNotNull('current_diversion_airport_id');
            })
            ->get();

        $permittedHubs = $divertedGroundedAircraft->isNotEmpty()
            ? $ops->permittedAirportsForAirline($this->match, $this->airline)
            : collect();

        $preview = null;
        $selectedContract = null;
        $selectedOrigin = null;
        $selectedDestination = null;
        $destSlotStats = null;
        $aircraftNeedsFerry = false;
        $selectedAircraftModel = null;
        $selectedMode = null; // 'passenger' | 'cargo'
        $selectedTier = null; // 'regular' | 'vip' | 'cargo'
        $contractModeMismatch = false;

        if ($this->selectedContractId) {
            $selectedContract = $activeContracts->firstWhere('id', (int) $this->selectedContractId);
            if ($selectedContract) {
                $selectedOrigin = $selectedContract->proposer_airline_id === $this->airline->id ? $selectedContract->originAirport : $selectedContract->destinationAirport;
                $selectedDestination = $selectedContract->proposer_airline_id === $this->airline->id ? $selectedContract->destinationAirport : $selectedContract->originAirport;
                $destSlotStats = $ops->liveOperationalSlotStats($selectedDestination);
            }
        }

        if ($this->selectedAircraftId) {
            $selectedAircraftModel = $idleAircraft->firstWhere('id', (int) $this->selectedAircraftId);
            if ($selectedAircraftModel) {
                $modeEnum = $selectedAircraftModel->effectiveFlightMode();
                $tierEnum = $selectedAircraftModel->effectiveSubMode();
                $selectedMode = $modeEnum->value;
                $selectedTier = $tierEnum->value;

                if ($selectedContract && $selectedOrigin && $selectedDestination) {
                    $contractModeMismatch = ! $selectedContract->allowsFlightMode($modeEnum);
                    $aircraftNeedsFerry = ! in_array($selectedAircraftModel->current_match_airport_id, [$selectedOrigin->id, $selectedDestination->id], true);
                    $preview = $competition->previewScheduleEconomics(
                        match: $this->match,
                        airline: $this->airline,
                        aircraft: $selectedAircraftModel,
                        origin: $selectedOrigin,
                        destination: $selectedDestination,
                        pricing: [
                            'eco_price' => max(0.0, (float) ($this->ecoPrice ?: 0)),
                            'biz_price' => max(0.0, (float) ($this->bizPrice ?: 0)),
                            'vip_price' => max(0.0, (float) ($this->vipPrice ?: 0)),
                            'general_cargo_rate' => max(0.0, (float) ($this->genCargoRate ?: 0)),
                            'express_cargo_rate' => max(0.0, (float) ($this->expCargoRate ?: 0)),
                        ],
                        contract: $selectedContract,
                    );
                }
            }
        }

        $mySchedules = $this->airline->flightSchedules()
            ->with(['routeContract', 'airlineAirplane.airplane', 'outboundOrigin.airport', 'outboundDestination.airport'])
            ->where('is_active', true)
            ->latest()
            ->get();

        $recentFlights = $this->match->flights()
            ->with(['airline', 'airlineAirplane.airplane', 'originAirport.airport', 'destinationAirport.airport', 'divertedToDiversionAirport', 'divertedToMatchAirport.airport'])
            ->latest()
            ->limit(25)
            ->get();

        return view('livewire.match.flight-operations', [
            'activeContracts' => $activeContracts,
            'idleAircraft' => $idleAircraft,
            'divertedGroundedAircraft' => $divertedGroundedAircraft,
            'permittedHubs' => $permittedHubs,
            'selectedContract' => $selectedContract,
            'selectedOrigin' => $selectedOrigin,
            'selectedDestination' => $selectedDestination,
            'destSlotStats' => $destSlotStats,
            'aircraftNeedsFerry' => $aircraftNeedsFerry,
            'selectedAircraftModel' => $selectedAircraftModel,
            'selectedMode' => $selectedMode,
            'selectedTier' => $selectedTier,
            'contractModeMismatch' => $contractModeMismatch,
            'preview' => $preview,
            'mySchedules' => $mySchedules,
            'recentFlights' => $recentFlights,
            'routeAnalytics' => $analytics->buildAirlineAnalytics($this->match, $this->airline),
        ])->layoutData([
            'match' => $this->match,
            'title' => "خطوط پروازی و عملیات ۲حالته — {$this->match->name}",
        ]);
    }
}
