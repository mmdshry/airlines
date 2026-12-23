<div
    x-data="{
        matchId: {{ (int) $match->id }},
        readMissions() {
            try {
                return JSON.parse(this.$refs.missionsPayload?.dataset?.missions || '[]');
            } catch (_) {
                return [];
            }
        },
        init() {
            this.syncSpotlight();
        },
        syncSpotlight() {
            if (window.AirlinesTourSpotlight) {
                window.AirlinesTourSpotlight.syncMissions(this.readMissions(), this.matchId);
            }
        },
        startSpotlightAt(idx) {
            if (window.AirlinesTourSpotlight) {
                $wire.closeDrawer();
                window.AirlinesTourSpotlight.start(this.readMissions(), idx, this.matchId);
            }
        }
    }"
    @toggle-onboarding-guide.window="$wire.toggleDrawer()"
    @onboarding-step-visited.window="if ($event.detail?.key) $wire.markVisited($event.detail.key)"
    @onboarding-dismiss-requested.window="$wire.dismissTour()"
    @keydown.escape.window="if ($wire.drawerOpen) $wire.closeDrawer()"
>
    <div x-ref="missionsPayload" data-missions='@json($status["missions"])' class="hidden" aria-hidden="true"></div>
    <!-- Floating RTL Mission Pill (bottom-right in RTL, z-[55], opposite left-side chat drawer) -->
    @if(! $status['is_dismissed'] && ! $status['is_complete'])
        <div class="fixed bottom-4 right-4 z-[55] max-w-[calc(100vw-2rem)]">
            <div class="rounded-2xl bg-base-100/95 dark:bg-slate-900/95 backdrop-blur border-2 border-amber-400/75 shadow-2xl px-3.5 py-2.5 flex items-center gap-2.5 text-xs">
                <button type="button" wire:click="toggleDrawer"
                        class="flex items-center gap-2.5 text-start min-w-0 cursor-pointer">
                    <span class="w-9 h-9 rounded-xl bg-amber-400 text-slate-950 font-black flex items-center justify-center shrink-0 tabular-nums-ltr shadow-sm">
                        {{ $status['completed_count'] }}/{{ $status['total_count'] }}
                    </span>
                    <div class="min-w-0 max-w-[195px] sm:max-w-[240px]">
                        <div class="text-[10px] font-bold text-amber-700 dark:text-amber-400">تور فرماندهی • مأموریت بعدی</div>
                        <div class="font-black text-base-content truncate">
                            {{ $status['next_mission']['title_fa'] ?? 'تکمیل آموزش فرماندهی' }}
                        </div>
                    </div>
                </button>

                @if($status['next_mission'])
                    <button type="button"
                            @click="startSpotlightAt({{ max(0, ((int) $status['next_mission']['step']) - 1) }})"
                            class="btn btn-xs btn-warning text-slate-950 font-black min-h-[32px] shrink-0"
                            title="نمایش راهنمای تصویری Spotlight">
                        راهنما
                    </button>
                @endif

                <button type="button" wire:click="dismissTour" aria-label="مخفی‌سازی نوار آموزش"
                        class="btn btn-xs btn-ghost btn-circle text-base-content/55 hover:text-error shrink-0">
                    ✕
                </button>
            </div>
        </div>
    @endif

    <!-- Slide-Over 10-Mission Checklist Drawer (Right side in RTL, z-[58], strictly below z-[60] spotlight & z-[80] toasts) -->
    @if($drawerOpen)
        <div class="fixed inset-0 z-[57] bg-slate-950/50 backdrop-blur-xs"
             wire:click="closeDrawer"
             aria-hidden="true"></div>

        <aside role="dialog" aria-modal="true" aria-label="چک‌لیست ۱۰ مأموریت تور آموزشی"
               class="fixed inset-y-0 right-0 z-[58] w-full sm:w-[410px] max-w-full bg-base-100 text-base-content border-s border-base-300 shadow-2xl flex flex-col overscroll-contain">
            <!-- Header -->
            <div class="bg-base-200 px-4 py-3.5 border-b border-base-300 flex items-center justify-between gap-2 shrink-0">
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-9 h-9 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shrink-0">
                        <x-icon name="academic-cap" class="w-5 h-5" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="font-black text-sm text-base-content truncate">تور تعاملی فرماندهی ({{ $status['completed_count'] }}/{{ $status['total_count'] }})</h3>
                        <p class="text-[11px] text-base-content/65 truncate">پیشرفت واقعی متصل به عملیات شما در این مسابقه</p>
                    </div>
                </div>
                <button type="button" wire:click="closeDrawer" aria-label="بستن پنل آموزش"
                        class="btn btn-sm btn-ghost btn-square min-h-[40px] min-w-[40px]">
                    <x-icon name="close" class="w-4 h-4" />
                </button>
            </div>

            <!-- Progress Bar & Quick Spotlight CTA -->
            <div class="p-3.5 bg-base-200/55 border-b border-base-300 space-y-2.5 shrink-0 text-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-bold text-base-content/80">تکمیل دوره عملی فرماندهی</span>
                    <span class="badge badge-sm {{ $status['is_complete'] ? 'badge-success' : 'badge-warning text-slate-950' }} font-black tabular-nums-ltr">
                        {{ $status['percent'] }}%
                    </span>
                </div>
                <progress class="progress {{ $status['is_complete'] ? 'progress-success' : 'progress-warning' }} w-full h-2"
                          value="{{ $status['completed_count'] }}" max="{{ $status['total_count'] }}"></progress>
                <div class="flex items-center gap-2">
                    <button type="button"
                            @click="startSpotlightAt({{ $status['next_mission'] ? max(0, ((int) $status['next_mission']['step']) - 1) : 0 }})"
                            class="btn btn-warning btn-xs text-slate-950 font-black flex-1 min-h-[34px]">
                        ✨ شروع راهنمای تصویری (Spotlight)
                    </button>
                    <a href="{{ $academyHomeUrl }}" wire:navigate
                       class="btn btn-outline border-base-300 btn-xs font-bold min-h-[34px]">
                        📘 آکادمی ۱۲ فصلی
                    </a>
                </div>
            </div>

            <!-- 10 Missions List -->
            <div class="flex-1 overflow-y-auto p-3.5 space-y-2.5 text-xs">
                @foreach($status['missions'] as $idx => $m)
                    @php $isNext = $status['next_mission'] && $status['next_mission']['key'] === $m['key']; @endphp
                    <div class="rounded-xl border p-3 space-y-2 {{ $m['completed'] ? 'bg-emerald-500/10 border-emerald-500/40' : ($isNext ? 'bg-amber-500/10 border-amber-500/60 ring-1 ring-amber-400/40' : 'bg-base-200/50 border-base-300') }}">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-start gap-2 min-w-0">
                                <span class="w-6 h-6 rounded-lg flex items-center justify-center text-[11px] font-black shrink-0 tabular-nums-ltr {{ $m['completed'] ? 'bg-emerald-500 text-white' : ($isNext ? 'bg-amber-400 text-slate-950' : 'bg-base-300 text-base-content') }}">
                                    {{ $m['completed'] ? '✓' : $m['step'] }}
                                </span>
                                <div class="min-w-0">
                                    <div class="font-black text-base-content leading-snug">{{ $m['title_fa'] }}</div>
                                    <p class="text-[11px] text-base-content/75 leading-relaxed mt-0.5">{{ $m['short_fa'] }}</p>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5 flex-wrap pt-1">
                            <button type="button"
                                    @click="startSpotlightAt({{ $idx }})"
                                    class="btn btn-xs {{ $isNext ? 'btn-warning text-slate-950 font-black' : 'btn-ghost border border-base-300 font-bold' }} min-h-[30px]">
                                🎯 نمایش Spotlight
                            </button>

                            @if(! $m['is_on_current_page'])
                                <a href="{{ $m['url'] }}" wire:navigate
                                   class="btn btn-xs btn-outline border-sky-500/50 text-sky-700 dark:text-cyan-300 font-bold min-h-[30px]">
                                    برو به بخش مربوطه
                                </a>
                            @endif

                            <a href="{{ $m['academy_url'] }}" wire:navigate
                               class="text-[10.5px] font-bold text-amber-700 dark:text-amber-400 hover:underline ms-auto">
                                آموزش فصل ←
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>

            <!-- Footer Controls -->
            <div class="p-3 border-t border-base-300 bg-base-200/40 flex items-center justify-between gap-2 text-xs shrink-0">
                <button type="button" wire:click="resetTour" class="btn btn-xs btn-ghost border border-base-300 font-bold min-h-[34px]">
                    شروع مجدد تور
                </button>
                <button type="button" wire:click="dismissTour" class="btn btn-xs btn-ghost text-base-content/70 hover:text-error font-bold min-h-[34px]">
                    مخفی‌سازی نوار شناور
                </button>
            </div>
        </aside>
    @endif
</div>
