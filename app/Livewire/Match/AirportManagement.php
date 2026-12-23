<?php

namespace App\Livewire\Match;

use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\Notam;
use App\Services\AirportUpgradeService;
use App\Services\NotamService;
use App\Services\WeatherAndWindService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class AirportManagement extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    public int|string|null $landingFeePerTon = 14;

    public int|string|null $paxTerminalFee = 28;

    public int|string|null $cargoHandlingFee = 95;

    public int|string|null $transitFeePerPax = 28;

    // NOTAM Airspace Control Center
    public int $notamDuration = 15;

    public string $notamReasonCode = 'military_exercise';

    public string $notamNotes = '';

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
        $home = $this->airline->homeAirport;
        if ($home) {
            $this->landingFeePerTon = (int) ($home->default_landing_fee_per_ton ?: config('game.airport_fees.landing_fee_per_ton.default', 14));
            $this->paxTerminalFee = (int) ($home->pax_terminal_fee ?: config('game.airport_fees.pax_terminal_fee_per_pax.default', 28));
            $this->cargoHandlingFee = (int) ($home->cargo_handling_fee ?: config('game.airport_fees.cargo_handling_fee_per_ton.default', 95));
            $this->transitFeePerPax = (int) ($home->default_transit_fee_per_pax ?: config('game.neutral_airport.transit_fee_per_pax', 28));
        }
    }

    public function upgrade(string $module, AirportUpgradeService $service): void
    {
        try {
            $home = $this->airline->homeAirport()->firstOrFail();
            $service->upgradeModule($this->airline->fresh(), $home, $module);
            $this->notifySuccess('ارتقای ماژول فرودگاه با موفقیت انجام شد! ظرفیت، سیستم ناوبری و ارزش دارایی هاب شما افزایش یافت.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function saveTariffs(AirportUpgradeService $service): void
    {
        $g = config('game.guardrails');
        $validated = $this->validate([
            'landingFeePerTon' => ['required', 'integer', 'min:'.($g['landing_fee_min_per_ton'] ?? 8), 'max:'.($g['landing_fee_max_per_ton'] ?? 32)],
            'paxTerminalFee' => ['required', 'integer', 'min:'.($g['pax_terminal_fee_min'] ?? 12), 'max:'.($g['pax_terminal_fee_max'] ?? 65)],
            'cargoHandlingFee' => ['required', 'integer', 'min:'.($g['cargo_handling_fee_min'] ?? 50), 'max:'.($g['cargo_handling_fee_max'] ?? 190)],
            'transitFeePerPax' => ['required', 'integer', 'min:'.($g['transit_fee_min_per_pax'] ?? 12), 'max:'.($g['transit_fee_max_per_pax'] ?? 65)],
        ]);

        try {
            $home = $this->airline->homeAirport()->firstOrFail();
            $service->updateTariffs($this->airline->fresh(), $home, [
                'landing_fee_per_ton' => (int) $validated['landingFeePerTon'],
                'pax_terminal_fee' => (int) $validated['paxTerminalFee'],
                'cargo_handling_fee' => (int) $validated['cargoHandlingFee'],
                'transit_fee_per_pax' => (int) $validated['transitFeePerPax'],
            ]);
            $this->notifySuccess('تعرفه‌های واقعی فرودگاه شما (MTOW، ترمینال مسافر، هندلینگ بار و ترانزیت) به‌روزرسانی شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function issueNotam(NotamService $notams): void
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
            $this->notifySuccess("نوتام {$notam->notam_code} صادر شد؛ حریم هوایی کشور شما بسته شد و {$notam->affected_flights_count} پرواز تغییر مسیر دادند.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function cancelNotam(int $notamId, NotamService $notams): void
    {
        try {
            $notam = Notam::where('game_match_id', $this->match->id)->findOrFail($notamId);
            $notams->cancelNotam($this->airline->fresh(), $notam);
            $this->notifySuccess("نوتام {$notam->notam_code} لغو شد و حریم هوایی شما بازگشایی گردید.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(NotamService $notams, WeatherAndWindService $weather): View
    {
        $this->airline->refresh();
        /** @var MatchAirport $home */
        $home = $this->airline->homeAirport()->with('airport')->firstOrFail();

        $metar = $weather->getHubMetar($this->match, $home->airport->iata_code);

        $airportIncome = $this->airline->transactions()
            ->where('amount', '>', 0)
            ->latest()
            ->limit(150)
            ->get()
            ->filter(fn ($tx) => in_array($tx->meta['category'] ?? '', [
                'airport_landing_fee',
                'pax_terminal_fee',
                'cargo_handling_fee',
                'gate_parking_fee',
                'airport_service_fee',
                'transit_hub_fee',
                'contract_upfront',
            ], true));

        $totalHubRevenue = (int) $airportIncome->sum('amount');
        $notamQuote = $notams->quoteIssueNotam($this->airline, (int) $this->notamDuration);
        $cancelQuote = $notamQuote['active_notam']
            ? $notams->quoteCancelNotam($this->airline, $notamQuote['active_notam'])
            : null;
        $recentNotams = $home->notams()->latest('id')->limit(6)->get();

        return view('livewire.match.airport-management', [
            'home' => $home,
            'metar' => $metar,
            'modulesConfig' => config('game.airport_modules'),
            'guardrails' => config('game.guardrails'),
            'totalHubRevenue' => $totalHubRevenue,
            'recentAirportTx' => $airportIncome->take(12),
            'cashBalance' => $this->airline->balanceInt,
            'notamQuote' => $notamQuote,
            'cancelQuote' => $cancelQuote,
            'notamReasons' => config('game.notam.reason_presets', []),
            'recentNotams' => $recentNotams,
        ])->layoutData([
            'match' => $this->match,
            'title' => "مدیریت فرودگاه، MRO و تعرفه‌های واقعی — {$home->airport->city_fa}",
        ]);
    }
}
