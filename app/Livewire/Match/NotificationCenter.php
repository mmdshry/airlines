<?php

namespace App\Livewire\Match;

use App\Enums\AtcRequestStatusEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airline;
use App\Models\AllianceMember;
use App\Models\AtcRequest;
use App\Models\GameMatch;
use App\Models\Notam;
use App\Models\Sanction;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

class NotificationCenter extends Component
{
    public GameMatch $match;

    public ?Airline $airline = null;

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()?->airlineForMatch($match);
    }

    #[On('chat-read')]
    public function refreshCounts(): void
    {
        $this->airline?->refresh();
    }

    public function render(): View
    {
        if (! $this->airline) {
            return view('livewire.match.notification-center', [
                'pendingDeals' => 0,
                'pendingInvites' => 0,
                'incomingSanctions' => 0,
                'activeNotams' => 0,
                'pendingTowerRequests' => collect(),
                'activeEmergencies' => collect(),
                'unreadMessages' => 0,
                'alertBadgeCount' => 0,
                'hasCriticalAlert' => false,
                'recentEvents' => collect(),
            ]);
        }

        $this->airline->refresh();
        $myId = $this->airline->id;

        $ownedHubIds = $this->match->matchAirports()
            ->where('owner_airline_id', $myId)
            ->pluck('id')
            ->all();

        $pendingTowerRequests = AtcRequest::where('game_match_id', $this->match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->where(function ($q) use ($myId, $ownedHubIds): void {
                $q->where('responder_airline_id', $myId);
                if (! empty($ownedHubIds)) {
                    $q->orWhereIn('target_match_airport_id', $ownedHubIds);
                }
            })
            ->with(['flight:id,flight_number', 'targetMatchAirport.airport:id,iata_code'])
            ->orderByDesc('priority')
            ->limit(5)
            ->get();

        $activeEmergencies = $this->match->flights()
            ->with(['originAirport.airport:id,iata_code', 'destinationAirport.airport:id,iata_code', 'divertedToDiversionAirport:id,iata_code', 'divertedToMatchAirport.airport:id,iata_code'])
            ->whereIn('status', [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING, FlightStatusEnum::DIVERTING, FlightStatusEnum::RETURNING])
            ->whereNotNull('emergency_type')
            ->where(function ($q) use ($myId, $ownedHubIds): void {
                $q->where('airline_id', $myId);
                if (! empty($ownedHubIds)) {
                    $q->orWhereIn('diverted_to_match_airport_id', $ownedHubIds);
                }
            })
            ->latest('emergency_started_at')
            ->limit(5)
            ->get();

        $pendingDeals = $this->match->routeContracts()
            ->whereIn('status', [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED])
            ->where(fn ($q) => $q->where('proposer_airline_id', $myId)->orWhere('target_airline_id', $myId))
            ->where('last_actor_airline_id', '!=', $myId)
            ->count();

        $pendingInvites = AllianceMember::where('airline_id', $myId)
            ->where('status', 'invited')
            ->count();

        $incomingSanctions = Sanction::where('game_match_id', $this->match->id)
            ->where('target_airline_id', $myId)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->count();

        $activeNotams = Notam::where('game_match_id', $this->match->id)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->count();

        $lastRead = $this->airline->last_chat_read_at ?? $this->airline->created_at;
        $unreadMessages = $this->match->messages()
            ->where('sender_airline_id', '!=', $myId)
            ->where(fn ($q) => $q->whereNull('recipient_airline_id')->orWhere('recipient_airline_id', $myId))
            ->where('created_at', '>', $lastRead)
            ->count();

        $recentEvents = $this->match->events()
            ->where(fn ($q) => $q->whereNull('airline_id')->orWhere('airline_id', $myId))
            ->latest()
            ->limit(6)
            ->get();

        $towerCount = $pendingTowerRequests->count();
        $emergencyCount = $activeEmergencies->count();

        return view('livewire.match.notification-center', [
            'pendingDeals' => $pendingDeals,
            'pendingInvites' => $pendingInvites,
            'incomingSanctions' => $incomingSanctions,
            'activeNotams' => $activeNotams,
            'pendingTowerRequests' => $pendingTowerRequests,
            'activeEmergencies' => $activeEmergencies,
            'unreadMessages' => $unreadMessages,
            'alertBadgeCount' => $pendingDeals + $pendingInvites + $incomingSanctions + $activeNotams + $towerCount + $emergencyCount,
            'hasCriticalAlert' => ($towerCount > 0 || $emergencyCount > 0),
            'recentEvents' => $recentEvents,
        ]);
    }
}
