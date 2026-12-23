<div class="flex items-center gap-1.5" wire:poll.10s>
    <!-- Live Notification Center Bell Dropdown (Highlights MAYDAY Emergencies & Tower ATC Requests!) -->
    <div class="dropdown dropdown-end">
        <button type="button" tabindex="0"
                class="btn btn-sm btn-ghost btn-circle relative min-h-[40px] min-w-[40px] {{ $hasCriticalAlert ? 'ring-2 ring-error/70 bg-error/10' : '' }}"
                aria-label="مرکز اعلان‌های مسابقه">
            <x-icon name="bell" class="w-5 h-5 {{ $hasCriticalAlert ? 'text-red-600 dark:text-rose-400 animate-bounce' : 'text-base-content' }}" />
            @if($alertBadgeCount > 0)
                <span class="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-red-600 text-white text-[10px] font-black flex items-center justify-center tabular-nums-ltr shadow {{ $hasCriticalAlert ? 'animate-pulse' : '' }}">
                    {{ $alertBadgeCount > 9 ? '9+' : $alertBadgeCount }}
                </span>
            @endif
        </button>

        <div tabindex="0" class="dropdown-content mt-2 z-50 w-80 sm:w-96 max-w-[calc(100vw-1.5rem)] rounded-2xl bg-base-100 border border-base-300 shadow-2xl p-3 space-y-3 text-xs">
            <div class="flex items-center justify-between border-b border-base-300 pb-2">
                <span class="font-black text-sm text-base-content">مرکز اعلان‌ها و هشدارهای فوری</span>
                <span class="badge badge-xs {{ $hasCriticalAlert ? 'badge-error font-black' : 'badge-ghost' }} tabular-nums-ltr">{{ $alertBadgeCount }} اقدام فوری</span>
            </div>

            <!-- Actionable Urgent Alerts (MAYDAY & Tower ATC Requests on TOP!) -->
            <div class="space-y-1.5">
                @foreach($activeEmergencies as $emgFl)
                    <a href="{{ route('match.dashboard', $match) }}" wire:navigate
                       class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-error/20 border-2 border-error/70 hover:bg-error/25 transition">
                        <div class="min-w-0">
                            <div class="font-black text-red-800 dark:text-rose-200 truncate">
                                🆘 {{ $emgFl->squawk_code === '7700' ? 'MAYDAY 7700' : 'PAN-PAN' }} — {{ $emgFl->flight_number }}
                            </div>
                            <div class="text-[10.5px] text-base-content/80 truncate">
                                {{ $emgFl->emergency_type?->labelFa() }}
                                @if($emgFl->divertedToDiversionAirport || $emgFl->divertedToMatchAirport)
                                    ← {{ $emgFl->divertedToDiversionAirport?->iata_code ?? $emgFl->divertedToMatchAirport?->airport?->iata_code }}
                                @endif
                            </div>
                        </div>
                        <span class="badge badge-error badge-xs font-black shrink-0 animate-pulse">رادار</span>
                    </a>
                @endforeach

                @if($pendingTowerRequests->isNotEmpty())
                    <a href="{{ route('match.dashboard', $match) }}#live-atc-tower-box" wire:navigate
                       class="block p-2.5 rounded-xl bg-amber-500/20 border-2 border-amber-500/70 hover:bg-amber-500/25 transition space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-black text-amber-900 dark:text-amber-200">🗼 {{ $pendingTowerRequests->count() }} درخواست برج مراقبت (ATC) منتظر پاسخ</span>
                            <span class="badge badge-warning badge-xs text-slate-950 font-black">پاسخ</span>
                        </div>
                        @foreach($pendingTowerRequests->take(2) as $tr)
                            <div class="text-[10.5px] text-base-content/80 flex items-center justify-between gap-1">
                                <span class="truncate">{{ $tr->flight?->flight_number }} • {{ $tr->request_type?->labelFa() }}</span>
                                <span class="tabular-nums-ltr font-bold shrink-0">{{ $tr->remainingSeconds() }}s</span>
                            </div>
                        @endforeach
                    </a>
                @endif

                @if($pendingDeals > 0)
                    <a href="{{ route('match.contracts', $match) }}" wire:navigate
                       class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-amber-500/15 border border-amber-500/35 hover:bg-amber-500/20 transition">
                        <span class="font-bold text-amber-800 dark:text-amber-300">{{ $pendingDeals }} پیشنهاد قرارداد منتظر تصمیم شما</span>
                        <span class="badge badge-warning badge-xs text-slate-950 font-black">بررسی</span>
                    </a>
                @endif

                @if($pendingInvites > 0)
                    <a href="{{ route('match.contracts', $match) }}" wire:navigate
                       class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-sky-500/15 border border-sky-500/35 hover:bg-sky-500/20 transition">
                        <span class="font-bold text-sky-800 dark:text-cyan-300">{{ $pendingInvites }} دعوتنامه عضویت در اتحاد</span>
                        <span class="badge badge-info badge-xs font-black">مشاهده</span>
                    </a>
                @endif

                @if($incomingSanctions > 0)
                    <a href="{{ route('match.contracts', $match) }}" wire:navigate
                       class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-error/15 border border-error/35 hover:bg-error/20 transition">
                        <span class="font-bold text-red-700 dark:text-rose-400">{{ $incomingSanctions }} تحریم هوایی فعال علیه شما</span>
                        <span class="badge badge-error badge-xs font-black">جزئیات</span>
                    </a>
                @endif

                @if(($activeNotams ?? 0) > 0)
                    <a href="{{ route('match.dashboard', $match) }}" wire:navigate
                       class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-amber-500/15 border border-amber-500/40 hover:bg-amber-500/20 transition">
                        <span class="font-bold text-amber-800 dark:text-amber-300">⚠ {{ $activeNotams }} نوتام بستن حریم هوایی فعال است</span>
                        <span class="badge badge-warning badge-xs text-slate-950 font-black">رادار</span>
                    </a>
                @endif

                @if($alertBadgeCount === 0)
                    <div class="text-center text-base-content/60 py-2 bg-base-200/50 rounded-xl">
                        هیچ اقدام فوری یا هشدار اضطراری بی‌پاسخی ندارید.
                    </div>
                @endif
            </div>

            <!-- Recent Match Events -->
            <div class="space-y-1.5 border-t border-base-300 pt-2">
                <div class="text-[11px] font-bold text-base-content/65">آخرین رویدادها</div>
                <div class="space-y-1.5 max-h-52 overflow-y-auto pe-1">
                    @forelse($recentEvents as $ev)
                        <div class="p-2 rounded-lg bg-base-200/70 border-s-2 {{ $ev->severity === 'danger' ? 'border-error' : ($ev->severity === 'warning' ? 'border-warning' : ($ev->severity === 'success' ? 'border-success' : 'border-info')) }}">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-bold text-[11px] text-base-content truncate">{{ $ev->title_fa }}</span>
                                <span class="text-[10px] text-base-content/55 tabular-nums-ltr shrink-0">{{ \Morilog\Jalali\Jalalian::fromCarbon($ev->created_at)->format('H:i') }}</span>
                            </div>
                            <p class="text-[10px] text-base-content/70 line-clamp-2 mt-0.5">{{ $ev->description_fa }}</p>
                        </div>
                    @empty
                        <div class="text-center text-base-content/55 py-2">رویدادی ثبت نشده است.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <!-- Zero-Collision Chat Trigger with Live Unread Message Counter -->
    <button
        type="button"
        @click="$dispatch('toggle-room-chat')"
        class="btn btn-sm btn-outline border-base-300 hover:border-amber-500 gap-1.5 min-h-[40px] relative"
        aria-label="باز کردن چت اتاق و دیپلماسی"
    >
        <x-icon name="chat" class="w-4 h-4 text-amber-700 dark:text-amber-400" />
        <span class="hidden sm:inline text-xs font-bold">چت اتاق</span>
        @if($unreadMessages > 0)
            <span class="badge badge-xs badge-error text-white font-black tabular-nums-ltr">
                {{ $unreadMessages > 9 ? '9+' : $unreadMessages }}
            </span>
        @endif
    </button>
</div>
