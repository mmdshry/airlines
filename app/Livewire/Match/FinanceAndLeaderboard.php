<?php

namespace App\Livewire\Match;

use App\Enums\FlightStatusEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Services\FinanceLedgerService;
use App\Services\GameTickEngine;
use App\Services\RouteAnalyticsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class FinanceAndLeaderboard extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    public int|string|null $loanAmount = 2_000_000;

    public int|string|null $repayAmount = 1_000_000;

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);
    }

    public function borrowLoan(FinanceLedgerService $finance): void
    {
        $validated = $this->validate([
            'loanAmount' => ['required', 'integer', 'min:50000'],
        ], [
            'loanAmount.required' => 'لطفاً مبلغ وام درخواستی را وارد کنید.',
            'loanAmount.min' => 'حداقل مبلغ وام اضطراری ۵۰٬۰۰۰ دلار است.',
        ]);

        try {
            $amount = (int) $validated['loanAmount'];
            $finance->takeEmergencyLoan($this->airline->fresh(), $amount);
            $this->notifySuccess('وام اضطراری به مبلغ $'.number_format($amount).' با نرخ ۷.۵٪ سالانه (APR) به کیف پول ایرلاین واریز شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function repayLoan(FinanceLedgerService $finance): void
    {
        $validated = $this->validate([
            'repayAmount' => ['required', 'integer', 'min:10000'],
        ], [
            'repayAmount.required' => 'لطفاً مبلغ بازپرداخت را وارد کنید.',
            'repayAmount.min' => 'حداقل مبلغ بازپرداخت ۱۰٬۰۰۰ دلار است.',
        ]);

        try {
            $finance->repayLoan($this->airline->fresh(), (int) $validated['repayAmount']);
            $this->notifySuccess('بازپرداخت وام با موفقیت ثبت شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(FinanceLedgerService $finance, GameTickEngine $tickEngine, RouteAnalyticsService $analytics): View
    {
        $tickEngine->tickIfDue($this->match, 10);
        $this->match->refresh();
        $this->airline->refresh();
        $equity = $finance->calculateAssetEquity($this->airline);
        $maxLoanCap = (int) round(($equity['fleet_value'] + $equity['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
        $availableLoan = max(0, $maxLoanCap - $equity['loan_balance']);

        $settledFlights = $this->match->flights()
            ->where('airline_id', $this->airline->id)
            ->whereIn('status', [
                FlightStatusEnum::LANDED,
                FlightStatusEnum::DIVERTED,
                FlightStatusEnum::EMERGENCY_LANDED,
                FlightStatusEnum::RETURNED,
                FlightStatusEnum::INCIDENT,
            ])
            ->get([
                'passenger_revenue',
                'vip_revenue',
                'cargo_revenue',
                'fuel_cost',
                'landing_fee_cost',
                'pax_terminal_fee_cost',
                'cargo_handling_fee_cost',
                'overflight_nav_fee_cost',
                'catering_handling_cost',
                'gate_parking_fee_cost',
                'crew_cost',
                'maintenance_reserve_cost',
                'insurance_cost',
                'emergency_diversion_cost',
                'transit_fee_cost',
            ]);

        $revenueSplit = [
            'passenger_revenue' => (int) $settledFlights->sum('passenger_revenue'),
            'vip_revenue' => (int) $settledFlights->sum('vip_revenue'),
            'cargo_revenue' => (int) $settledFlights->sum('cargo_revenue'),
        ];

        $costBreakdown = [
            'سوخت پروازی (Fuel)' => (int) $settledFlights->sum('fuel_cost'),
            'عوارض فرود (MTOW Landing)' => (int) $settledFlights->sum('landing_fee_cost'),
            'عوارض ترمینال مسافر (Pax Terminal)' => (int) $settledFlights->sum('pax_terminal_fee_cost'),
            'هندلینگ پایانه بار (Cargo Handling)' => (int) $settledFlights->sum('cargo_handling_fee_cost'),
            'عوارض ناوبری عبوری (FIR Nav)' => (int) $settledFlights->sum('overflight_nav_fee_cost'),
            'کترینگ و خدمات کابین (Catering)' => (int) $settledFlights->sum('catering_handling_cost'),
            'پارکینگ گیت و اپرون (Gate Parking)' => (int) $settledFlights->sum('gate_parking_fee_cost'),
            'خدمه پروازی و کابین (Crew)' => (int) $settledFlights->sum('crew_cost'),
            'ذخیره تعمیرات + بیمه پرواز' => (int) $settledFlights->sum('maintenance_reserve_cost') + (int) $settledFlights->sum('insurance_cost'),
            'هزینه فرود اضطراری (Emergency Diversion)' => (int) $settledFlights->sum('emergency_diversion_cost'),
        ];

        $transactions = $this->airline->transactions()
            ->latest()
            ->limit(40)
            ->get();

        $leaderboard = $this->match->airlines()
            ->with(['user', 'homeAirport.airport', 'alliance'])
            ->withCount('operatedAirplanes')
            ->orderBy('rank_cached')
            ->get();

        $annualAprPct = round((float) config('game.finance.emergency_loan_annual_interest_rate', 0.075) * 100, 1);
        $monthlyAprPct = round((float) config('game.finance.emergency_loan_monthly_interest_rate', 0.00625) * 100, 3);

        return view('livewire.match.finance-and-leaderboard', [
            'equity' => $equity,
            'availableLoan' => $availableLoan,
            'annualAprPct' => $annualAprPct,
            'monthlyAprPct' => $monthlyAprPct,
            'revenueSplit' => $revenueSplit,
            'costBreakdown' => $costBreakdown,
            'transactions' => $transactions,
            'leaderboard' => $leaderboard,
            'routeAnalytics' => $analytics->buildAirlineAnalytics($this->match, $this->airline),
        ])->layoutData([
            'match' => $this->match,
            'title' => "دفتر کل مالی، تفکیک درآمد و رتبه‌بندی — {$this->match->name}",
        ]);
    }
}
