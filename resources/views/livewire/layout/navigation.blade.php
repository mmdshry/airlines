<?php

use App\Livewire\Actions\Logout;
use App\Models\GameMatch;
use App\Services\OnboardingMissionService;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Component;

new class extends Component
{
    public ?GameMatch $match = null;

    public int $tourCompleted = 0;

    public int $tourTotal = 10;

    public function mount(): void
    {
        if (auth()->check()) {
            $status = app(OnboardingMissionService::class)->evaluate(auth()->user(), $this->match);
            $this->tourCompleted = (int) ($status['completed_count'] ?? 0);
            $this->tourTotal = (int) ($status['total_count'] ?? 10);
        }
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }
}; ?>

@php
    $academyUrl = Route::has('academy.index') ? route('academy.index') : url('/academy');
@endphp

<nav
    x-data="{
        open: false,
        theme: 'dark',
        tourDone: {{ $tourCompleted }},
        tourTotal: {{ $tourTotal }},
        syncTheme() { this.theme = document.documentElement.dataset.theme === 'corporate' ? 'light' : 'dark'; }
    }"
    x-init="syncTheme()"
    @aviation-theme-changed.window="syncTheme()"
    @onboarding-progress-updated.window="if ($event.detail) { tourDone = Number($event.detail.completed ?? tourDone); tourTotal = Number($event.detail.total ?? tourTotal); }"
    class="sticky top-0 z-40 bg-base-100/95 backdrop-blur border-b border-base-300 shadow-sm"
