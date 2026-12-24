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
        accountOpen: false,
        theme: 'dark',
        tourDone: {{ $tourCompleted }},
        tourTotal: {{ $tourTotal }},
        syncTheme() { this.theme = document.documentElement.dataset.theme === 'corporate' ? 'light' : 'dark'; },
        syncTour(detail) {
            if (!detail) return;
            if (detail.completed !== undefined) this.tourDone = Number(detail.completed);
            if (detail.total !== undefined) this.tourTotal = Number(detail.total);
        }
    }"
    x-init="syncTheme()"
    @aviation-theme-changed.window="syncTheme()"
    @onboarding-progress-updated.window="syncTour($event.detail)"
    @tour-progress-updated.window="syncTour($event.detail)"
    @keydown.escape.window="open = false; accountOpen = false"
    class="sticky top-0 z-40 bg-base-100/95 backdrop-blur border-b border-base-300 shadow-sm"
>
    <!-- Tier 1: Single-Row Top Utility Bar -->
    <div class="max-w-[1600px] mx-auto px-3 sm:px-6 lg:px-8">
        <div class="flex justify-between items-center min-h-14 py-1.5 gap-2">
            <!-- Brand & Global Links -->
            <div class="flex items-center gap-3 min-w-0">
                <a href="{{ route('matches.index') }}" wire:navigate class="flex items-center gap-2.5 shrink-0 min-h-[44px] min-w-[44px] justify-center sm:justify-start">
                    <span class="w-9 h-9 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shadow-md shadow-amber-500/20">
                        <x-icon name="plane" class="w-5 h-5" />
                    </span>
                    <div class="hidden sm:block leading-tight">
                        <div class="font-black text-sm text-base-content">ایرلاینز کامند</div>
                        <div class="text-[10px] text-amber-700 dark:text-amber-400 font-bold tracking-wide">RADAR STRATEGY</div>
                    </div>
                </a>

                <div class="hidden lg:flex items-center gap-1">
                    <a href="{{ route('matches.index') }}" wire:navigate
                       aria-current="{{ request()->routeIs('matches.*') || request()->routeIs('dashboard') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[40px] whitespace-nowrap {{ request()->routeIs('matches.*') || request()->routeIs('dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        لابی
                    </a>
                    <a href="{{ route('singleplayer.setup') }}" wire:navigate
                       aria-current="{{ request()->routeIs('singleplayer.*') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[40px] whitespace-nowrap {{ request()->routeIs('singleplayer.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        تک‌نفره (AI)
                    </a>
                    <a href="{{ $academyUrl }}" wire:navigate
                       aria-current="{{ request()->routeIs('academy.*') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[40px] gap-1.5 whitespace-nowrap {{ request()->routeIs('academy.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                        <x-icon name="academic-cap" class="w-4 h-4 shrink-0" />
                        <span>آکادمی آموزش</span>
                    </a>
                </div>
            </div>

            <!-- Action Controls (Mobile <= 310px: Logo, Bell, icon-only Chat, Hamburger; Tour/Theme/Account moved into drawer on < sm/md) -->
            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                @if($match)
                    <button
                        type="button"
                        @click="window.dispatchEvent(new CustomEvent('toggle-onboarding-guide'))"
                        class="hidden md:inline-flex btn btn-ghost btn-sm border border-amber-500/40 min-h-[44px] gap-1.5 px-2.5 shrink-0 whitespace-nowrap"
                        title="تور فرماندهی و مأموریت‌های آموزشی"
                        aria-label="تور فرماندهی و مأموریت‌های آموزشی"
                    >
                        <x-icon name="academic-cap" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span class="text-xs font-bold">آموزش</span>
                        <span class="badge badge-xs font-black tabular-nums-ltr"
                              :class="tourDone >= tourTotal ? 'badge-success' : 'badge-warning text-slate-950'"
                              x-text="tourDone + '/' + tourTotal"></span>
                    </button>
                    <livewire:match.notification-center :match="$match" />
                @endif

                <button
                    type="button"
                    onclick="window.toggleAviationTheme()"
                    class="hidden sm:inline-flex btn btn-ghost btn-sm btn-circle min-h-[44px] min-w-[44px]"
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
                    <div class="hidden xl:flex items-center gap-2 px-3 py-1.5 rounded-full bg-base-200 border border-base-300 text-xs whitespace-nowrap">
                        <span class="text-amber-700 dark:text-amber-400 font-black tabular-nums-ltr">ELO {{ auth()->user()->elo_rating }}</span>
                        <span class="text-base-content/40" aria-hidden="true">•</span>
                        <span class="font-semibold max-w-[140px] truncate">{{ auth()->user()->name }}</span>
                    </div>

                    <div class="relative hidden sm:block" @click.outside="accountOpen = false">
                        <button
                            type="button"
                            @click="accountOpen = !accountOpen"
                            aria-haspopup="menu"
                            :aria-expanded="accountOpen.toString()"
                            class="btn btn-ghost btn-sm min-h-[44px] gap-1 px-3"
                        >
                            <span>حساب</span>
                            <svg class="w-3.5 h-3.5 transition-transform" :class="accountOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/></svg>
                        </button>
                        <ul
                            x-show="accountOpen"
                            x-cloak
                            role="menu"
                            class="menu absolute top-full end-0 mt-2 bg-base-100 rounded-box z-50 w-52 p-2 shadow-xl border border-base-300"
                        >
                            <li class="xl:hidden menu-title px-3 py-1.5 text-xs text-base-content/80 flex flex-row items-center justify-between gap-2">
                                <span class="font-bold truncate">{{ auth()->user()->name }}</span>
                                <span class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr shrink-0">ELO {{ auth()->user()->elo_rating }}</span>
                            </li>
                            <li role="none">
                                <a href="{{ route('profile') }}" wire:navigate role="menuitem" @click="accountOpen = false" class="min-h-[44px] flex items-center">تنظیمات پروفایل</a>
                            </li>
                            <li role="none">
                                <button type="button" wire:click="logout" role="menuitem" @click="accountOpen = false" class="min-h-[44px] flex items-center text-red-700 dark:text-rose-400 font-semibold">خروج از حساب</button>
                            </li>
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

    <!-- Tier 2: Dedicated Single-Row 7-Tab Match Sub-Nav Bar (Tablet & Desktop, Zero 2-Row Wrapping) -->
    @if($match)
        <div class="hidden md:block border-t border-base-300/80 bg-base-200/55">
            <div class="max-w-[1600px] mx-auto px-3 sm:px-6 lg:px-8">
                <div role="navigation" aria-label="بخش‌های مسابقه" class="flex items-center gap-1 overflow-x-auto py-1.5">
                    <a href="{{ route('match.dashboard', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.dashboard') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.dashboard') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        رادار زنده
                    </a>
                    <a href="{{ route('match.operations', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.operations') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.operations') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        پروازها
                    </a>
                    <a href="{{ route('match.contracts', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.contracts') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.contracts') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        قراردادها
                    </a>
                    <a href="{{ route('match.fleet', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.fleet') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.fleet') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        ناوگان
                    </a>
                    <a href="{{ route('match.board', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.board') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.board') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        بار و VIP
                    </a>
                    <a href="{{ route('match.airport', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.airport') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.airport') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        فرودگاه
                    </a>
                    <a href="{{ route('match.finance', $match) }}" wire:navigate
                       aria-current="{{ request()->routeIs('match.finance') ? 'page' : 'false' }}"
                       class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ request()->routeIs('match.finance') ? 'btn-warning text-slate-950 font-black shadow-xs' : 'btn-ghost font-semibold' }}">
                        مالی و رتبه
                    </a>
                </div>
            </div>
        </div>
    @endif

    <!-- Mobile / Tablet Complete Drawer Menu (All Controls >= 44px Touch Targets) -->
    <div x-show="open" x-cloak class="lg:hidden border-t border-base-300 bg-base-100 px-4 py-3 space-y-2 shadow-xl max-h-[calc(100vh-4rem)] overflow-y-auto">
        @auth
            <div class="flex items-center justify-between px-3 py-2.5 rounded-xl bg-base-200 border border-base-300 text-xs">
                <span class="font-bold truncate">{{ auth()->user()->name }}</span>
                <span class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr shrink-0">ELO {{ auth()->user()->elo_rating }}</span>
            </div>
        @endauth

        <!-- Quick Utilities in Mobile Drawer (Tour + Theme) -->
        <div class="flex flex-wrap items-center gap-2 sm:hidden">
            @if($match)
                <button
                    type="button"
                    @click="open = false; window.dispatchEvent(new CustomEvent('toggle-onboarding-guide'))"
                    class="btn btn-sm btn-outline border-amber-500/45 min-h-[44px] flex-1 justify-between gap-2"
                >
                    <span class="inline-flex items-center gap-1.5 font-bold text-xs">
                        <x-icon name="academic-cap" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span>تور فرماندهی</span>
                    </span>
                    <span class="badge badge-xs font-black tabular-nums-ltr"
                          :class="tourDone >= tourTotal ? 'badge-success' : 'badge-warning text-slate-950'"
                          x-text="tourDone + '/' + tourTotal"></span>
                </button>
            @endif

            <button
                type="button"
                onclick="window.toggleAviationTheme()"
                class="btn btn-sm btn-outline border-base-300 min-h-[44px] gap-2 {{ $match ? 'shrink-0 px-3' : 'w-full justify-start' }}"
                :aria-label="theme === 'dark' ? 'تغییر به تم روشن' : 'تغییر به تم تاریک'"
            >
                <span x-show="theme === 'dark'" x-cloak class="inline-flex items-center gap-1.5 text-xs font-bold">
                    <x-icon name="sun" class="w-4 h-4 text-amber-400" />
                    <span>تم روشن</span>
                </span>
                <span x-show="theme === 'light'" x-cloak class="inline-flex items-center gap-1.5 text-xs font-bold">
                    <x-icon name="moon" class="w-4 h-4 text-slate-700" />
                    <span>تم تاریک</span>
                </span>
            </button>
        </div>

        @if($match)
            <div class="hidden sm:block md:hidden">
                <button
                    type="button"
                    @click="open = false; window.dispatchEvent(new CustomEvent('toggle-onboarding-guide'))"
                    class="btn btn-sm btn-outline border-amber-500/45 min-h-[44px] btn-block justify-between"
                >
                    <span class="inline-flex items-center gap-2 font-bold text-xs">
                        <x-icon name="academic-cap" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span>تور فرماندهی (آموزش)</span>
                    </span>
                    <span class="badge badge-xs font-black tabular-nums-ltr"
                          :class="tourDone >= tourTotal ? 'badge-success' : 'badge-warning text-slate-950'"
                          x-text="tourDone + '/' + tourTotal"></span>
                </button>
            </div>
        @endif

        <div class="space-y-1">
            <a href="{{ route('matches.index') }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('matches.*') || request()->routeIs('dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">لابی مسابقات آنلاین</a>
            <a href="{{ route('singleplayer.setup') }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('singleplayer.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">بازی تک‌نفره (مقابل هوش مصنوعی)</a>
            <a href="{{ $academyUrl }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start gap-2 {{ request()->routeIs('academy.*') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">
                <x-icon name="academic-cap" class="w-4 h-4 shrink-0" />
                <span>آکادمی آموزش و راهنمای جامع پرواز</span>
            </a>
        </div>

        @if($match)
            <div class="md:hidden pt-2 border-t border-base-300 space-y-1">
                <div class="px-2 pb-1 text-[11px] font-bold text-base-content/70">بخش‌های مسابقه</div>
                <a href="{{ route('match.dashboard', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.dashboard') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">رادار زنده (Flightradar24)</a>
                <a href="{{ route('match.operations', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.operations') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">خطوط پروازی و عملیات</a>
                <a href="{{ route('match.contracts', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.contracts') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">قراردادها و دیپلماسی</a>
                <a href="{{ route('match.fleet', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.fleet') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">ناوگان و فروشگاه (۱۳۶ هواپیما)</a>
                <a href="{{ route('match.board', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.board') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">تابلوی زنده بار و VIP</a>
                <a href="{{ route('match.airport', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.airport') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">مدیریت فرودگاه و هاب</a>
                <a href="{{ route('match.finance', $match) }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start {{ request()->routeIs('match.finance') ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost' }}">دفتر کل مالی و رتبه‌بندی</a>
            </div>
        @endif

        @auth
            <div class="sm:hidden pt-2 border-t border-base-300 space-y-1">
                <a href="{{ route('profile') }}" wire:navigate @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start btn-ghost">تنظیمات پروفایل</a>
                <button type="button" wire:click="logout" @click="open = false" class="btn btn-sm min-h-[44px] btn-block justify-start btn-ghost text-red-700 dark:text-rose-400 font-semibold">خروج از حساب</button>
            </div>
        @endauth
    </div>
</nav>
