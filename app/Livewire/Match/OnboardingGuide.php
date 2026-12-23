<?php

namespace App\Livewire\Match;

use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Services\OnboardingMissionService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

class OnboardingGuide extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public ?Airline $airline = null;

    public bool $drawerOpen = false;

    public string $currentRouteName = '';

    public function mount(GameMatch $match, OnboardingMissionService $missions): void
    {
        $this->match = $match;
        $user = auth()->user();
        $this->airline = $user?->airlineForMatch($match);
        $this->currentRouteName = (string) (request()->route()?->getName() ?? '');

        if ($user && $this->airline && $this->currentRouteName === 'match.finance') {
            $missions->markStepVisited($user, 'diplomacy_finance');
        }
    }

    public function toggleDrawer(): void
    {
        $this->drawerOpen = ! $this->drawerOpen;
    }

    public function closeDrawer(): void
    {
        $this->drawerOpen = false;
    }

    public function markVisited(string $key, OnboardingMissionService $missions): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $missions->markStepVisited($user, $key);
        $status = $missions->evaluate($user->fresh(), $this->match, $this->airline);
        $this->dispatch('onboarding-progress-updated', completed: $status['completed_count'], total: $status['total_count']);
    }

    public function dismissTour(OnboardingMissionService $missions): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $missions->dismiss($user);
        $this->drawerOpen = false;
        $this->dispatch('tour-spotlight-stop');
        $this->notifyInfo('راهنمای مأموریت‌ها مخفی شد. هر زمان خواستید از دکمه آکادمی در نوار بالا دوباره بازش کنید.');
    }

    public function resetTour(OnboardingMissionService $missions): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $missions->reset($user);
        $status = $missions->evaluate($user->fresh(), $this->match, $this->airline);
        $this->drawerOpen = true;
        $this->dispatch('onboarding-progress-updated', completed: $status['completed_count'], total: $status['total_count']);
        $this->notifySuccess('تور آموزشی ۱۰ مأموریتی از نو شروع شد!');
    }

    public function render(OnboardingMissionService $missions): View
    {
        $user = auth()->user();
        $status = $user
            ? $missions->evaluate($user, $this->match, $this->airline)
            : [
                'missions' => [],
                'completed_count' => 0,
                'total_count' => 10,
                'percent' => 0,
                'is_complete' => false,
                'is_dismissed' => true,
                'next_mission' => null,
            ];

        $hasAcademyRoute = Route::has('academy.index');
        $enrichedMissions = array_map(function (array $m) use ($hasAcademyRoute): array {
            $routeName = (string) $m['route_name'];
            $m['url'] = Route::has($routeName) ? route($routeName, $this->match) : route('match.dashboard', $this->match);
            $m['academy_url'] = $hasAcademyRoute
                ? route('academy.index', ['chapter' => $m['academy_chapter']])
                : url('/academy/'.$m['academy_chapter']);
            $m['is_on_current_page'] = $this->currentRouteName === $routeName;

            return $m;
        }, $status['missions']);

        $status['missions'] = $enrichedMissions;
        if ($status['next_mission'] !== null) {
            $nextKey = $status['next_mission']['key'];
            foreach ($enrichedMissions as $em) {
                if ($em['key'] === $nextKey) {
                    $status['next_mission'] = $em;
                    break;
                }
            }
        }

        return view('livewire.match.onboarding-guide', [
            'status' => $status,
            'academyHomeUrl' => $hasAcademyRoute ? route('academy.index') : url('/academy'),
        ]);
    }
}
