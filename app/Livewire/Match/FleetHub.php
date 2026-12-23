<?php

namespace App\Livewire\Match;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\LeaseStatusEnum;
use App\Enums\LeaseTypeEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\AircraftLease;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Services\AirspaceRoutingService;
use App\Services\FleetManagementService;
use App\Services\FlightOperationsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class FleetHub extends Component
{
    use HasGameFeedback;
    use WithPagination;

    public GameMatch $match;

    public Airline $airline;

    public string $tab = 'my_fleet'; // my_fleet | showroom | classic_used | leases

    // Showroom / Classic Filters
    public string $search = '';

    public string $categoryFilter = '';

    public string $manufacturerFilter = '';

    public int $minRange = 0;

    public int $maxRunwayM = 5000;

    public string $sortBy = 'purchase_price';

    public string $selectedCabinLayout = 'balanced'; // lcc | balanced | luxury | all_vip

    public string $marketLeaseType = 'dry'; // dry | wet

    /** @var array<int> */
    public array $compareIds = [];

    // Sell / Lease / Ferry modal state per aircraft
    public ?int $actionAircraftId = null;

    public string $actionMode = ''; // sell | lease | ferry

    public int|string|null $ferryDestAirportId = null;

    public int|string|null $askingPrice = 0;

    public string $leaseType = 'dry';

    public int|string|null $leaseHourlyRate = 500;

    public int|string|null $leaseDays = 30;

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function updatedManufacturerFilter(): void
    {
        $this->resetPage();
    }

    public function updatedMinRange(): void
    {
        $this->resetPage();
    }

    public function updatedMaxRunwayM(): void
    {
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->resetPage();
    }

    public function updatedLeaseType(FleetManagementService $fleet): void
    {
        if (! $this->actionAircraftId || $this->actionMode !== 'lease') {
            return;
        }
        $aircraft = AirlineAirplane::with('airplane')->find($this->actionAircraftId);
        if (! $aircraft) {
            return;
        }
        $lt = LeaseTypeEnum::tryFrom($this->leaseType) ?? LeaseTypeEnum::DRY;
        $terms = $fleet->calculateLeaseTerms($aircraft->depreciatedValue(), $lt);
        $this->leaseHourlyRate = $terms['hourly_rate'];
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->categoryFilter = '';
        $this->manufacturerFilter = '';
        $this->minRange = 0;
        $this->maxRunwayM = 5000;
        $this->sortBy = 'purchase_price';
        $this->resetPage();
    }

    public function toggleCompare(int $airplaneId): void
    {
        if (in_array($airplaneId, $this->compareIds, true)) {
            $this->compareIds = array_values(array_diff($this->compareIds, [$airplaneId]));
        } elseif (count($this->compareIds) < 3) {
            $this->compareIds[] = $airplaneId;
        } else {
            $this->notifyError('حداکثر ۳ هواپیما را می‌توانید همزمان مقایسه کنید.');
        }
    }

    public function clearCompare(): void
    {
        $this->compareIds = [];
    }

    public function buyFromCatalog(int $airplaneId, FleetManagementService $fleet): void
    {
        try {
            $model = Airplane::findOrFail($airplaneId);
            $layout = CabinLayoutEnum::tryFrom($this->selectedCabinLayout) ?? CabinLayoutEnum::BALANCED;
            $plane = $fleet->buyNewOrClassicFromMarket($this->airline->fresh(), $model, $layout);
            $this->notifySuccess("هواپیمای {$model->name} با رجیستر {$plane->callsign} به ناوگان شما اضافه شد!");
            $this->tab = 'my_fleet';
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function leaseFromMarket(int $airplaneId, string $leaseType, FleetManagementService $fleet): void
    {
        try {
            $model = Airplane::findOrFail($airplaneId);
            $layout = CabinLayoutEnum::tryFrom($this->selectedCabinLayout) ?? CabinLayoutEnum::BALANCED;
            $lt = LeaseTypeEnum::tryFrom($leaseType) ?? LeaseTypeEnum::DRY;
            $lease = $fleet->leaseFromMarket($this->airline->fresh(), $model, 30, $layout, $lt);
            $label = $lt === LeaseTypeEnum::WET ? 'اجاره Wet (ACMI)' : 'اجاره Dry';
            $this->notifySuccess("{$label} هواپیمای {$model->name} ({$lease->airlineAirplane->callsign}) با ودیعه ۲ ماهه قابل بازگشت فعال شد!");
            $this->tab = 'my_fleet';
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function retrofit(int $aircraftId, string $layout, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $fleet->retrofitCabin($this->airline->fresh(), $aircraft, CabinLayoutEnum::from($layout));
            $this->notifySuccess("تغییر چیدمان کابین {$aircraft->callsign} به «".CabinLayoutEnum::from($layout)->labelFa().'» در آشیانه آغاز شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function convertToP2f(int $aircraftId, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::with('airplane')->findOrFail($aircraftId);
            $fleet->convertPassengerToFreighter($this->airline->fresh(), $aircraft);
            $this->notifySuccess("تبدیل ساختاری P2F هواپیمای {$aircraft->callsign} ({$aircraft->airplane->name}) به باری خالص در آشیانه MRO آغاز شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function quickFerryFromDiversion(int $aircraftId, FlightOperationsService $ops): void
    {
        try {
            $freshAirline = $this->airline->fresh();
            $aircraft = AirlineAirplane::with('currentDiversionAirport')->findOrFail($aircraftId);
            $homeHub = $freshAirline->homeAirport()->with('airport')->firstOrFail();
            $flight = $ops->dispatchFerryFromDiversion($freshAirline, $aircraft, $homeHub);
            $this->notifySuccess("پرواز Ferry بازگشت {$flight->flight_number} از فرودگاه جایگزین به هاب {$homeHub->airport->iata_code} اعزام شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function maintain(int $aircraftId, string $checkType, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $fleet->startMaintenance($this->airline->fresh(), $aircraft, $checkType);
            $this->notifySuccess("سرویس فنی {$aircraft->callsign} در آشیانه آغاز شد (سلامت پس از تکمیل سرویس بازمی‌گردد).");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function updateAutoMaint(int $aircraftId, int $threshold, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $fleet->updateAutoMaintenance($this->airline->fresh(), $aircraft, $threshold);
            $this->notifySuccess("آستانه سرویس خودکار {$aircraft->callsign} روی {$threshold}% تنظیم شد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function openSellModal(int $aircraftId): void
    {
        $aircraft = AirlineAirplane::with('airplane')->findOrFail($aircraftId);
        $this->clearModalError();
        $this->resetErrorBag();
        $this->actionAircraftId = $aircraftId;
        $this->actionMode = 'sell';
        $this->askingPrice = $aircraft->depreciatedValue();
    }

    public function openLeaseModal(int $aircraftId, FleetManagementService $fleet): void
    {
        $aircraft = AirlineAirplane::with('airplane')->findOrFail($aircraftId);
        $this->clearModalError();
        $this->resetErrorBag();
        $this->actionAircraftId = $aircraftId;
        $this->actionMode = 'lease';
        $this->leaseType = 'dry';
        $terms = $fleet->calculateLeaseTerms($aircraft->depreciatedValue(), LeaseTypeEnum::DRY);
        $this->leaseHourlyRate = $terms['hourly_rate'];
        $this->leaseDays = 30;
    }

    public function openFerryModal(int $aircraftId): void
    {
        $this->clearModalError();
        $this->resetErrorBag();
        $this->actionAircraftId = $aircraftId;
        $this->actionMode = 'ferry';
        $this->ferryDestAirportId = null;
    }

    public function closeActionModal(): void
    {
        $this->actionAircraftId = null;
        $this->actionMode = '';
        $this->ferryDestAirportId = null;
        $this->clearModalError();
        $this->resetErrorBag();
    }

    public function submitFerryFlight(FlightOperationsService $ops): void
    {
        $validated = $this->validate([
            'ferryDestAirportId' => ['required', 'integer'],
        ], [
            'ferryDestAirportId.required' => 'لطفاً فرودگاه مقصد مجاز را برای انتقال خالی انتخاب کنید.',
        ]);

        try {
            $aircraft = AirlineAirplane::findOrFail($this->actionAircraftId);
            $dest = MatchAirport::findOrFail((int) $validated['ferryDestAirportId']);
            $flight = $ops->dispatchFerryFlight($this->airline->fresh(), $aircraft, $dest);
            $this->closeActionModal();
            $this->notifySuccess("پرواز انتقال خالی {$flight->flight_number} به مقصد {$dest->airport->city_fa} ({$dest->airport->iata_code}) روی رادار اعزام شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function submitListForSale(FleetManagementService $fleet): void
    {
        $validated = $this->validate([
            'askingPrice' => ['required', 'integer', 'min:10000'],
        ]);

        try {
            $aircraft = AirlineAirplane::findOrFail($this->actionAircraftId);
            $fleet->listForUsedSale($this->airline->fresh(), $aircraft, (int) $validated['askingPrice']);
            $this->closeActionModal();
            $this->notifySuccess("هواپیمای {$aircraft->callsign} در بازار دست‌دوم بازیکنان آگهی شد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function submitOfferLease(FleetManagementService $fleet): void
    {
        $validated = $this->validate([
            'leaseType' => ['required', 'in:dry,wet'],
            'leaseHourlyRate' => ['required', 'integer', 'min:50', 'max:500000'],
            'leaseDays' => ['required', 'integer', 'min:15', 'max:180'],
        ]);

        try {
            $aircraft = AirlineAirplane::findOrFail($this->actionAircraftId);
            $fleet->offerPlayerLease(
                $this->airline->fresh(),
                $aircraft,
                LeaseTypeEnum::from($validated['leaseType']),
                (int) $validated['leaseHourlyRate'],
                (int) $validated['leaseDays']
            );
            $this->closeActionModal();
            $this->notifySuccess("هواپیمای {$aircraft->callsign} در بازار اجاره بازیکنان آگهی شد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function sellInstant(int $aircraftId, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $proceeds = $fleet->sellInstantToMarket($this->airline->fresh(), $aircraft);
            $this->notifySuccess('هواپیما به صورت فوری به بازار فروخته شد و مبلغ $'.number_format($proceeds).' واریز گردید.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function buyUsedPlayerPlane(int $aircraftId, FleetManagementService $fleet): void
    {
        try {
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $fleet->buyUsedFromPlayer($this->airline->fresh(), $aircraft);
            $this->notifySuccess("هواپیمای دست‌دوم {$aircraft->callsign} با موفقیت خریداری شد!");
            $this->tab = 'my_fleet';
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function acceptLease(int $leaseId, FleetManagementService $fleet): void
    {
        try {
            $lease = AircraftLease::findOrFail($leaseId);
            $fleet->acceptPlayerLease($this->airline->fresh(), $lease);
            $this->notifySuccess('قرارداد اجاره هواپیما فعال شد و هواپیما در اختیار ناوگان شما قرار گرفت!');
            $this->tab = 'my_fleet';
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(FlightOperationsService $ops, AirspaceRoutingService $airspace, FleetManagementService $fleet): View
    {
        $this->airline->refresh();
        $homeHub = $this->airline->homeAirport()->with('airport')->first();

        $myFleet = AirlineAirplane::with(['airplane', 'currentAirport.airport', 'currentDiversionAirport', 'ownerAirline', 'activeSchedule', 'activeLease'])
            ->where('game_match_id', $this->match->id)
            ->where(function ($q): void {
                $q->where('operator_airline_id', $this->airline->id)
                    ->orWhere('owner_airline_id', $this->airline->id);
            })
            ->latest()
            ->get();

        $ferryAircraft = null;
        $ferryDestinations = collect();
        $ferryPreview = null;
        $ferryDestSlotStats = null;
        $leaseModalTerms = null;

        if ($this->actionAircraftId && $this->actionMode === 'ferry') {
            $ferryAircraft = $myFleet->firstWhere('id', $this->actionAircraftId);
            if ($ferryAircraft) {
                $ferryDestinations = $ops->permittedAirportsForAirline($this->match, $this->airline)
                    ->filter(fn (MatchAirport $ma) => $ferryAircraft->isGroundedAtDiversion() || $ma->id !== $ferryAircraft->current_match_airport_id)
                    ->values();

                if ($this->ferryDestAirportId) {
                    $destMa = $ferryDestinations->firstWhere('id', (int) $this->ferryDestAirportId);
                    if ($destMa) {
                        $origCoords = $ferryAircraft->currentDiversionAirport
                            ? ['lat' => (float) $ferryAircraft->currentDiversionAirport->latitude, 'lng' => (float) $ferryAircraft->currentDiversionAirport->longitude]
                            : $ferryAircraft->currentAirport;
                        if ($origCoords) {
                            $ferryPreview = $airspace->planRoute(
                                $this->match,
                                $this->airline,
                                $origCoords,
                                $destMa,
                                $ferryAircraft->airplane
                            );
                            $ferryDestSlotStats = $ops->liveOperationalSlotStats($destMa);
                        }
                    }
                }
            }
        } elseif ($this->actionAircraftId && $this->actionMode === 'lease') {
            $leaseAc = $myFleet->firstWhere('id', $this->actionAircraftId);
            if ($leaseAc) {
                $lt = LeaseTypeEnum::tryFrom($this->leaseType) ?? LeaseTypeEnum::DRY;
                $leaseModalTerms = $fleet->calculateLeaseTerms($leaseAc->depreciatedValue(), $lt);
            }
        }

        $catalogQuery = Airplane::query()
            ->when($this->tab === 'showroom', fn ($q) => $q->where('is_used_market_only', false))
            ->when($this->tab === 'classic_used', fn ($q) => $q->where('is_used_market_only', true))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', "%{$this->search}%")->orWhere('manufacturer', 'like', "%{$this->search}%")))
            ->when($this->categoryFilter !== '', fn ($q) => $q->where('category', $this->categoryFilter))
            ->when($this->manufacturerFilter !== '', fn ($q) => $q->where('manufacturer', $this->manufacturerFilter))
            ->when($this->minRange > 0, fn ($q) => $q->where('range_km', '>=', $this->minRange))
            ->when($this->maxRunwayM < 5000, fn ($q) => $q->where('takeoff_runway_m', '<=', $this->maxRunwayM));

        $orderCol = in_array($this->sortBy, ['purchase_price', 'range_km', 'speed_kmh', 'base_seats', 'cargo_capacity_kg', 'fuel_burn_kg_per_km', 'takeoff_runway_m'], true)
            ? $this->sortBy
            : 'purchase_price';

        $catalogAirplanes = in_array($this->tab, ['showroom', 'classic_used'], true)
            ? $catalogQuery->orderBy($orderCol, in_array($orderCol, ['fuel_burn_kg_per_km', 'purchase_price', 'takeoff_runway_m'], true) ? 'asc' : 'desc')->paginate(12)
            : null;

        $leaseTermsByModel = [];
        if ($catalogAirplanes) {
            foreach ($catalogAirplanes as $ap) {
                $leaseTermsByModel[$ap->id] = [
                    'dry' => $fleet->calculateLeaseTerms((int) $ap->purchase_price, LeaseTypeEnum::DRY),
                    'wet' => $fleet->calculateLeaseTerms((int) $ap->purchase_price, LeaseTypeEnum::WET),
                ];
            }
        }

        $playerUsedPlanes = $this->tab === 'classic_used'
            ? AirlineAirplane::with(['airplane', 'ownerAirline', 'currentAirport.airport'])
                ->where('game_match_id', $this->match->id)
                ->where('status', AirlineAirplaneStatusEnum::FOR_SALE)
                ->get()
            : collect();

        $openLeases = $this->tab === 'leases'
            ? AircraftLease::with(['airlineAirplane.airplane', 'lessorAirline'])
                ->where('game_match_id', $this->match->id)
                ->where('status', LeaseStatusEnum::PENDING)
                ->get()
            : collect();

        $myActiveLeases = $this->tab === 'leases'
            ? AircraftLease::with(['airlineAirplane.airplane', 'lessorAirline', 'lesseeAirline'])
                ->where('game_match_id', $this->match->id)
                ->where('status', LeaseStatusEnum::ACTIVE)
                ->where(fn ($q) => $q->where('lessor_airline_id', $this->airline->id)->orWhere('lessee_airline_id', $this->airline->id))
                ->get()
            : collect();

        $comparedModels = ! empty($this->compareIds)
            ? Airplane::whereIn('id', $this->compareIds)->get()
            : collect();

        $manufacturers = Airplane::select('manufacturer')->distinct()->orderBy('manufacturer')->pluck('manufacturer');
        $totalCatalogCount = Airplane::count();

        return view('livewire.match.fleet-hub', [
            'homeHub' => $homeHub,
            'homeMroLevel' => $homeHub?->effectiveMroLevel() ?? 1,
            'myFleet' => $myFleet,
            'ferryAircraft' => $ferryAircraft,
            'ferryDestinations' => $ferryDestinations,
            'ferryPreview' => $ferryPreview,
            'ferryDestSlotStats' => $ferryDestSlotStats,
            'leaseModalTerms' => $leaseModalTerms,
            'catalogAirplanes' => $catalogAirplanes,
            'leaseTermsByModel' => $leaseTermsByModel,
            'playerUsedPlanes' => $playerUsedPlanes,
            'openLeases' => $openLeases,
            'myActiveLeases' => $myActiveLeases,
            'comparedModels' => $comparedModels,
            'manufacturers' => $manufacturers,
            'totalCatalogCount' => $totalCatalogCount,
            'cashBalance' => $this->airline->balanceInt,
        ])->layoutData([
            'match' => $this->match,
            'title' => "ناوگان، MRO/P2F و فروشگاه {$totalCatalogCount} هواپیما — {$this->match->name}",
        ]);
    }
}
