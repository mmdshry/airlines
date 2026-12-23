<?php

namespace App\Livewire\Matches;

use App\Enums\MatchStatusEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\GameMatch;
use App\Services\MatchLifecycleService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class MatchLobbyRoom extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public ?int $selectedAirportId = null;

    public string $customAirlineName = '';

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
    }

    public function selectCountry(int $airportId): void
    {
        $this->selectedAirportId = $airportId;
        $this->resetErrorBag('selectedAirportId');
    }

    public function join(MatchLifecycleService $lifecycle): void
    {
        $this->validate([
            'customAirlineName' => 'nullable|string|max:80',
        ]);

        if (! $this->selectedAirportId) {
            $msg = 'لطفاً ابتدا یکی از کشورهای آزاد را از فهرست بالا انتخاب کنید.';
            $this->addError('selectedAirportId', $msg);
            $this->notifyError($msg);

            return;
        }

        try {
            $lifecycle->joinMatch($this->match, auth()->user(), $this->selectedAirportId, trim($this->customAirlineName) ?: null);
            $cashStr = '$'.number_format((int) ($this->match->starting_cash ?: config('game.starting_cash', 50_000_000)));
            $this->notifySuccess("ایرلاین شما با سرمایه {$cashStr} و ۱ فروند Boeing 737-700 آماده پرواز است!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function startNow(MatchLifecycleService $lifecycle): mixed
    {
        if ($this->match->created_by_user_id !== auth()->id() && ! auth()->user()->isAdmin()) {
            $this->notifyError('فقط سازنده اتاق یا ادمین می‌تواند مسابقه را شروع کند.');

            return null;
        }

        try {
            $lifecycle->startMatch($this->match, allowSinglePlayerDemo: true);
            $this->notifySuccess('مسابقه آغاز شد! به رادار زنده خوش آمدید.', flashForRedirect: true);

            return $this->redirect(route('match.dashboard', $this->match), navigate: true);
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());

            return null;
        }
    }

    public function render(): View
    {
        $this->match->refresh();
        $myAirline = auth()->user()->airlineForMatch($this->match);

        $matchAirports = $this->match->matchAirports()
            ->with(['airport', 'ownerAirline.user'])
            ->get();

        return view('livewire.matches.match-lobby-room', [
            'myAirline' => $myAirline,
            'matchAirports' => $matchAirports,
            'canStart' => $this->match->status === MatchStatusEnum::LOBBY
                && ($this->match->created_by_user_id === auth()->id() || auth()->user()->isAdmin())
                && $this->match->airlines()->count() >= 1,
        ])->layoutData(['title' => "لابی اتاق — {$this->match->name}"]);
    }
}
