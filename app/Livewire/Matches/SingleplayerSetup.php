<?php

namespace App\Livewire\Matches;

use App\Enums\AiDifficultyEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airport;
use App\Services\SingleplayerMatchService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class SingleplayerSetup extends Component
{
    use HasGameFeedback;

    public ?int $selectedAirportId = null;

    public string $customAirlineName = '';

    public string $matchTitle = '';

    public int|string $aiCount = 5;

    public string $difficultyMode = 'professional'; // amateur | professional | elite | grandmaster | mixed

    public int|string $durationMinutes = 60;

    public float|string $initialSpeedMultiplier = 1.0;

    public string $startPreset = 'standard'; // hardcore | standard | fast_tycoon | aviation_giant | custom

    public int|string $customCash = 55_000_000;

    public string $customFleetProfile = 'standard_737';

    public int|string $customAirportLevel = 1;

    public function mount(): void
    {
        $ika = Airport::where('iata_code', 'IKA')->first() ?? Airport::first();
        $this->selectedAirportId = $ika?->id;
        $standardCash = (int) config('game.singleplayer.presets.standard.starting_cash', 55_000_000);
        $this->customCash = $standardCash;
    }

    public function selectCountry(int $airportId): void
    {
        $this->selectedAirportId = $airportId;
        $this->resetErrorBag('selectedAirportId');
    }

    public function selectPreset(string $presetKey): void
    {
        $this->startPreset = $presetKey;
        $presets = config('game.singleplayer.presets', []);
        if (isset($presets[$presetKey])) {
            $this->customCash = (int) $presets[$presetKey]['starting_cash'];
            $this->customFleetProfile = (string) $presets[$presetKey]['fleet_profile'];
            $this->customAirportLevel = (int) $presets[$presetKey]['airport_level'];
        }
    }

    public function setDuration(int $minutes): void
    {
        $this->durationMinutes = $minutes;
    }

    public function setInitialSpeed(float $multiplier): void
    {
        $this->initialSpeedMultiplier = $multiplier;
    }

    public function startSingleplayer(SingleplayerMatchService $service): mixed
    {
        $maxAi = max(1, Airport::count() - 1);

        $validated = $this->validate([
            'selectedAirportId' => ['required', 'integer', 'exists:airports,id'],
            'customAirlineName' => ['nullable', 'string', 'max:80'],
            'matchTitle' => ['nullable', 'string', 'max:80'],
            'aiCount' => ['required', 'integer', 'min:1', "max:{$maxAi}"],
            'difficultyMode' => ['required', 'in:amateur,professional,elite,grandmaster,mixed'],
            'durationMinutes' => ['required', 'integer', 'min:10', 'max:1440'],
            'initialSpeedMultiplier' => ['required', 'numeric', 'min:0.01', 'max:4.0'],
            'startPreset' => ['required', 'in:hardcore,standard,fast_tycoon,aviation_giant,custom'],
            'customCash' => ['required_if:startPreset,custom', 'integer', 'min:5000000', 'max:500000000'],
            'customFleetProfile' => ['required_if:startPreset,custom', 'in:regional_starter,standard_737,dual_pax_cargo,global_trio'],
            'customAirportLevel' => ['required_if:startPreset,custom', 'integer', 'min:1', 'max:4'],
        ], [
            'selectedAirportId.required' => 'لطفاً ابتدا کشور و فرودگاه اصلی خود را انتخاب کنید.',
            'aiCount.min' => 'حداقل ۱ رقیب هوش مصنوعی لازم است.',
            'aiCount.max' => "حداکثر {$maxAi} رقیب هوش مصنوعی قابل انتخاب است.",
            'durationMinutes.min' => 'حداقل مدت بازی تک‌نفره ۱۰ دقیقه است.',
            'durationMinutes.max' => 'حداکثر مدت بازی تک‌نفره ۱۴۴۰ دقیقه (۲۴ ساعت) است.',
        ]);

        try {
            $match = $service->createAndStart(
                player: auth()->user(),
                playerAirportId: (int) $validated['selectedAirportId'],
                customAirlineName: trim((string) $this->customAirlineName) ?: null,
                aiCount: (int) $validated['aiCount'],
                difficultyMode: (string) $validated['difficultyMode'],
                durationMinutes: (int) $validated['durationMinutes'],
                startPreset: (string) $validated['startPreset'],
                customCash: (int) $this->customCash,
                customFleetProfile: $this->customFleetProfile,
                customAirportLevel: (int) $this->customAirportLevel,
                matchTitle: trim((string) $this->matchTitle) ?: null,
                initialSpeedMultiplier: (float) $validated['initialSpeedMultiplier'],
            );

            $this->notifySuccess(
                "مسابقه تک‌نفره «{$match->name}» آغاز شد! رقبای ۱۰۰٪ آفلاین AI در حال ورود به بازار هستند.",
                flashForRedirect: true
            );

            return $this->redirect(route('match.dashboard', $match), navigate: true);
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());

            return null;
        }
    }

    public function render(): View
    {
        return view('livewire.matches.singleplayer-setup', [
            'airports' => Airport::orderBy('id')->get(),
            'maxAi' => max(1, Airport::count() - 1),
            'difficulties' => AiDifficultyEnum::cases(),
            'presets' => config('game.singleplayer.presets', []),
            'fleetProfiles' => config('game.singleplayer.fleet_profiles', []),
            'durationPresets' => config('game.singleplayer.duration_presets_minutes', [15, 30, 60, 120, 240]),
            'speedOptions' => config('game.game_speed_options', [
                ['label' => '1x (واقعی)', 'speed_x' => 1, 'multiplier' => 0.0167],
                ['label' => '10x', 'speed_x' => 10, 'multiplier' => 0.1667],
                ['label' => '30x', 'speed_x' => 30, 'multiplier' => 0.5000],
                ['label' => '60x', 'speed_x' => 60, 'multiplier' => 1.0000],
                ['label' => '120x', 'speed_x' => 120, 'multiplier' => 2.0000],
                ['label' => '240x', 'speed_x' => 240, 'multiplier' => 4.0000],
            ]),
        ])->layoutData(['title' => 'شروع سریع تک‌نفره مقابل هوش مصنوعی | ایرلاینز کامند']);
    }
}
