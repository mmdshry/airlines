<?php

namespace App\Livewire\Matches;

use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\MatchLifecycleService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class MatchLobbyIndex extends Component
{
    use HasGameFeedback;

    public string $newName = '';

    public string $newType = 'private';

    public int|string $newDurationDays = 4;

    public int|string $newMaxPlayers = 8;

    public string $inviteCode = '';

    public function createRoom(MatchLifecycleService $lifecycle): mixed
    {
        $validated = $this->validate([
            'newName' => 'required|string|min:3|max:80',
            'newType' => 'required|in:private,public_scheduled',
            'newDurationDays' => 'required|integer|in:2,4,7',
            'newMaxPlayers' => 'required|integer|min:2|max:20',
        ]);

        try {
            $match = $lifecycle->createMatch(
                creator: auth()->user(),
                name: trim($validated['newName']),
                type: MatchTypeEnum::from($validated['newType']),
                durationDays: (int) $validated['newDurationDays'],
                maxPlayers: (int) $validated['newMaxPlayers'],
                scheduledStartAt: $validated['newType'] === 'public_scheduled' ? now()->addHours(1) : null,
            );

            $this->notifySuccess(
                "اتاق مسابقه «{$match->name}» ساخته شد! اکنون کشور و فرودگاه خود را انتخاب کنید.",
                flashForRedirect: true
            );

            return $this->redirect(route('matches.lobby', $match), navigate: true);
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());

            return null;
        }
    }

    public function joinByCode(): mixed
    {
        $code = strtoupper(trim($this->inviteCode));
        if ($code === '') {
            $msg = 'لطفاً کد دعوت اتاق مسابقه را وارد کنید.';
            $this->addError('inviteCode', $msg);
            $this->notifyError($msg);

            return null;
        }

        $match = GameMatch::where('invite_code', $code)->first();

        if (! $match) {
            $msg = 'کد دعوت وارد شده معتبر نیست یا اتاقی با این کد وجود ندارد.';
            $this->addError('inviteCode', $msg);
            $this->notifyError($msg);

            return null;
        }

        return $this->redirect(route('matches.lobby', $match), navigate: true);
    }

    public function render(): View
    {
        $user = auth()->user();

        $myAirlines = $user->airlines()
            ->with(['gameMatch', 'homeAirport.airport'])
            ->latest()
            ->get();

        $openMatches = GameMatch::withCount('airlines')
            ->where('status', MatchStatusEnum::LOBBY)
            ->where('type', MatchTypeEnum::PUBLIC_SCHEDULED)
            ->latest()
            ->get();

        $topPlayers = User::where('is_bot', false)
            ->orderByDesc('elo_rating')
            ->limit(10)
            ->get();

        return view('livewire.matches.match-lobby-index', [
            'myAirlines' => $myAirlines,
            'openMatches' => $openMatches,
            'topPlayers' => $topPlayers,
        ])->layoutData(['title' => 'لابی مسابقات | ایرلاینز کامند']);
    }
}
