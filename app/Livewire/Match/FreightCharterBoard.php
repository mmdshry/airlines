<?php

namespace App\Livewire\Match;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class FreightCharterBoard extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    public string $boardTab = 'cargo'; // cargo | vip

    /** @var array<int, int|string> */
    public array $selectedAircraftByOrder = [];

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
    }

    public function setBoardTab(string $tab): void
    {
        $this->boardTab = in_array($tab, ['cargo', 'vip'], true) ? $tab : 'cargo';
    }

    public function dispatchOrder(int $orderId, FlightOperationsService $ops): void
    {
        $aircraftId = (int) ($this->selectedAircraftByOrder[$orderId] ?? 0);
        if ($aircraftId <= 0) {
            $this->notifyError('ابتدا یکی از هواپیماهای واجد شرایط و حاضر در فرودگاه مبدأ را انتخاب کنید.');

            return;
        }

        try {
            $order = FreightOrder::findOrFail($orderId);
            $aircraft = AirlineAirplane::with('airplane')->findOrFail($aircraftId);
            $flight = $ops->claimAndDispatchFreightOrder($this->airline->fresh(), $order, $aircraft);
            unset($this->selectedAircraftByOrder[$orderId]);
            $this->notifySuccess("سفارش شکار شد! پرواز چارتری {$flight->flight_number} آماده اعزام روی رادار است.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function ferryAircraftForOrder(int $orderId, int $aircraftId, FlightOperationsService $ops): void
    {
        try {
            $order = FreightOrder::with('originAirport.airport')->findOrFail($orderId);
            $aircraft = AirlineAirplane::findOrFail($aircraftId);
            $flight = $ops->dispatchFerryFlight($this->airline->fresh(), $aircraft, $order->originAirport);
            $this->notifySuccess("پرواز انتقال خالی {$flight->flight_number} برای رساندن هواپیما به {$order->originAirport->airport->iata_code} اعزام شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(GameTickEngine $tickEngine, FlightOperationsService $ops): View
    {
        $tickEngine->tickIfDue($this->match, 10);
        $this->match->refresh();
        $this->airline->refresh();

        $allIdleAircraft = AirlineAirplane::with(['airplane', 'currentAirport.airport'])
            ->where('game_match_id', $this->match->id)
            ->where('operator_airline_id', $this->airline->id)
            ->where('status', AirlineAirplaneStatusEnum::IDLE)
            ->get();

        // Strict 2-Mode Fleet Split — ZERO mixing between CARGO and VIP aircraft!
        $cargoIdleAircraft = $allIdleAircraft->filter(fn (AirlineAirplane $ac) => $ac->canCarryCargo())->values();
        $vipIdleAircraft = $allIdleAircraft->filter(fn (AirlineAirplane $ac) => $ac->canFlyVipCharter())->values();

        $rawOpenOrders = $this->match->freightOrders()
            ->with(['originAirport.airport', 'originAirport.ownerAirline', 'destinationAirport.airport', 'destinationAirport.ownerAirline'])
            ->where('status', FreightOrderStatusEnum::OPEN)
            ->where('deadline_at', '>', now())
            ->orderByDesc('base_reward')
            ->get();

        $eligibilityByOrder = [];
        $priorityOrder = [
            'ready' => 0,
            'needs_ferry' => 1,
            'no_capable_aircraft' => 2,
            'missing_dest_permit' => 3,
            'missing_origin_permit' => 4,
            'notam_closed' => 5,
            'sanctioned' => 6,
        ];

        foreach ($rawOpenOrders as $order) {
            $pool = $order->isVipCharter() ? $vipIdleAircraft : $cargoIdleAircraft;
            $eligibilityByOrder[$order->id] = $ops->evaluateFreightOrderEligibility($this->match, $this->airline, $order, $pool);
        }

        $sortOrders = fn ($collection) => $collection->sortBy(
            fn (FreightOrder $o) => [$priorityOrder[$eligibilityByOrder[$o->id]['status']] ?? 9, -$o->base_reward]
        )->values();

        // Strict 2-Board Split: CARGO Orders vs VIP Charter Orders
        $cargoOrders = $sortOrders($rawOpenOrders->filter(fn (FreightOrder $o) => $o->isCargo()));
        $vipOrders = $sortOrders($rawOpenOrders->filter(fn (FreightOrder $o) => $o->isVipCharter()));

        $myOrders = $this->match->freightOrders()
            ->with(['originAirport.airport', 'destinationAirport.airport', 'assignedFlight'])
            ->where('claimed_by_airline_id', $this->airline->id)
            ->latest()
            ->limit(15)
            ->get();

        return view('livewire.match.freight-charter-board', [
            'cargoOrders' => $cargoOrders,
            'vipOrders' => $vipOrders,
            'cargoIdleAircraft' => $cargoIdleAircraft,
            'vipIdleAircraft' => $vipIdleAircraft,
            'eligibilityByOrder' => $eligibilityByOrder,
            'myOrders' => $myOrders,
        ])->layoutData([
            'match' => $this->match,
            'title' => "تابلوی مجزای چارتر باری (CARGO) و چارتر VIP — {$this->match->name}",
        ]);
    }
}
