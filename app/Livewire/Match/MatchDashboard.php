<?php

namespace App\Livewire\Match;

use App\Enums\AtcRequestStatusEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\MatchStatusEnum;
use App\Enums\RouteContractStatusEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\AtcRequest;
use App\Models\GameMatch;
use App\Models\Notam;
use App\Services\FinanceLedgerService;
use App\Services\GameTickEngine;
use App\Services\MatchAwardsService;
use App\Services\MatchLifecycleService;
use App\Services\NotamService;
use App\Services\RadarSnapshotService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class MatchDashboard extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    public array $initialSnapshot = [];

    // NOTAM Bulletin & Quick Control Modal
    public bool $notamModalOpen = false;

    public int $notamDuration = 15;

    public string $notamReasonCode = 'military_exercise';

    public string $notamNotes = '';

    public function mount(GameMatch $match, RadarSnapshotService $radar): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
        $this->initialSnapshot = $radar->buildSnapshot($match, $this->airline);
    }

    public function triggerSimulationStep(GameTickEngine $engine, RadarSnapshotService $radar): void
    {
        try {
            $engine->fastForwardMatch($this->match, 15);
            $this->match->refresh();
            $this->airline->refresh();
            $this->initialSnapshot = $radar->buildSnapshot($this->match, $this->airline);
            $this->dispatch('radar-refresh-now');
            $this->notifySuccess('۱۵ دقیقه زمان بازی و پروازها با موفقیت پیش رفت.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function togglePause(GameTickEngine $engine): void
    {
        if (! $this->match->isSingleplayer()) {
            return;
        }
        $this->match = $engine->togglePause($this->match);
        $this->dispatch('radar-refresh-now');
        $this->notifyInfo($this->match->is_paused ? 'بازی تک‌نفره متوقف (Pause) شد.' : 'بازی تک‌نفره ادامه یافت.');
    }

    public function setSpeed(float|int $multiplier, GameTickEngine $engine): void
    {
        if (! $this->match->isSingleplayer()) {
            return;
        }
        $this->match = $engine->setSpeedMultiplier($this->match, (float) $multiplier);
        $this->dispatch('radar-refresh-now');
        $this->notifyInfo("سرعت بازی روی {$this->match->effectiveSpeedLabel()} تنظیم شد.");
    }

    public function finishSingleplayerEarly(MatchLifecycleService $lifecycle): void
    {
        if (! $this->match->isSingleplayer() || $this->match->status !== MatchStatusEnum::ACTIVE) {
            return;
        }
        try {
            $this->match = $lifecycle->finishMatch($this->match);
            $this->notifySuccess('مسابقه تک‌نفره پایان یافت و نتایج نهایی ثبت شد!');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function openNotamModal(): void
    {
        $this->clearModalError();
        $this->resetErrorBag();
        $this->notamModalOpen = true;
    }

    public function closeNotamModal(): void
    {
        $this->notamModalOpen = false;
        $this->clearModalError();
        $this->resetErrorBag();
    }

    public function issueQuickNotam(NotamService $notams, RadarSnapshotService $radar): void
    {
        $validated = $this->validate([
            'notamDuration' => ['required', 'integer', 'in:15,30,60'],
            'notamReasonCode' => ['required', 'string', 'max:40'],
            'notamNotes' => ['nullable', 'string', 'max:280'],
        ]);

        try {
            $notam = $notams->issueNotam(
                $this->airline->fresh(),
                (int) $validated['notamDuration'],
                (string) $validated['notamReasonCode'],
                $validated['notamNotes'] ?: null,
            );
            $this->notamNotes = '';
            $this->airline->refresh();
            $this->initialSnapshot = $radar->buildSnapshot($this->match, $this->airline);
            $this->dispatch('radar-refresh-now');
            $this->notifySuccess("نوتام {$notam->notam_code} صادر شد و کل حریم هوایی کشور شما بسته شد ({$notam->affected_flights_count} پرواز تغییر مسیر/بازگشت دادند).");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function cancelActiveNotam(int $notamId, NotamService $notams, RadarSnapshotService $radar): void
    {
        try {
            $notam = Notam::where('game_match_id', $this->match->id)->findOrFail($notamId);
            $notams->cancelNotam($this->airline->fresh(), $notam);
            $this->airline->refresh();
            $this->initialSnapshot = $radar->buildSnapshot($this->match, $this->airline);
            $this->dispatch('radar-refresh-now');
            $this->notifySuccess("نوتام {$notam->notam_code} لغو شد و حریم هوایی شما مجدداً بازگشایی گردید.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: $this->notamModalOpen);
        }
    }

    public function render(FinanceLedgerService $finance, GameTickEngine $tickEngine, MatchAwardsService $awardsService, NotamService $notams): View
    {
        $tickEngine->tickIfDue($this->match, 10);
        $this->match->refresh();
        $this->airline->refresh();
        $equity = $finance->calculateAssetEquity($this->airline);
        $isFinished = $this->match->status === MatchStatusEnum::FINISHED;
        $endgameSummary = $isFinished ? $awardsService->buildMatchSummary($this->match) : null;

        $recentEvents = $this->match->events()
            ->latest()
            ->limit(10)
            ->get();

        $pendingDealsCount = $this->match->routeContracts()
            ->whereIn('status', [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED])
            ->where(function ($q): void {
                $q->where('proposer_airline_id', $this->airline->id)
                    ->orWhere('target_airline_id', $this->airline->id);
            })
            ->where('last_actor_airline_id', '!=', $this->airline->id)
            ->count();

        $activeStatuses = [
            FlightStatusEnum::BOARDING,
            FlightStatusEnum::DELAYED,
            FlightStatusEnum::FLYING,
            FlightStatusEnum::HOLDING,
            FlightStatusEnum::RETURNING,
            FlightStatusEnum::DIVERTING,
            FlightStatusEnum::OFFBOARDING,
        ];

        $activeFlightsCount = $this->match->flights()
            ->whereIn('status', $activeStatuses)
            ->count();

        $myActiveFlightsCount = $this->match->flights()
            ->where('airline_id', $this->airline->id)
            ->whereIn('status', $activeStatuses)
            ->count();

        $ownedHubIds = $this->match->matchAirports()
            ->where('owner_airline_id', $this->airline->id)
            ->pluck('id')
            ->all();

        $pendingTowerCount = AtcRequest::where('game_match_id', $this->match->id)
            ->where('status', AtcRequestStatusEnum::PENDING)
            ->where(function ($q) use ($ownedHubIds): void {
                $q->where('responder_airline_id', $this->airline->id);
                if (! empty($ownedHubIds)) {
                    $q->orWhereIn('target_match_airport_id', $ownedHubIds);
                }
            })
            ->count();

        $activeNotamsList = $this->match->notams()
            ->with(['issuerAirline', 'matchAirport.airport'])
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->latest('id')
            ->get();

        $myNotamQuote = $notams->quoteIssueNotam($this->airline, (int) $this->notamDuration);
        $myCancelQuote = $myNotamQuote['active_notam']
            ? $notams->quoteCancelNotam($this->airline, $myNotamQuote['active_notam'])
            : null;

        $topAirlines = $this->match->airlines()
            ->with('user')
            ->orderBy('rank_cached')
            ->limit(5)
            ->get();

        $emergencyTypes = array_map(static fn (EmergencyTypeEnum $e): array => [
            'value' => $e->value,
            'label_fa' => $e->labelFa(),
            'icao_call' => $e->icaoCall(),
            'is_mayday' => $e->isMayday(),
            'passenger_only' => $e->passengerOnly(),
        ], EmergencyTypeEnum::cases());

        return view('livewire.match.match-dashboard', [
            'equity' => $equity,
            'recentEvents' => $recentEvents,
            'pendingDealsCount' => $pendingDealsCount,
            'pendingTowerCount' => $pendingTowerCount,
            'activeFlightsCount' => $activeFlightsCount,
            'myActiveFlightsCount' => $myActiveFlightsCount,
            'activeNotamsList' => $activeNotamsList,
            'myNotamQuote' => $myNotamQuote,
            'myCancelQuote' => $myCancelQuote,
            'notamReasons' => config('game.notam.reason_presets', []),
            'speedOptions' => config('game.game_speed_options', [
                ['label' => '1x (واقعی)', 'speed_x' => 1, 'multiplier' => 0.0167],
                ['label' => '10x', 'speed_x' => 10, 'multiplier' => 0.1667],
                ['label' => '30x', 'speed_x' => 30, 'multiplier' => 0.5000],
                ['label' => '60x', 'speed_x' => 60, 'multiplier' => 1.0000],
                ['label' => '120x', 'speed_x' => 120, 'multiplier' => 2.0000],
                ['label' => '240x', 'speed_x' => 240, 'multiplier' => 4.0000],
            ]),
            'emergencyTypes' => $emergencyTypes,
            'topAirlines' => $topAirlines,
            'isFinished' => $isFinished,
            'endgameSummary' => $endgameSummary,
        ])->layoutData([
            'match' => $this->match,
            'title' => $isFinished ? "نتایج نهایی و سکوی قهرمانی — {$this->match->name}" : "رادار زنده — {$this->match->name}",
        ]);
    }
}