>
    <div class="max-w-[1600px] mx-auto px-3 sm:px-6 lg:px-8">
        <div class="flex justify-between items-center h-16 gap-2">
            <!-- Brand & Primary Links -->
            <div class="flex items-center gap-3 min-w-0">
                <a href="{{ route('matches.index') }}" wire:navigate class="flex items-center gap-2.5 shrink-0">
                    <span class="w-9 h-9 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shadow-md shadow-amber-500/20">
                        <x-icon name="plane" class="w-5 h-5" />
                    </span>
                    <div class="hidden sm:block leading-tight">
                        <div class="font-black text-sm text-base-content">ایرلاینز کامند</div>
                        <div class="text-[10px] text-amber-700 dark:text-amber-400 font-bold tracking-wide">RADAR STRATEGY</div>
                    </div>
                </a>

                <div class="hidden lg:flex items-center gap-1 flex-wrap">
                    <a href="{{ route('matches.index') }}" wire:navigate
                       class="btn btn-sm {{ request()->routeIs('matches.*') || request()->routeIs('dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        لابی
                    </a>
                    <a href="{{ route('singleplayer.setup') }}" wire:navigate
                       class="btn btn-sm {{ request()->routeIs('singleplayer.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        تک‌نفره (AI)
                    </a>
                    <a href="{{ $academyUrl }}" wire:navigate
                       class="btn btn-sm gap-1 {{ request()->routeIs('academy.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        <x-icon name="academic-cap" class="w-4 h-4" />
                        <span>آکادمی آموزش</span>
                    </a>

                    @if($match)
                        <span class="text-base-content/25 mx-0.5">|</span>
                        <a href="{{ route('match.dashboard', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            رادار زنده
                        </a>
                        <a href="{{ route('match.operations', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.operations') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            پروازها
                        </a>
                        <a href="{{ route('match.contracts', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.contracts') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            قراردادها
                        </a>
                        <a href="{{ route('match.fleet', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.fleet') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            ناوگان
                        </a>
                        <a href="{{ route('match.board', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.board') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            بار و VIP
                        </a>
                        <a href="{{ route('match.airport', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.airport') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            فرودگاه
                        </a>
                        <a href="{{ route('match.finance', $match) }}" wire:navigate
                           class="btn btn-sm {{ request()->routeIs('match.finance') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                            مالی و رتبه
                        </a>
                    @endif
                </div>
            </div>

            <!-- Action Controls: Live Notification Center + Tour/Academy Trigger + Dynamic Theme Toggle + Account -->
            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                @if($match)
                    <button
                        type="button"
                        @click="window.dispatchEvent(new CustomEvent('toggle-onboarding-guide'))"
                        class="btn btn-ghost btn-sm border border-amber-500/35 min-h-[38px] gap-1.5 px-2.5"
                        title="تور مأموریت‌های آموزشی و آکادمی پرواز"
                        aria-label="تور مأموریت‌های آموزشی"
                    >
                        <x-icon name="academic-cap" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span class="hidden xl:inline text-xs font-bold">آموزش</span>
                        <span class="badge badge-xs font-black tabular-nums-ltr"
                              :class="tourDone >= tourTotal ? 'badge-success' : 'badge-warning text-slate-950'"
                              x-text="tourDone + '/' + tourTotal"></span>
                    </button>
                    <livewire:match.notification-center :match="$match" />
                @endif

                <button
                    type="button"
                    onclick="window.toggleAviationTheme()"
                    class="btn btn-ghost btn-sm btn-circle min-h-[40px] min-w-[40px]"
                    :title="theme === 'dark' ? 'تغییر به تم روشن' : 'تغییر به تم تاریک'"
                    :aria-label="theme === 'dark' ? 'تغییر به تم روشن' : 'تغییر به تم تاریک'"
                >
                    <span x-show="theme === 'dark'" x-cloak>
                        <x-icon name="sun" class="w-5 h-5 text-amber-400" />
                    </span>
                    <span x-show="theme === 'light'" x-cloak>
                        <x-icon name="moon" class="w-5 h-5 text-slate-700" />
                    </span>
                </button>

                @auth
                    <div class="hidden md:flex items-center gap-2 px-3 py-1.5 rounded-full bg-base-200 border border-base-300 text-xs">
                        <span class="text-amber-700 dark:text-amber-400 font-black tabular-nums-ltr">ELO {{ auth()->user()->elo_rating }}</span>
                        <span class="text-base-content/35">•</span>
                        <span class="font-semibold">{{ auth()->user()->name }}</span>
                    </div>

                    <div class="dropdown dropdown-end">
                        <div tabindex="0" role="button" class="btn btn-ghost btn-sm min-h-[40px]">حساب</div>
                        <ul tabindex="0" class="dropdown-content menu bg-base-100 rounded-box z-50 w-48 p-2 shadow-xl border border-base-300">
                            <li><a href="{{ route('profile') }}" wire:navigate>تنظیمات پروفایل</a></li>
                            <li><button type="button" wire:click="logout" class="text-red-700 dark:text-rose-400 font-semibold">خروج از حساب</button></li>
                        </ul>
                    </div>
                @endauth

                <button
                    @click="open = !open"
                    type="button"
                    class="btn btn-ghost btn-sm btn-square lg:hidden min-h-[44px] min-w-[44px]"
                    aria-label="منوی اصلی"
                    :aria-expanded="open.toString()"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path x-show="!open" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                        <path x-show="open" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
        </div>
    </div>

    <!-- Mobile / Tablet Complete Drawer Menu (with User ELO + all links >= 44px touch targets) -->
    <div x-show="open" x-cloak class="lg:hidden border-t border-base-300 bg-base-100 px-4 py-3 space-y-1.5 shadow-xl">
        @auth
            <div class="flex items-center justify-between px-3 py-2 mb-2 rounded-xl bg-base-200 border border-base-300 text-xs">
                <span class="font-bold">{{ auth()->user()->name }}</span>
                <span class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr">ELO {{ auth()->user()->elo_rating }}</span>
            </div>
        @endauth

        <a href="{{ route('matches.index') }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('matches.*') || request()->routeIs('dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">لابی مسابقات آنلاین</a>
        <a href="{{ route('singleplayer.setup') }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('singleplayer.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">بازی تک‌نفره (مقابل هوش مصنوعی)</a>
        <a href="{{ $academyUrl }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start gap-2 {{ request()->routeIs('academy.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
            <x-icon name="academic-cap" class="w-4 h-4" />
            <span>آکادمی آموزش و راهنمای جامع پرواز</span>
        </a>
        @if($match)
            <a href="{{ route('match.dashboard', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">رادار زنده (Flightradar24)</a>
            <a href="{{ route('match.operations', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.operations') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">خطوط پروازی و عملیات</a>
            <a href="{{ route('match.contracts', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.contracts') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">قراردادها و دیپلماسی</a>
            <a href="{{ route('match.fleet', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.fleet') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">ناوگان و فروشگاه (۱۳۶ هواپیما)</a>
            <a href="{{ route('match.board', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.board') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">تابلوی زنده بار و VIP</a>
            <a href="{{ route('match.airport', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.airport') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">مدیریت فرودگاه و هاب</a>
            <a href="{{ route('match.finance', $match) }}" wire:navigate class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.finance') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">دفتر کل مالی و رتبه‌بندی</a>
        @endif
    </div>
</nav>
