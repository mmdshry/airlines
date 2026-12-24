<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-4 space-y-4" @if(! $isFinished) wire:poll.15s @endif>
    @if($isFinished && $endgameSummary)
        <x-match-endgame-podium :match="$match" :airline="$airline" :summary="$endgameSummary" />
    @else
    @if($match->isSingleplayer())
        @php
            $remSec = $match->remainingRealSeconds();
            $remMin = intdiv($remSec, 60);
            $remRem = $remSec % 60;
            $curMult = (float) ($match->speed_multiplier ?: 1.0);
        @endphp
        <!-- Singleplayer Live Time Controls (Pause / 1x..240x / Remaining / Finish Early) -->
        <div class="bg-base-100 rounded-2xl border border-sky-500/40 px-4 py-3 shadow-sm flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-2.5 flex-wrap">
                <span class="badge badge-info font-black">تک‌نفره (AI)</span>
                <span class="font-bold text-base-content">زمان باقیمانده:</span>
                <span class="font-black text-sm tabular-nums-ltr {{ $match->is_paused ? 'text-amber-700 dark:text-amber-400' : 'text-sky-700 dark:text-cyan-400' }}">
                    <bdi dir="ltr">{{ sprintf('%02d:%02d', $remMin, $remRem) }}</bdi>
                </span>
                <span class="badge badge-ghost border border-base-300 badge-sm font-bold">
                    سرعت: <bdi dir="ltr" class="tabular-nums-ltr ms-1">{{ $match->effectiveSpeedLabel() }}</bdi>
                </span>
                @if($match->is_paused)
                    <span class="badge badge-warning badge-sm text-slate-950 font-black">متوقف‌شده (PAUSED)</span>
                @endif
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <button type="button" wire:click="togglePause" wire:loading.attr="disabled"
                        class="btn btn-xs min-h-[40px] sm:min-h-[36px] gap-1.5 font-black {{ $match->is_paused ? 'btn-success' : 'btn-outline border-base-300' }}">
                    @if($match->is_paused)
                        <x-icon name="fast-forward" class="w-3.5 h-3.5 shrink-0" />
                        <span>ادامه بازی</span>
                    @else
                        <x-icon name="lock" class="w-3.5 h-3.5 shrink-0" />
                        <span>توقف (Pause)</span>
                    @endif
                </button>

                <div class="join flex-wrap" role="group" aria-label="انتخاب سرعت شبیه‌سازی">
                    @foreach($speedOptions as $opt)
                        @php
                            $optMult = (float) $opt['multiplier'];
                            $isActiveSpd = abs($curMult - $optMult) <= 0.002;
                        @endphp
                        <button type="button" wire:click="setSpeed({{ $optMult }})"
                                wire:loading.attr="disabled"
                                aria-pressed="{{ $isActiveSpd ? 'true' : 'false' }}"
                                class="btn btn-xs join-item min-h-[40px] sm:min-h-[36px] tabular-nums-ltr {{ $isActiveSpd ? 'btn-warning text-slate-950 font-black' : 'btn-ghost border border-base-300' }}">
                            <bdi dir="ltr">{{ $opt['label'] }}</bdi>
                        </button>
                    @endforeach
                </div>

                <button type="button" wire:click="finishSingleplayerEarly"
                        wire:confirm="مسابقه تک‌نفره همین الان پایان یابد و سکوی قهرمانی و آمار ثبت شود؟"
                        class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400 border border-error/30 min-h-[40px] sm:min-h-[36px] font-bold">
                    پایان و مشاهده نتیجه
                </button>
            </div>
        </div>
    @endif

    <!-- Top Command Telemetry Strip -->
    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm flex items-center gap-3 min-w-0">
            <img src="{{ $airline->logo_url }}" alt="{{ $airline->name }}" class="w-10 h-10 object-contain rounded-lg bg-white p-1 border border-base-300 shrink-0" />
            <div class="min-w-0 flex-1">
                <div class="text-[11px] text-base-content/70">ایرلاین شما (رتبه <bdi dir="ltr" class="tabular-nums-ltr">#{{ $airline->rank_cached }}</bdi>)</div>
                <div class="font-black text-sm text-base-content truncate">{{ $airline->name }}</div>
                <div class="text-[11px] font-semibold text-amber-700 dark:text-amber-400 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 leading-snug mt-0.5">
                    <span>اعتبار <bdi dir="ltr" class="tabular-nums-ltr">{{ round($airline->reputation) }}%</bdi></span>
                    <span aria-hidden="true">•</span>
                    <span>دیپلماسی <bdi dir="ltr" class="tabular-nums-ltr">{{ round($airline->diplomatic_score) }}%</bdi></span>
                </div>
            </div>
        </div>

        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm min-w-0">
            <div class="text-[11px] text-base-content/70">موجودی نقد (Cash)</div>
            <div class="text-base sm:text-lg font-black tabular-nums-ltr {{ $equity['cash'] < 0 ? 'text-red-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400' }}"><bdi dir="ltr">{{ $equity['cash'] < 0 ? '-$' . number_format(abs($equity['cash'])) : '$' . number_format($equity['cash']) }}</bdi></div>
            @if($airline->is_bankrupt_grace)
                <span class="badge badge-error badge-xs mt-1 font-bold">سپر ضدورشکستگی فعال</span>
            @else
                <div class="text-[11px] text-base-content/70 truncate">بدهی وام: <bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($equity['loan_balance']) }}</bdi></div>
            @endif
        </div>

        <div class="bg-base-100 rounded-2xl border border-amber-500/40 p-3.5 shadow-sm min-w-0">
            <div class="text-[11px] text-amber-700 dark:text-amber-400 font-bold">ارزش خالص کل (Net Worth)</div>
            <div class="text-base sm:text-lg font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($equity['net_worth']) }}</bdi></div>
            <div class="text-[11px] text-base-content/70 truncate">ناوگان <bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($equity['fleet_value']) }}</bdi></div>
        </div>

        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm min-w-0">
            <div class="text-[11px] text-base-content/70">تقویم و فصل بازی</div>
            <div class="text-xs sm:text-sm font-black text-base-content truncate">{{ $match->formattedGameClock() }}</div>
            <div class="text-[11px] font-semibold text-sky-700 dark:text-cyan-400">{{ $match->current_season->labelFa() }}</div>
        </div>

        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm min-w-0">
            <div class="text-[11px] text-base-content/70">شاخص جهانی سوخت</div>
            <div class="text-base sm:text-lg font-black tabular-nums-ltr {{ $match->global_fuel_index > 1.25 ? 'text-red-700 dark:text-rose-400' : ($match->global_fuel_index < 0.90 ? 'text-emerald-700 dark:text-emerald-400' : 'text-sky-700 dark:text-cyan-400') }}">
                <bdi dir="ltr">{{ number_format($match->global_fuel_index, 2) }}x</bdi>
            </div>
            <div class="text-[11px] text-base-content/70 truncate">{{ $match->global_fuel_index > 1.25 ? 'گران (مزیت مدرن‌ها)' : ($match->global_fuel_index < 0.90 ? 'ارزان (فرصت کلاسیک)' : 'متعادل') }}</div>
        </div>

        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm flex flex-col justify-between gap-2 min-w-0">
            <div class="flex items-center justify-between gap-1">
                <span class="text-[11px] text-base-content/70 truncate">پروازهای رادار</span>
                <div class="flex items-center gap-1">
                    @if($pendingTowerCount > 0)
                        <span class="badge badge-error badge-xs font-black animate-pulse tabular-nums-ltr" title="درخواست برج مراقبت"><bdi dir="ltr">{{ $pendingTowerCount }} ATC</bdi></span>
                    @endif
                    <span class="badge badge-warning badge-sm font-black text-slate-950 tabular-nums-ltr">{{ $activeFlightsCount }}</span>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                @if($pendingDealsCount > 0)
                    <a href="{{ route('match.contracts', $match) }}" wire:navigate class="btn btn-xs btn-warning text-slate-950 font-bold flex-1 min-h-[38px] sm:min-h-[34px] whitespace-nowrap">
                        {{ $pendingDealsCount }} قرارداد
                    </a>
                @else
                    <a href="{{ route('match.operations', $match) }}" wire:navigate class="btn btn-xs btn-primary font-bold flex-1 min-h-[38px] sm:min-h-[34px] whitespace-nowrap">
                        خط جدید
                    </a>
                @endif
                <button type="button" wire:click="triggerSimulationStep" wire:loading.attr="disabled" wire:target="triggerSimulationStep"
                        class="btn btn-xs btn-ghost border border-base-300 min-h-[38px] sm:min-h-[34px] whitespace-nowrap gap-1"
                        title="پیشبرد ۱۵ دقیقه بازی (تیک دستی)">
                    <span wire:loading.remove wire:target="triggerSimulationStep" class="inline-flex items-center gap-1">
                        <x-icon name="fast-forward" class="w-3.5 h-3.5" />
                        <span>تیک</span>
                    </span>
                    <span wire:loading wire:target="triggerSimulationStep" class="loading loading-spinner loading-xs"></span>
                </button>
            </div>
        </div>
    </div>

    <!-- Flightradar24-Style 60fps Interactive Live WebGL Radar + Pilot Command Deck + Tower Queue -->
    <div
        wire:ignore
        data-tour="radar-map"
        x-data="flightRadarController({
            matchId: {{ $match->id }},
            myAirlineId: {{ $airline->id }},
            isPaused: @js((bool) $match->is_paused),
            snapshotUrl: @js(route('match.radar.snapshot', $match)),
            contractsUrl: @js(route('match.contracts', $match)),
            atcRequestUrlBase: @js(url('/m/' . $match->id)),
            emergencyTypes: @js($emergencyTypes),
            initialSnapshot: @js($initialSnapshot)
        })"
        @radar-refresh-now.window="refresh()"
        @radar-select-flight.window="selectFlightFromList($event.detail.id)"
        @radar-focus-country.window="focusCountry($event.detail.lng, $event.detail.lat)"
        @radar-audio-state.window="audioMuted = Boolean($event.detail?.muted)"
        @radar-follow-changed.window="follow = Boolean($event.detail?.follow)"
        @radar-diversion-airport-clicked.window="onDiversionPinClicked($event.detail)"
        @radar-atc-request-created.window="onAtcEventAlert($event.detail, 'request')"
        @radar-emergency-declared.window="onAtcEventAlert($event.detail, 'emergency')"
        @aviation-theme-changed.window="syncWithAppTheme($event.detail.theme)"
        class="fr24-shell shadow-xl"
    >
        <!-- Radar Top HUD Toolbar -->
        <div class="px-3 sm:px-4 py-2.5 bg-base-100 dark:bg-slate-950/95 border-b border-base-300 dark:border-slate-800/80 text-xs space-y-2.5">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="inline-flex items-center gap-1.5 font-black text-amber-700 dark:text-amber-400">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-500 dark:bg-amber-400 fr24-pulse-dot"></span>
                        رادار ۶۰fps Flightradar
                    </span>
                    <span class="badge badge-sm badge-ghost border border-base-300 font-bold tabular-nums-ltr" x-text="flightCount + ' پرواز فعال'"></span>

                    <!-- Offline Web Audio ATC Mute/Unmute Toggle -->
                    <button type="button" @click="toggleAudio()"
                            :class="audioMuted ? 'btn-ghost border border-base-300 text-base-content/80' : 'btn-info font-black'"
                            class="btn btn-xs min-h-[38px] sm:min-h-[32px] gap-1.5"
                            :aria-pressed="!audioMuted"
                            :title="audioMuted ? 'وصل کردن صدای آفلاین رادیو ATC و هشدارها' : 'قطع صدای آفلاین رادیو ATC'">
                        <template x-if="audioMuted">
                            <span class="inline-flex items-center gap-1">
                                <x-icon name="ban" class="w-3.5 h-3.5 shrink-0" />
                                <span>صدای رادیو خاموش</span>
                            </span>
                        </template>
                        <template x-if="!audioMuted">
                            <span class="inline-flex items-center gap-1">
                                <x-icon name="bell" class="w-3.5 h-3.5 shrink-0" />
                                <span>صدای ATC روشن</span>
                            </span>
                        </template>
                    </button>

                    <!-- Pending Tower Queue Pill -->
                    <template x-if="myTowerRequests().length > 0">
                        <button type="button" @click="scrollToTowerQueue()"
                                class="btn btn-xs btn-error font-black animate-pulse min-h-[38px] sm:min-h-[32px] gap-1.5">
                            <x-icon name="radar" class="w-3.5 h-3.5 shrink-0" />
                            <span x-text="myTowerRequests().length + ' درخواست برج مراقبت'"></span>
                        </button>
                    </template>

                    <button type="button" @click="$wire.openNotamModal()"
                            :class="notamCount > 0 ? 'btn-warning text-slate-950 font-black animate-pulse' : 'btn-outline border-amber-500/50 text-amber-700 dark:text-amber-400 font-bold'"
                            class="btn btn-xs min-h-[38px] sm:min-h-[32px] gap-1.5">
                        <x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />
                        <span x-text="notamCount > 0 ? (notamCount + ' نوتام فعال') : 'اعلام نوتام (NOTAM)'"></span>
                    </button>

                    <template x-if="noFlyCount > 0">
                        <span class="badge badge-sm badge-error font-bold gap-1">
                            <x-icon name="ban" class="w-3 h-3 shrink-0" />
                            <span x-text="noFlyCount + ' تحریم هوایی'"></span>
                        </span>
                    </template>

                    <span x-show="connectionError" x-cloak class="badge badge-sm badge-error gap-1 font-bold">
                        <x-icon name="alert" class="w-3 h-3" />
                        <span>تلاش مجدد اتصال...</span>
                    </span>
                </div>

                <!-- Mobile Collapsible Filter Trigger -->
                <div class="flex items-center gap-1.5 sm:hidden">
                    <button type="button" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen"
                            class="btn btn-xs btn-ghost border border-base-300 min-h-[40px] gap-1.5">
                        <x-icon name="filter" class="w-3.5 h-3.5" />
                        <span x-text="filtersOpen ? 'بستن فیلترها' : 'فیلتر و لایه'"></span>
                    </button>
                </div>

                <!-- Desktop Quick Theme, Filter & Layer Controls -->
                <div class="hidden sm:flex items-center gap-2 flex-wrap">
                    <div class="join flex-wrap">
                        <button type="button" @click="setFilter('all')" :class="filter === 'all' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">همه</button>
                        <button type="button" @click="setFilter('own')" :class="filter === 'own' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">ناوگان من</button>
                        <button type="button" @click="setFilter('passenger')" :class="filter === 'passenger' ? 'btn-info font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">مسافری</button>
                        <button type="button" @click="setFilter('cargo')" :class="filter === 'cargo' ? 'btn-accent font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">باری</button>
                        <button type="button" @click="setFilter('ally')" :class="filter === 'ally' ? 'btn-info font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">متحدان</button>
                        <button type="button" @click="setFilter('alerts')" :class="filter === 'alerts' ? 'btn-error font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">اضطرار/بازگشت</button>
                    </div>

                    <input id="radar-search-desktop" name="radar_search_desktop" type="search" x-model="search" @input="applySearch()" placeholder="جستجوی پرواز / IATA / مدل..."
                           class="input input-xs input-bordered bg-base-200 dark:bg-slate-900 w-40 min-h-[32px]" />

                    <div class="flex items-center gap-2.5 flex-wrap xl:border-s xl:border-base-300 dark:xl:border-slate-800 xl:ps-2">
                        <label for="radar-toggle-routes-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-routes-d" name="show_routes_d" type="checkbox" x-model="showRoutes" @change="toggleRoutes()" class="toggle toggle-xs toggle-warning" />
                            <span>مسیرها</span>
                        </label>
                        <label for="radar-toggle-div-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-div-d" name="show_div_d" type="checkbox" x-model="showDiversions" @change="toggleDiversions()" class="toggle toggle-xs toggle-success" />
                            <span>۷۷ جایگزین</span>
                        </label>
                        <label for="radar-toggle-storms-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-storms-d" name="show_storms_d" type="checkbox" x-model="showStorms" @change="toggleStorms()" class="toggle toggle-xs toggle-secondary" />
                            <span>طوفان</span>
                        </label>
                        <label for="radar-toggle-wind-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-wind-d" name="show_wind_d" type="checkbox" x-model="showWind" @change="toggleWind()" class="toggle toggle-xs toggle-info" />
                            <span>باد</span>
                        </label>
                        <label for="radar-toggle-nfz-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-nfz-d" name="show_nfz_d" type="checkbox" x-model="showNoFlyZones" @change="toggleNoFlyZones()" class="toggle toggle-xs toggle-error" />
                            <span>تحریم</span>
                        </label>
                        <label for="radar-toggle-notam-d" class="flex items-center gap-1 cursor-pointer text-base-content/80">
                            <input id="radar-toggle-notam-d" name="show_notam_d" type="checkbox" x-model="showNotams" @change="toggleNotams()" class="toggle toggle-xs toggle-warning" />
                            <span>نوتام</span>
                        </label>
                    </div>

                    <div class="join flex-wrap">
                        <button type="button" @click="setMapTheme('dark')" :class="mapTheme === 'dark' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">تاریک</button>
                        <button type="button" @click="setMapTheme('light')" :class="mapTheme === 'light' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">روز</button>
                        <button type="button" @click="setMapTheme('satellite')" :class="mapTheme === 'satellite' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost'" class="btn btn-xs join-item min-h-[32px]">ماهواره</button>
                    </div>
                </div>
            </div>

            <!-- Mobile Collapsible Controls -->
            <div x-show="filtersOpen" x-cloak class="sm:hidden pt-2 border-t border-base-300 space-y-2.5">
                <div class="grid grid-cols-3 gap-1.5">
                    <button type="button" @click="setFilter('all')" :class="filter === 'all' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">همه</button>
                    <button type="button" @click="setFilter('own')" :class="filter === 'own' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">من</button>
                    <button type="button" @click="setFilter('passenger')" :class="filter === 'passenger' ? 'btn-info font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">مسافری</button>
                    <button type="button" @click="setFilter('cargo')" :class="filter === 'cargo' ? 'btn-accent font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">باری</button>
                    <button type="button" @click="setFilter('ally')" :class="filter === 'ally' ? 'btn-info font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">متحدان</button>
                    <button type="button" @click="setFilter('alerts')" :class="filter === 'alerts' ? 'btn-error font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">اضطرار</button>
                </div>

                <input id="radar-search-mobile" name="radar_search_mobile" type="search" x-model="search" @input="applySearch()" placeholder="جستجوی پرواز، IATA یا مدل..."
                       class="input input-sm input-bordered bg-base-200 dark:bg-slate-900 w-full min-h-[40px]" />

                <div class="grid grid-cols-3 gap-2 text-[11px]">
                    <label for="radar-toggle-routes-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-routes-m" type="checkbox" x-model="showRoutes" @change="toggleRoutes()" class="toggle toggle-xs toggle-warning" /><span>مسیرها</span></label>
                    <label for="radar-toggle-div-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-div-m" type="checkbox" x-model="showDiversions" @change="toggleDiversions()" class="toggle toggle-xs toggle-success" /><span>۷۷ جایگزین</span></label>
                    <label for="radar-toggle-storms-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-storms-m" type="checkbox" x-model="showStorms" @change="toggleStorms()" class="toggle toggle-xs toggle-secondary" /><span>طوفان</span></label>
                    <label for="radar-toggle-wind-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-wind-m" type="checkbox" x-model="showWind" @change="toggleWind()" class="toggle toggle-xs toggle-info" /><span>باد</span></label>
                    <label for="radar-toggle-nfz-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-nfz-m" type="checkbox" x-model="showNoFlyZones" @change="toggleNoFlyZones()" class="toggle toggle-xs toggle-error" /><span>تحریم</span></label>
                    <label for="radar-toggle-notam-m" class="flex items-center gap-1 cursor-pointer min-h-[32px]"><input id="radar-toggle-notam-m" type="checkbox" x-model="showNotams" @change="toggleNotams()" class="toggle toggle-xs toggle-warning" /><span>نوتام</span></label>
                </div>

                <div class="grid grid-cols-3 gap-1.5">
                    <button type="button" @click="setMapTheme('dark')" :class="mapTheme === 'dark' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">رادار تاریک</button>
                    <button type="button" @click="setMapTheme('light')" :class="mapTheme === 'light' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">روز</button>
                    <button type="button" @click="setMapTheme('satellite')" :class="mapTheme === 'satellite' ? 'btn-warning text-slate-950 font-bold' : 'btn-ghost border border-base-300'" class="btn btn-xs min-h-[40px]">ماهواره</button>
                </div>
            </div>
        </div>

        <!-- Split Layout: Live Active Flights Sidebar + WebGL Map -->
        <div class="grid grid-cols-1 lg:grid-cols-[340px_1fr]">
            <!-- Desktop Side Panel: Live Active Flights List -->
            <aside class="hidden lg:flex flex-col bg-base-100 dark:bg-slate-950/90 border-e border-base-300 dark:border-slate-800 fr24-flights-sidebar" aria-label="لیست پروازهای فعلی رادار">
                <div class="px-3.5 py-2.5 border-b border-base-300 dark:border-slate-800 flex items-center justify-between gap-2 shrink-0 bg-base-200/50 dark:bg-slate-900/60">
                    <div class="flex items-center gap-2 min-w-0">
                        <x-icon name="plane" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span class="font-black text-xs text-base-content truncate">پروازهای فعال روی رادار</span>
                    </div>
                    <span class="badge badge-sm badge-warning text-slate-950 font-black tabular-nums-ltr" x-text="visibleFlights.length"></span>
                </div>

                <div class="flex-1 overflow-y-auto p-2.5 space-y-2">
                    <template x-if="visibleFlights.length === 0">
                        <div class="py-12 px-4 text-center space-y-1.5">
                            <div class="text-xs font-bold text-base-content/75">هیچ پرواز فعالی با فیلتر انتخابی روی رادار نیست.</div>
                            <div class="text-[11px] text-base-content/70">از صفحه «عملیات پرواز» خط جدید بسازید یا فیلتر را روی «همه» بگذارید.</div>
                        </div>
                    </template>

                    <template x-for="fl in visibleFlights" :key="fl.id">
                        <button type="button"
                                @click="selectFlightFromList(fl.id)"
                                :class="selectedFlight && selectedFlight.id === fl.id
                                    ? 'border-amber-500 ring-2 ring-amber-400/50 bg-amber-500/10'
                                    : ((fl.emergency_type || fl.is_diverting || fl.is_returning) ? 'border-error/60 bg-error/10 hover:border-error' : 'border-base-300 bg-base-200/45 hover:border-amber-500/50 hover:bg-base-200/80')"
                                class="w-full text-start rounded-xl border p-2.5 transition-all cursor-pointer block space-y-2">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <img :src="fl.airline_logo" :alt="fl.airline_name"
                                         class="w-8 h-8 object-contain rounded-lg bg-white p-0.5 border border-base-300 shrink-0" />
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1 flex-wrap">
                                            <span class="font-black text-xs text-base-content tabular-nums-ltr" x-text="fl.flight_number"></span>
                                            <span class="badge badge-xs font-bold"
                                                  :class="flightModeBadgeClass(fl)"
                                                  x-text="flightModeShortLabel(fl)"></span>
                                            <template x-if="fl.is_mine">
                                                <span class="badge badge-xs badge-warning text-slate-950 font-black">من</span>
                                            </template>
                                        </div>
                                        <div class="text-[11px] text-base-content/70 truncate" x-text="fl.airline_name + ' • ' + fl.aircraft_name"></div>
                                    </div>
                                </div>
                                <span class="text-[10px] font-black tabular-nums-ltr shrink-0 text-base-content/70" x-text="formatCountdown(fl.live_remaining_sec ?? 0)"></span>
                            </div>

                            <div class="flex items-center justify-between gap-2 text-[11px]">
                                <div class="min-w-0 truncate">
                                    <template x-if="fl.is_diverting">
                                        <span class="font-black text-red-700 dark:text-rose-400 inline-flex items-center gap-1">
                                            <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                                            <span>تغییر مسیر اضطراری به <bdi dir="ltr" class="tabular-nums-ltr" x-text="fl.diverted_to_iata || 'جایگزین'"></bdi></span>
                                        </span>
                                    </template>
                                    <template x-if="!fl.is_diverting && fl.is_returning">
                                        <span class="font-black text-red-700 dark:text-rose-400">↩ بازگشت به <span x-text="fl.origin.city_fa"></span> (<bdi dir="ltr" class="tabular-nums-ltr" x-text="fl.origin.iata"></bdi>)</span>
                                    </template>
                                    <template x-if="!fl.is_diverting && !fl.is_returning">
                                        <span class="font-bold text-base-content">
                                            <span class="route-code-ltr font-black text-amber-700 dark:text-amber-400" x-text="fl.origin.iata + ' → ' + fl.destination.iata"></span>
                                            <span class="text-base-content/70 ms-1" x-text="fl.origin.city_fa + ' ← ' + fl.destination.city_fa"></span>
                                        </span>
                                    </template>
                                </div>
                                <span class="text-[10px] font-bold tabular-nums-ltr shrink-0 text-base-content/75" x-text="(fl.live_progress ?? 0) + '%'"></span>
                            </div>

                            <progress class="progress w-full h-1.5"
                                      :class="(fl.emergency_type || fl.is_diverting || fl.is_returning) ? 'progress-error' : (fl.is_ferry ? 'progress-secondary' : (fl.is_mine ? 'progress-warning' : 'progress-info'))"
                                      :value="fl.live_progress ?? 0" max="100"></progress>

                            <div class="flex items-center gap-1 flex-wrap">
                                <span class="badge badge-xs font-bold"
                                      :class="(fl.emergency_type || fl.is_diverting || fl.is_returning) ? 'badge-error' : (fl.is_holding ? 'badge-warning text-slate-950' : (fl.status === 'boarding' ? 'badge-info' : (fl.status === 'offboarding' ? 'badge-success' : 'badge-ghost border border-base-300')))"
                                      x-text="fl.live_phase_fa || fl.status_fa"></span>
                                <span class="badge badge-xs badge-ghost border border-base-300 tabular-nums-ltr"><bdi dir="ltr" x-text="(fl.gs_kts ?? fl.live_speed_kts ?? 0) + ' kts'"></bdi></span>
                                <template x-if="fl.emergency_type">
                                    <span class="badge badge-xs badge-error font-black animate-pulse gap-1">
                                        <x-icon name="shield-alert" class="w-3 h-3 shrink-0" />
                                        <bdi dir="ltr" x-text="fl.squawk_code === '7700' ? 'MAYDAY 7700' : 'PAN-PAN'"></bdi>
                                    </span>
                                </template>
                                <template x-if="fl.tcas_active">
                                    <span class="badge badge-xs badge-warning text-slate-950 font-black gap-1">
                                        <x-icon name="alert" class="w-3 h-3 shrink-0" />
                                        <span>TCAS</span>
                                    </span>
                                </template>
                                <template x-if="fl.is_holding">
                                    <span class="badge badge-xs badge-warning text-slate-950 font-bold gap-1">
                                        <x-icon name="compass" class="w-3 h-3 shrink-0" />
                                        <span>HOLD</span>
                                    </span>
                                </template>
                                <template x-if="fl.detour_distance_km > 0">
                                    <span class="badge badge-xs badge-warning text-slate-950 font-black tabular-nums-ltr"><bdi dir="ltr" x-text="'+' + fl.detour_distance_km + 'km'"></bdi></span>
                                </template>
                            </div>
                        </button>
                    </template>
                </div>
            </aside>

            <!-- MapLibre WebGL Canvas + Upgraded Telemetry/Pilot Deck & Airport Tower Panel -->
            <div class="relative min-w-0">
                <div id="fr24-live-map" class="fr24-map-canvas"></div>

                <!-- Clicked Diversion Airport Quick Info Chip -->
                <div x-show="selectedDiversionPin && !selectedFlight && !selectedAirport" x-cloak
                     class="absolute top-3 left-3 z-20 w-72 max-w-[calc(100%-1.5rem)] rounded-2xl bg-base-100/95 dark:bg-slate-950/95 border border-emerald-500/50 p-3.5 shadow-2xl text-xs space-y-2 backdrop-blur">
                    <template x-if="selectedDiversionPin">
                        <div>
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-1.5 min-w-0">
                                    <span class="badge badge-success badge-sm font-black tabular-nums-ltr" x-text="selectedDiversionPin.iata"></span>
                                    <span class="font-black text-base-content truncate" x-text="selectedDiversionPin.city_fa || selectedDiversionPin.name_fa"></span>
                                </div>
                                <button type="button" @click="selectedDiversionPin = null" aria-label="بستن پنل فرودگاه جایگزین" class="btn btn-xs btn-ghost btn-circle min-h-[38px] min-w-[38px]">
                                    <x-icon name="close" class="w-4 h-4" />
                                </button>
                            </div>
                            <div class="text-[11px] text-base-content/75 mt-1">
                                <span x-text="selectedDiversionPin.name_fa"></span>
                                (<bdi dir="ltr" class="tabular-nums-ltr" x-text="selectedDiversionPin.icao"></bdi>)
                                • <span x-text="selectedDiversionPin.country_fa"></span>
                            </div>
                            <div class="grid grid-cols-2 gap-1.5 mt-2 bg-base-200/70 rounded-lg p-2 text-[10.5px]">
                                <div>باند: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="(selectedDiversionPin.runway_length_m || 0).toLocaleString() + ' m'"></bdi></strong></div>
                                <div>ILS: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="(selectedDiversionPin.ils_category || 'CAT_I').replace(/_/g, ' ')"></bdi></strong></div>
                                <div>ارتفاع: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="(selectedDiversionPin.elevation_ft || 0) + ' ft'"></bdi></strong></div>
                                <div>فرکانس برج: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="selectedDiversionPin.tower_freq || '118.100'"></bdi></strong></div>
                            </div>
                            <template x-if="selectedDiversionPin.metar">
                                <div dir="ltr" class="mt-2 font-mono text-[10px] bg-slate-100 text-emerald-800 border border-slate-300 dark:bg-slate-900 dark:text-emerald-300 dark:border-slate-700 px-2 py-1 rounded text-left truncate" x-text="selectedDiversionPin.metar.raw_metar || ('WIND ' + selectedDiversionPin.metar.wind_dir_deg + '°/' + selectedDiversionPin.metar.wind_kts + 'kt • ' + selectedDiversionPin.metar.surface)"></div>
                            </template>
                        </div>
                    </template>
                </div>

                <!-- Desktop Overlay Legend Chip -->
                <div class="absolute bottom-3 right-3 z-10 hidden sm:flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-1.5 rounded-full bg-base-100/92 dark:bg-slate-950/90 border border-base-300 dark:border-slate-800 text-[11px] text-base-content backdrop-blur shadow-sm">
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#FACC15] border border-slate-900"></span> ناوگان من</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#22D3EE] border border-slate-900"></span> متحدان</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#FB923C] border border-slate-900"></span> بار/VIP</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#10B981] border border-slate-900"></span> ۷۷ جایگزین</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#A855F7] border border-slate-900"></span> طوفان/Ferry</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#F59E0B] border border-slate-900"></span> نوتام</span>
                    <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#EF4444] border border-slate-900"></span> اضطرار/تحریم</span>
                </div>

                <!-- Flight 4D Telemetry HUD + Interactive Pilot Command Deck -->
                <div x-show="selectedFlight" x-cloak
                     class="fr24-telemetry-panel relative w-full border-t border-base-300 md:border md:border-base-300 dark:md:border-amber-400/25 md:absolute md:top-3 md:left-3 md:z-20 md:w-[375px] md:max-h-[calc(100%-1.5rem)] md:overflow-y-auto md:rounded-2xl text-base-content shadow-2xl">
                    <template x-if="selectedFlight">
                        <div>
                            <div :class="(selectedFlight.emergency_type || selectedFlight.is_diverting || selectedFlight.is_returning) ? 'from-rose-600 to-red-700 text-white' : (selectedFlight.is_ferry ? 'from-purple-600 to-violet-600 text-white' : (selectedFlight.flight_mode === 'cargo' ? 'from-orange-500 to-amber-600 text-slate-950' : 'from-amber-400 to-amber-500 text-slate-950'))"
                                 class="bg-gradient-to-l px-4 py-2.5 flex items-center justify-between gap-2.5">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <img :src="selectedFlight.airline_logo" :alt="selectedFlight.airline_name"
                                         class="w-10 h-10 object-contain rounded-xl bg-white p-1 border border-black/15 shadow-xs shrink-0" />
                                    <div class="min-w-0">
                                        <div class="font-black text-base tabular-nums-ltr truncate" x-text="selectedFlight.flight_number + ' • ' + selectedFlight.callsign"></div>
                                        <div class="text-xs font-bold opacity-90 truncate" x-text="selectedFlight.airline_name"></div>
                                        <div class="flex items-center gap-1 flex-wrap mt-0.5">
                                            <span class="px-1.5 py-0.5 rounded bg-black/20 text-[10px] font-black" x-text="flightModeFullLabel(selectedFlight)"></span>
                                            <template x-if="selectedFlight.ai_badge">
                                                <span class="px-1.5 py-0.5 rounded bg-black/15 text-[10px] font-black" x-text="selectedFlight.ai_badge"></span>
                                            </template>
                                            <template x-if="selectedFlight.is_ferry">
                                                <span class="px-1.5 py-0.5 rounded bg-white/25 text-[10px] font-black">انتقال خالی (Ferry)</span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                                <button type="button" @click="closeFlightPanel()" class="btn btn-sm btn-circle btn-ghost min-h-[40px] min-w-[40px]" aria-label="بستن پنل پرواز">
                                    <x-icon name="close" class="w-4 h-4" />
                                </button>
                            </div>

                            <!-- Active Emergency Countdown Banner -->
                            <template x-if="selectedFlight.emergency_type || selectedFlight.is_diverting">
                                <div class="bg-red-600/20 border-b border-red-500/60 px-3.5 py-2.5 text-xs text-red-900 dark:text-rose-100 space-y-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-black animate-pulse inline-flex items-center gap-1.5">
                                            <x-icon name="shield-alert" class="w-4 h-4 shrink-0" />
                                            <span><bdi dir="ltr" x-text="selectedFlight.squawk_code === '7700' ? 'MAYDAY 7700' : 'PAN-PAN'"></bdi> — <span x-text="selectedFlight.emergency_type_fa || 'وضعیت اضطراری فعال'"></span></span>
                                        </span>
                                        <template x-if="selectedFlight.emergency_deadline_ms">
                                            <span class="badge badge-error badge-sm font-black tabular-nums-ltr">مهلت: <bdi dir="ltr" class="ms-1" x-text="formatCountdown(Math.max(0, Math.round((selectedFlight.emergency_deadline_ms - nowTickMs) / 1000)))"></bdi></span>
                                        </template>
                                    </div>
                                    <template x-if="selectedFlight.diverted_to_iata">
                                        <div class="text-[11px] font-bold">در حال تغییر مسیر اضطراری به فرودگاه <span x-text="selectedFlight.diverted_to_name_fa || ''"></span> (<bdi dir="ltr" class="tabular-nums-ltr" x-text="selectedFlight.diverted_to_iata"></bdi>)</div>
                                    </template>
                                </div>
                            </template>

                            <!-- Holding Banner -->
                            <template x-if="selectedFlight.is_holding">
                                <div class="bg-amber-500/20 border-b border-amber-500/50 px-3.5 py-2 text-xs text-amber-950 dark:text-amber-100 flex items-center justify-between gap-2">
                                    <span class="font-black inline-flex items-center gap-1.5">
                                        <x-icon name="compass" class="w-4 h-4 shrink-0" />
                                        <span>در مدار انتظار (Holding Pattern)</span>
                                    </span>
                                    <template x-if="selectedFlight.holding_until_ms">
                                        <span class="badge badge-warning badge-xs text-slate-950 font-black tabular-nums-ltr" x-text="formatCountdown(Math.max(0, Math.round((selectedFlight.holding_until_ms - nowTickMs) / 1000)))"></span>
                                    </template>
                                </div>
                            </template>

                            <!-- TCAS Active Conflict Resolution Banner -->
                            <template x-if="selectedFlight.tcas_active">
                                <div class="bg-amber-500/20 border-b border-amber-500/50 px-3.5 py-2 text-xs text-amber-950 dark:text-amber-200 space-y-0.5">
                                    <div class="font-black inline-flex items-center gap-1.5">
                                        <x-icon name="alert" class="w-4 h-4 shrink-0" />
                                        <span>هشدار ضدبرخورد TCAS II فعال است</span>
                                    </div>
                                    <div class="text-[11px]">جداسازی عمودی RVSM: <bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="(selectedFlight.tcas_altitude_offset_ft >= 0 ? '+' : '') + selectedFlight.tcas_altitude_offset_ft + ' ft'"></bdi></div>
                                </div>
                            </template>

                            <!-- RTB Alert Banner -->
                            <template x-if="selectedFlight.is_returning">
                                <div class="bg-error/15 border-b border-error/35 px-3.5 py-2.5 text-xs text-red-800 dark:text-rose-200 space-y-0.5">
                                    <div class="font-black">↩ پرواز در حال بازگشت به مبدأ (RTB)</div>
                                    <div class="text-[11px] leading-relaxed" x-text="selectedFlight.return_reason_fa || 'بازگشت به فرودگاه مبدأ'"></div>
                                </div>
                            </template>

                            <!-- Detour Alert Banner -->
                            <template x-if="selectedFlight.detour_distance_km > 0">
                                <div class="bg-warning/15 border-b border-warning/35 px-3.5 py-2 text-xs text-amber-900 dark:text-amber-200 space-y-1">
                                    <div class="font-black flex items-center justify-between gap-2">
                                        <span class="inline-flex items-center gap-1.5">
                                            <x-icon name="ban" class="w-4 h-4 shrink-0" />
                                            <span>دور زدن حریم هوایی بسته</span>
                                        </span>
                                        <bdi dir="ltr" class="tabular-nums-ltr font-black" x-text="'+' + selectedFlight.detour_distance_km.toLocaleString() + ' km'"></bdi>
                                    </div>
                                    <div class="text-[11px] flex flex-wrap gap-x-3 gap-y-0.5">
                                        <span>سوخت اضافه: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="'$' + (selectedFlight.detour_fuel_cost || 0).toLocaleString()"></bdi></strong></span>
                                        <span>زمان اضافه: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="'+' + (selectedFlight.detour_minutes || 0) + 'm'"></bdi></strong></span>
                                    </div>
                                </div>
                            </template>

                            <!-- Norebbo Side-View Illustration -->
                            <div class="aircraft-stage h-24 px-4 py-2 border-b border-base-300 relative">
                                <img :src="selectedFlight.aircraft_image" :alt="selectedFlight.aircraft_name" class="max-h-20 object-contain" />
                                <span class="absolute bottom-1.5 left-2 text-[10px] font-bold text-slate-700 bg-slate-100/95 border border-slate-200 px-1.5 py-0.5 rounded" x-text="selectedFlight.aircraft_name"></span>
                            </div>

                            <div class="p-3.5 space-y-3 text-xs">
                                <!-- Route Progress Bar + Active Runways & Gate -->
                                <div class="flex items-center justify-between gap-2">
                                    <div class="text-center">
                                        <div class="text-lg font-black text-base-content tabular-nums-ltr" x-text="selectedFlight.origin.iata"></div>
                                        <div class="text-[10px] text-base-content/70" x-text="selectedFlight.origin.city_fa"></div>
                                        <template x-if="selectedFlight.active_runway_dep">
                                            <div class="text-[9.5px] font-bold text-amber-700 dark:text-amber-400 tabular-nums-ltr" x-text="'RWY ' + selectedFlight.active_runway_dep"></div>
                                        </template>
                                    </div>
                                    <div class="flex-1 px-2">
                                        <div class="flex justify-between text-[10px] font-bold mb-1"
                                             :class="(selectedFlight.emergency_type || selectedFlight.is_returning || selectedFlight.is_diverting) ? 'text-red-700 dark:text-rose-400' : 'text-amber-700 dark:text-amber-400'">
                                            <span x-text="selectedFlight.live_phase_fa || selectedFlight.status_fa"></span>
                                            <span class="tabular-nums-ltr" x-text="(selectedFlight.live_progress ?? 0) + '%'"></span>
                                        </div>
                                        <progress class="progress w-full h-2"
                                                  :class="(selectedFlight.emergency_type || selectedFlight.is_returning || selectedFlight.is_diverting) ? 'progress-error' : 'progress-warning'"
                                                  :value="selectedFlight.live_progress ?? 0" max="100"></progress>
                                        <div class="text-[10px] text-base-content/70 text-center mt-1 tabular-nums-ltr flex items-center justify-center gap-2">
                                            <bdi dir="ltr" x-text="selectedFlight.distance_km.toLocaleString() + ' km'"></bdi>
                                            <template x-if="selectedFlight.assigned_gate_code">
                                                <span class="badge badge-xs badge-ghost border border-base-300">گیت <bdi dir="ltr" class="ms-1" x-text="selectedFlight.assigned_gate_code"></bdi></span>
                                            </template>
                                        </div>
                                    </div>
                                    <div class="text-center">
                                        <div class="text-lg font-black text-base-content tabular-nums-ltr" x-text="selectedFlight.diverted_to_iata || selectedFlight.destination.iata"></div>
                                        <div class="text-[10px] text-base-content/70" x-text="selectedFlight.diverted_to_name_fa || selectedFlight.destination.city_fa"></div>
                                        <template x-if="selectedFlight.active_runway_arr">
                                            <div class="text-[9.5px] font-bold text-sky-700 dark:text-cyan-400 tabular-nums-ltr" x-text="'RWY ' + selectedFlight.active_runway_arr"></div>
                                        </template>
                                    </div>
                                </div>

                                <!-- Live Phase & Transponder Squawk Row -->
                                <div class="flex items-center justify-between gap-2 flex-wrap bg-base-200/70 rounded-xl px-2.5 py-1.5 border border-base-300">
                                    <span class="font-black text-[11px] text-amber-700 dark:text-amber-400 truncate" x-text="selectedFlight.live_phase_fa || selectedFlight.status_fa"></span>
                                    <span class="badge badge-xs font-black tabular-nums-ltr"
                                          :class="selectedFlight.squawk_code === '7700' ? 'badge-error animate-pulse' : 'badge-ghost border border-base-300'"
                                          x-text="'SQK ' + (selectedFlight.squawk_code || '2401')"></span>
                                </div>

                                <!-- Upgraded 4D Live Aviation Telemetry HUD -->
                                <div class="grid grid-cols-3 gap-1.5">
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70">ارتفاع (ALT)</div>
                                        <div class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr" x-text="(selectedFlight.live_altitude_ft ?? 0).toLocaleString() + ' ft'"></bdi></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70">نرخ عمودی (V/S)</div>
                                        <div class="font-black tabular-nums-ltr"
                                             :class="(selectedFlight.vs_fpm ?? 0) > 50 ? 'text-emerald-700 dark:text-emerald-400' : ((selectedFlight.vs_fpm ?? 0) < -50 ? 'text-orange-700 dark:text-orange-400' : 'text-base-content')">
                                            <bdi dir="ltr" x-text="((selectedFlight.vs_fpm ?? 0) > 0 ? '+' : '') + (selectedFlight.vs_fpm ?? 0) + ' fpm'"></bdi>
                                        </div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70">سرعت Mach</div>
                                        <div class="font-black text-purple-700 dark:text-purple-400 tabular-nums-ltr"><bdi dir="ltr" x-text="(isSelectedFlightOnGround() && (selectedFlight.gs_kts ?? selectedFlight.live_speed_kts ?? 0) < 15) ? '—' : ('M ' + Number(selectedFlight.mach || 0).toFixed(2))"></bdi></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70">IAS / TAS</div>
                                        <div class="font-bold text-base-content tabular-nums-ltr text-[11px]"><bdi dir="ltr" x-text="(isSelectedFlightOnGround() && (selectedFlight.gs_kts ?? selectedFlight.live_speed_kts ?? 0) < 15) ? '— / —' : ((selectedFlight.ias_kts ?? 0) + ' / ' + (selectedFlight.tas_kts ?? 0))"></bdi></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70">سرعت زمینی (GS)</div>
                                        <div class="font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr" x-text="(selectedFlight.gs_kts ?? selectedFlight.live_speed_kts ?? 0) + ' kts'"></bdi></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-xl p-2 text-center border border-base-300">
                                        <div class="text-[9.5px] text-base-content/70" x-text="isSelectedFlightOnGround() ? 'باد سطحی METAR' : 'باد / Bank'"></div>
                                        <div class="font-bold text-base-content tabular-nums-ltr text-[10.5px]"><bdi dir="ltr" x-text="formatWindOrBank(selectedFlight)"></bdi></div>
                                    </div>
                                </div>

                                <!-- Live Onboard Fuel Tank Gauge -->
                                <template x-if="selectedFlight.fuel">
                                    <div class="rounded-xl p-2.5 border space-y-1.5"
                                         :class="selectedFlight.fuel.is_mayday ? 'bg-error/15 border-error/60' : (selectedFlight.fuel.is_low ? 'bg-warning/15 border-warning/50' : 'bg-base-200/70 border-base-300')">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-black text-[11px] inline-flex items-center gap-1"
                                                  :class="selectedFlight.fuel.is_mayday ? 'text-red-700 dark:text-rose-400 animate-pulse' : 'text-base-content'">
                                                <template x-if="selectedFlight.fuel.is_mayday">
                                                    <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                                                </template>
                                                <span x-text="selectedFlight.fuel.is_mayday ? 'MAYDAY FUEL — اضطراری سوخت!' : 'سوخت باقیمانده باک'"></span>
                                            </span>
                                            <span class="font-black text-xs tabular-nums-ltr"
                                                  :class="selectedFlight.fuel.is_mayday ? 'text-red-700 dark:text-rose-400' : (selectedFlight.fuel.is_low ? 'text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400')"
                                                  x-text="selectedFlight.fuel.remaining_pct + '%'"></span>
                                        </div>
                                        <progress class="progress w-full h-2"
                                                  :class="selectedFlight.fuel.is_mayday ? 'progress-error' : (selectedFlight.fuel.is_low ? 'progress-warning' : 'progress-success')"
                                                  :value="selectedFlight.fuel.remaining_pct" max="100"></progress>
                                        <div class="flex items-center justify-between gap-2 text-[10px] text-base-content/75 flex-wrap">
                                            <bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="selectedFlight.fuel.remaining_kg.toLocaleString() + ' / ' + selectedFlight.fuel.loaded_kg.toLocaleString() + ' kg'"></bdi>
                                            <span>مداومت <bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="'~' + selectedFlight.fuel.endurance_game_minutes + 'm'"></bdi></span>
                                        </div>
                                    </div>
                                </template>

                                <!-- Strict 2-Mode Load Box (ZERO mixing!) -->
                                <div class="bg-base-200/60 rounded-xl p-2.5 border border-base-300 flex items-center justify-between gap-2">
                                    <template x-if="selectedFlight.flight_mode === 'cargo'">
                                        <div class="w-full flex items-center justify-between">
                                            <span class="text-[11px] text-base-content/75">محموله باری (CARGO خالص)</span>
                                            <strong class="font-black text-orange-700 dark:text-orange-400 tabular-nums-ltr"><bdi dir="ltr" x-text="selectedFlight.cargo_kg.toLocaleString() + ' / ' + selectedFlight.cargo_cap_kg.toLocaleString() + ' kg'"></bdi></strong>
                                        </div>
                                    </template>
                                    <template x-if="selectedFlight.flight_mode !== 'cargo'">
                                        <div class="w-full flex items-center justify-between">
                                            <span class="text-[11px] text-base-content/75" x-text="selectedFlight.service_tier === 'vip' ? 'مسافران VIP اختصاصی' : 'مسافران (صرفاً مسافری)'"></span>
                                            <strong class="font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr" x-text="selectedFlight.pax + ' / ' + selectedFlight.seat_cap + (selectedFlight.transit_pax > 0 ? ' (+' + selectedFlight.transit_pax + ' TR)' : '')"></bdi></strong>
                                        </div>
                                    </template>
                                </div>

                                <!-- Ground / Paused Informative Notice when own flight cannot take airborne commands -->
                                <template x-if="selectedFlight.is_mine && !canCommandSelectedFlight() && !['landed', 'cancelled', 'crashed'].includes(selectedFlight.status)">
                                    <div class="rounded-xl border border-base-300 bg-base-200/75 px-3 py-2.5 text-[11px] text-base-content/80 space-y-1">
                                        <div class="font-black text-base-content flex items-center gap-1.5">
                                            <template x-if="matchIsPaused">
                                                <x-icon name="lock" class="w-3.5 h-3.5 shrink-0 text-amber-700 dark:text-amber-400" />
                                            </template>
                                            <template x-if="!matchIsPaused">
                                                <x-icon name="runway" class="w-3.5 h-3.5 shrink-0 text-sky-700 dark:text-cyan-400" />
                                            </template>
                                            <span x-text="matchIsPaused ? 'مسابقه متوقف‌شده (PAUSED)' : 'عملیات زمینی فعال — فرمان‌های هوایی قفل هستند'"></span>
                                        </div>
                                        <p class="leading-relaxed text-[10.5px] text-base-content/75"
                                           x-text="matchIsPaused
                                               ? 'تا زمان ادامه مسابقه، ارسال دستورات پروازی و برج مراقبت غیرفعال است.'
                                               : ('وضعیت فعلی: ' + (selectedFlight.live_phase_fa || selectedFlight.status_fa) + '. پنل فرماندهی خلبان (صعود FL، سرعت، DCT، طوفان و اضطرار) بلافاصله پس از برخاستن از باند در هوا فعال می‌شود.')">
                                        </p>
                                    </div>
                                </template>

                                <!-- INTERACTIVE PILOT COMMAND DECK (Selected Own Airborne Flight ONLY) -->
                                <template x-if="canCommandSelectedFlight()">
                                    <div data-tour="pilot-command-deck" class="rounded-xl border border-sky-500/45 bg-sky-500/5 p-3 space-y-2.5">
                                        <div class="flex items-center justify-between gap-2 flex-wrap">
                                            <span class="font-black text-[11px] text-sky-700 dark:text-cyan-400 inline-flex items-center gap-1.5">
                                                <x-icon name="compass" class="w-3.5 h-3.5 shrink-0" />
                                                <span>پنل فرماندهی خلبان (Pilot Command Deck)</span>
                                            </span>
                                            <div class="flex items-center gap-1">
                                                <span class="badge badge-xs badge-ghost border border-base-300 font-bold tabular-nums-ltr">
                                                    <bdi dir="ltr" x-text="'FL' + Math.round(currentCruiseAltFt() / 100) + ' / MAX FL' + Math.round(maxCruiseAltFt() / 100)"></bdi>
                                                </span>
                                                <span class="badge badge-xs badge-info font-bold tabular-nums-ltr"><bdi dir="ltr" x-text="'HDG ' + (selectedFlight.live_heading ?? selectedFlight.bearing) + '°'"></bdi></span>
                                            </div>
                                        </div>

                                        <!-- Step-Climb / Descent (Clamped to Aircraft Ceiling & Sends BOTH target_alt_ft + target_fl) -->
                                        <div class="grid grid-cols-2 gap-1.5">
                                            <button type="button"
                                                    :disabled="cmdBusy || !canStepClimbUp() || commandCooldown('step_climb_fl') > 0 || isCommandPending('step_climb_fl')"
                                                    @click="sendStepClimb(2000)"
                                                    :title="canStepClimbUp() ? 'درخواست صعود ۲۰۰۰ فوت به برج مراقبت' : ('به سقف پروازی FL' + Math.round(maxCruiseAltFt() / 100) + ' رسیده‌اید')"
                                                    class="btn btn-xs btn-outline border-sky-500/50 text-sky-700 dark:text-cyan-300 font-bold min-h-[38px]">
                                                <span x-text="commandCooldown('step_climb_fl') > 0 ? ('▲ صعود (' + commandCooldown('step_climb_fl') + 's)') : (!canStepClimbUp() ? '▲ در سقف FL' : '▲ صعود FL (+2000ft)')"></span>
                                            </button>
                                            <button type="button"
                                                    :disabled="cmdBusy || !canStepClimbDown() || commandCooldown('step_climb_fl') > 0 || isCommandPending('step_climb_fl')"
                                                    @click="sendStepClimb(-2000)"
                                                    :title="canStepClimbDown() ? 'درخواست نزول ۲۰۰۰ فوت به برج مراقبت' : ('در حداقل ارتفاع کروز FL' + Math.round(minCruiseAltFt() / 100) + ' هستید')"
                                                    class="btn btn-xs btn-outline border-sky-500/50 text-sky-700 dark:text-cyan-300 font-bold min-h-[38px]">
                                                <span x-text="commandCooldown('step_climb_fl') > 0 ? ('▼ نزول (' + commandCooldown('step_climb_fl') + 's)') : (!canStepClimbDown() ? '▼ حداقل FL' : '▼ نزول FL (-2000ft)')"></span>
                                            </button>
                                        </div>

                                        <!-- 3-Mode Non-Compounding Speed Selector (ECON / Normal / High Speed) -->
                                        <div class="space-y-1">
                                            <div class="flex items-center justify-between text-[10px] text-base-content/75">
                                                <span class="font-bold">حالت سرعت کروز (بدون اثر ترکیبی)</span>
                                                <span class="tabular-nums-ltr font-bold" x-show="commandCooldown('speed_change') > 0">کول‌داون <bdi dir="ltr" x-text="commandCooldown('speed_change') + 's'"></bdi></span>
                                            </div>
                                            <div class="grid grid-cols-3 gap-1.5">
                                                <button type="button"
                                                        :disabled="cmdBusy || activeSpeedMode() === 'econ' || commandCooldown('speed_change') > 0 || isCommandPending('speed_change')"
                                                        :aria-pressed="activeSpeedMode() === 'econ'"
                                                        @click="sendPilotAtcRequest('speed_change', { speed_mode: 'econ' })"
                                                        :class="activeSpeedMode() === 'econ' ? 'bg-emerald-700 text-white border-emerald-700 dark:bg-emerald-500 dark:text-slate-950 dark:border-emerald-400 font-black disabled:opacity-100 disabled:bg-emerald-700 disabled:text-white dark:disabled:bg-emerald-500 dark:disabled:text-slate-950' : 'btn-outline border-base-300 text-base-content font-bold'"
                                                        class="btn btn-xs min-h-[38px] gap-1">
                                                    <x-icon name="sparkles" class="w-3.5 h-3.5 shrink-0" />
                                                    <span>ECON</span>
                                                </button>
                                                <button type="button"
                                                        :disabled="cmdBusy || activeSpeedMode() === 'normal' || commandCooldown('speed_change') > 0 || isCommandPending('speed_change')"
                                                        :aria-pressed="activeSpeedMode() === 'normal'"
                                                        @click="sendPilotAtcRequest('speed_change', { speed_mode: 'normal' })"
                                                        :class="activeSpeedMode() === 'normal' ? 'bg-sky-700 text-white border-sky-700 dark:bg-sky-500 dark:text-slate-950 dark:border-sky-400 font-black disabled:opacity-100 disabled:bg-sky-700 disabled:text-white dark:disabled:bg-sky-500 dark:disabled:text-slate-950' : 'btn-outline border-base-300 text-base-content font-bold'"
                                                        class="btn btn-xs min-h-[38px] gap-1">
                                                    <x-icon name="scale" class="w-3.5 h-3.5 shrink-0" />
                                                    <span>عادی</span>
                                                </button>
                                                <button type="button"
                                                        :disabled="cmdBusy || activeSpeedMode() === 'high_speed' || commandCooldown('speed_change') > 0 || isCommandPending('speed_change')"
                                                        :aria-pressed="activeSpeedMode() === 'high_speed'"
                                                        @click="sendPilotAtcRequest('speed_change', { speed_mode: 'high_speed' })"
                                                        :class="activeSpeedMode() === 'high_speed' ? 'bg-amber-600 text-white border-amber-600 dark:bg-amber-400 dark:text-slate-950 dark:border-amber-300 font-black disabled:opacity-100 disabled:bg-amber-600 disabled:text-white dark:disabled:bg-amber-400 dark:disabled:text-slate-950' : 'btn-outline border-amber-500/50 text-amber-700 dark:text-amber-300 font-bold'"
                                                        class="btn btn-xs min-h-[38px] gap-1">
                                                    <x-icon name="fast-forward" class="w-3.5 h-3.5 shrink-0" />
                                                    <span>سریع</span>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Context-Aware Route, Weather, Priority & Holding Controls -->
                                        <div class="grid grid-cols-2 gap-1.5">
                                            <button type="button"
                                                    :disabled="cmdBusy || Boolean(selectedFlight.is_direct_already) || commandCooldown('direct_to') > 0 || isCommandPending('direct_to')"
                                                    @click="sendPilotAtcRequest('direct_to', {})"
                                                    :title="selectedFlight.is_direct_already ? 'مسیر پرواز همین الان مستقیم است' : 'درخواست مسیر مستقیم به مقصد'"
                                                    class="btn btn-xs btn-outline border-emerald-500/50 text-emerald-700 dark:text-emerald-300 font-bold min-h-[38px] gap-1">
                                                <x-icon name="arrow-right" class="w-3.5 h-3.5 shrink-0" />
                                                <span x-text="commandCooldown('direct_to') > 0 ? ('DCT (' + commandCooldown('direct_to') + 's)') : (selectedFlight.is_direct_already ? 'مسیر مستقیم است' : 'مسیر مستقیم (DCT)')"></span>
                                            </button>
                                            <button type="button"
                                                    :disabled="cmdBusy || !selectedFlight.is_storm_ahead || commandCooldown('weather_deviation') > 0 || isCommandPending('weather_deviation')"
                                                    @click="sendPilotAtcRequest('weather_deviation', {})"
                                                    :title="selectedFlight.is_storm_ahead ? 'دور زدن سلول طوفان پیش‌رو' : 'سلول طوفانی در مسیر پیش‌رو وجود ندارد'"
                                                    class="btn btn-xs btn-outline border-purple-500/50 text-purple-700 dark:text-purple-300 font-bold min-h-[38px] gap-1">
                                                <x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />
                                                <span x-text="commandCooldown('weather_deviation') > 0 ? ('طوفان (' + commandCooldown('weather_deviation') + 's)') : (!selectedFlight.is_storm_ahead ? 'طوفانی در مسیر نیست' : 'انحراف از طوفان')"></span>
                                            </button>
                                            <button type="button"
                                                    :disabled="cmdBusy || Boolean(selectedFlight.has_priority_approach) || Number(selectedFlight.live_progress ?? 0) < 45 || commandCooldown('priority_approach') > 0 || isCommandPending('priority_approach')"
                                                    @click="sendPilotAtcRequest('priority_approach', {})"
                                                    :title="selectedFlight.has_priority_approach ? 'اولویت فرود قبلاً فعال شده است' : (Number(selectedFlight.live_progress ?? 0) < 45 ? 'از پیشرفت ۴۵٪ پرواز به بعد قابل درخواست است' : 'درخواست اولویت تقرب و اسلات فرود')"
                                                    class="btn btn-xs font-bold min-h-[38px] gap-1"
                                                    :class="[selectedFlight.has_priority_approach ? 'bg-emerald-700 text-white border-emerald-700 dark:bg-emerald-500 dark:text-slate-950 font-black disabled:opacity-100 disabled:bg-emerald-700 disabled:text-white dark:disabled:bg-emerald-500 dark:disabled:text-slate-950' : 'btn-outline border-amber-500/50 text-amber-700 dark:text-amber-300', selectedFlight.status === 'holding' ? '' : 'col-span-2']">
                                                <x-icon name="runway" class="w-3.5 h-3.5 shrink-0" />
                                                <span x-text="selectedFlight.has_priority_approach ? 'اولویت فرود فعال است' : (Number(selectedFlight.live_progress ?? 0) < 45 ? 'اولویت فرود (از ۴۵٪)' : (commandCooldown('priority_approach') > 0 ? ('اولویت (' + commandCooldown('priority_approach') + 's)') : 'درخواست اولویت فرود (Priority)'))"></span>
                                            </button>
                                            <template x-if="selectedFlight.status === 'holding'">
                                                <button type="button"
                                                        :disabled="cmdBusy || commandCooldown('holding_release') > 0 || isCommandPending('holding_release')"
                                                        @click="sendPilotAtcRequest('holding_release', {})"
                                                        class="btn btn-xs btn-warning text-slate-950 font-black min-h-[38px]">
                                                    خروج از هولدینگ
                                                </button>
                                            </template>
                                        </div>

                                        <!-- PAN-PAN / MAYDAY Emergency & Ranked Alternates Scanner -->
                                        <div class="pt-2 border-t border-error/30 space-y-2">
                                            <button type="button" @click="toggleDiversionPanel()"
                                                    :class="diversionPanelOpen ? 'btn-error font-black' : 'btn-outline btn-error font-black'"
                                                    class="btn btn-xs btn-block min-h-[40px] gap-1.5">
                                                <x-icon name="shield-alert" class="w-4 h-4 shrink-0" />
                                                <span x-text="diversionPanelOpen ? 'بستن پنل اضطراری و فرودگاه‌های جایگزین ▲' : 'اعلام PAN-PAN / MAYDAY و فرود اضطراری ▼'"></span>
                                            </button>

                                            <div x-show="diversionPanelOpen" x-cloak class="space-y-2 pt-1">
                                                <div>
                                                    <label for="emergency_type_select" class="text-[10.5px] font-bold text-base-content/80 block mb-1">نوع وضعیت اضطراری (ICAO)</label>
                                                    <select id="emergency_type_select" name="emergency_type" x-model="selectedEmergencyType" @change="loadDiversionOptions()"
                                                            class="select select-bordered select-xs w-full bg-base-100 min-h-[38px]">
                                                        <template x-for="et in availableEmergencyTypes()" :key="et.value">
                                                            <option :value="et.value" x-text="(et.is_mayday ? 'MAYDAY — ' : 'PAN-PAN — ') + et.label_fa"></option>
                                                        </template>
                                                    </select>
                                                </div>

                                                <template x-if="diversionLoading">
                                                    <div class="py-3 text-center text-[11px] text-base-content/75 flex items-center justify-center gap-2">
                                                        <span class="loading loading-spinner loading-xs"></span>
                                                        <span>در حال اسکن ۲۰ هاب و ۷۷ فرودگاه جایگزین...</span>
                                                    </div>
                                                </template>

                                                <template x-if="!diversionLoading && diversionOptions.length > 0">
                                                    <div class="max-h-56 overflow-y-auto space-y-1.5 pe-0.5">
                                                        <template x-for="opt in diversionOptions" :key="opt.type + '-' + opt.id">
                                                            <div class="p-2 rounded-lg border text-[10.5px] space-y-1.5"
                                                                 :class="opt.notam_is_physical_hazard ? 'border-error/40 bg-error/5 opacity-60' : (opt.is_fuel_reachable && opt.is_runway_suitable ? 'border-emerald-500/45 bg-emerald-500/5' : 'border-amber-500/45 bg-amber-500/5')">
                                                                <div class="flex items-center justify-between gap-1.5">
                                                                    <div class="flex items-center gap-1 min-w-0 flex-wrap">
                                                                        <span class="badge badge-xs font-black tabular-nums-ltr"
                                                                              :class="opt.type === 'hub' ? 'badge-info' : 'badge-success'"
                                                                              x-text="opt.iata"></span>
                                                                        <span class="font-black text-base-content truncate" x-text="opt.city_fa || opt.name_fa"></span>
                                                                        <template x-if="opt.is_etops_critical">
                                                                            <span class="badge badge-xs badge-ghost">ETOPS</span>
                                                                        </template>
                                                                    </div>
                                                                    <bdi dir="ltr" class="tabular-nums-ltr font-bold shrink-0" x-text="opt.distance_km + ' km • ' + opt.eta_game_minutes + 'm'"></bdi>
                                                                </div>

                                                                <div class="grid grid-cols-2 gap-1 text-[10px]">
                                                                    <div :class="opt.is_fuel_reachable ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400'">
                                                                        سوخت در مقصد: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="opt.fuel_remaining_at_dest_kg.toLocaleString() + ' kg'"></bdi></strong>
                                                                    </div>
                                                                    <div :class="opt.is_runway_suitable ? 'text-emerald-700 dark:text-emerald-400' : (opt.is_runway_marginal ? 'text-amber-700 dark:text-amber-400' : 'text-red-700 dark:text-rose-400')">
                                                                        باند: <strong class="tabular-nums-ltr"><bdi dir="ltr" x-text="opt.runway_length_m + ' / ' + opt.required_runway_m + 'm'"></bdi></strong>
                                                                    </div>
                                                                </div>

                                                                <div class="flex items-center justify-between gap-1 text-[10px] text-base-content/75 flex-wrap">
                                                                    <bdi dir="ltr" class="tabular-nums-ltr" x-text="(opt.metar ? (opt.metar.surface + ' • ' + opt.metar.wind_kts + 'kt • ' + (opt.metar.visibility_m || 9999) + 'm') : '') + ' • ' + (opt.ils_category || '').replace(/_/g, ' ')"></bdi>
                                                                    <span class="font-bold" x-text="opt.suitability_label_fa"></span>
                                                                </div>

                                                                <template x-if="opt.icao_mayday_override">
                                                                    <div class="text-[9.5px] font-bold text-amber-700 dark:text-amber-400 inline-flex items-center gap-1">
                                                                        <x-icon name="scale" class="w-3 h-3 shrink-0" />
                                                                        <span>اولویت بشردوستانه ICAO MAYDAY فعال است</span>
                                                                    </div>
                                                                </template>

                                                                <button type="button"
                                                                        :disabled="cmdBusy || opt.notam_is_physical_hazard"
                                                                        @click="declareEmergencyDivert(opt)"
                                                                        :class="isSelectedEmergencyMayday() ? 'btn-error' : 'btn-warning text-slate-950'"
                                                                        class="btn btn-xs btn-block font-black min-h-[38px] gap-1">
                                                                    <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                                                                    <span x-text="opt.notam_is_physical_hazard ? 'غیرقابل فرود (خطر فیزیکی)' : ((isSelectedEmergencyMayday() ? 'اعلام MAYDAY 7700' : 'اعلام PAN-PAN') + ' ← فرود در ' + opt.iata)"></span>
                                                                </button>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </template>

                                <div class="flex items-center justify-between gap-1.5 pt-1 flex-wrap">
                                    <span class="text-[11px] text-base-content/75">
                                        باقیمانده: <strong class="text-base-content tabular-nums-ltr"><bdi dir="ltr" x-text="formatCountdown(selectedFlight.live_remaining_sec ?? 0)"></bdi></strong>
                                    </span>
                                    <div class="flex items-center gap-1.5">
                                        <button type="button" @click="focusSelectedFlightRunway()"
                                                class="btn btn-xs btn-outline border-sky-500/60 text-sky-700 dark:text-cyan-300 min-h-[38px] font-bold gap-1"
                                                title="زوم مستقیم روی باند واقعی فرودگاه این پرواز">
                                            <x-icon name="runway" class="w-3.5 h-3.5 shrink-0" />
                                            <span>زوم روی باند</span>
                                        </button>
                                        <button type="button" @click="toggleFollow()"
                                                :aria-pressed="follow"
                                                :class="follow ? 'btn-warning text-slate-950 font-black' : 'btn-outline border-amber-600/50 text-amber-700 dark:text-amber-400'"
                                                class="btn btn-xs min-h-[38px] gap-1">
                                            <x-icon name="target" class="w-3.5 h-3.5" />
                                            <span x-text="follow ? 'دنبال می‌شود' : 'دنبال کردن'"></span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Per-Flight Bilingual ATC Radio Log -->
                                <div class="pt-2 border-t border-base-300 space-y-1.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-black text-[11px] text-sky-700 dark:text-cyan-400">مکالمات برج مراقبت این پرواز (ATC Radio)</span>
                                        <span class="badge badge-xs badge-ghost tabular-nums-ltr" x-text="(selectedFlight.atc_logs || []).length + ' پیام'"></span>
                                    </div>
                                    <div class="max-h-40 overflow-y-auto space-y-1.5 pe-1">
                                        <template x-if="!selectedFlight.atc_logs || selectedFlight.atc_logs.length === 0">
                                            <div class="text-[11px] text-base-content/70 bg-base-200/50 rounded-lg p-2 text-center">مکالمه رادیویی ثبت نشده است.</div>
                                        </template>
                                        <template x-for="tx in (selectedFlight.atc_logs || []).slice().reverse()" :key="tx.id">
                                            <div class="p-2 rounded-lg border text-[10.5px] space-y-0.5"
                                                 :class="tx.severity === 'danger' ? 'bg-error/10 border-error/40' : (tx.severity === 'warning' ? 'bg-warning/10 border-warning/40' : 'bg-base-200/70 border-base-300/70')">
                                                <div class="flex items-center justify-between gap-1.5">
                                                    <span class="font-black truncate"
                                                          :class="tx.speaker === 'pilot' ? 'text-emerald-700 dark:text-emerald-400' : (tx.speaker === 'tcas' ? 'text-amber-700 dark:text-amber-400' : 'text-sky-700 dark:text-cyan-400')"
                                                          x-text="tx.station_name + ' (' + tx.frequency_mhz + ')'"></span>
                                                    <span class="text-[9.5px] text-base-content/70 tabular-nums-ltr shrink-0" x-text="tx.time_hi"></span>
                                                </div>
                                                <div dir="ltr" class="font-mono text-[10px] text-base-content/90 leading-snug text-left" x-text="tx.message_en"></div>
                                                <div class="text-[10.5px] text-base-content/75 leading-snug" x-text="tx.message_fa"></div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- FR24 Airport Live Panel + METAR + Owned Hub Tower ATC Queue -->
                <div x-show="selectedAirport && !selectedFlight" x-cloak
                     class="fr24-telemetry-panel relative w-full border-t border-base-300 md:border md:border-base-300 dark:md:border-amber-400/25 md:absolute md:top-3 md:left-3 md:z-20 md:w-[370px] md:max-h-[calc(100%-1.5rem)] md:overflow-y-auto md:rounded-2xl text-base-content shadow-2xl">
                    <template x-if="selectedAirport">
                        <div>
                            <div class="bg-base-200 px-4 py-3 border-b border-base-300 flex items-center justify-between gap-2.5">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <template x-if="selectedAirport.owner_logo">
                                        <img :src="selectedAirport.owner_logo" :alt="selectedAirport.owner_name"
                                             class="w-9 h-9 object-contain rounded-lg bg-white p-1 border border-base-300 shrink-0" />
                                    </template>
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2">
                                            <span class="badge badge-warning text-slate-950 font-black tabular-nums-ltr" x-text="selectedAirport.iata"></span>
                                            <span class="font-black text-sm text-base-content truncate" x-text="selectedAirport.city_fa + ' — ' + selectedAirport.country_fa"></span>
                                        </div>
                                        <div class="text-[11px] text-base-content/70 mt-0.5 truncate" x-text="'مالک: ' + selectedAirport.owner_name"></div>
                                    </div>
                                </div>
                                <button type="button" @click="selectedAirport = null" class="btn btn-sm btn-circle btn-ghost min-h-[40px] min-w-[40px]" aria-label="بستن پنل فرودگاه">
                                    <x-icon name="close" class="w-4 h-4" />
                                </button>
                            </div>

                            <div class="p-3.5 space-y-3 text-xs">
                                <!-- TOWER ATC REQUEST QUEUE FOR OWNED HUB -->
                                <template x-if="selectedAirport.is_mine && airportTowerRequests(selectedAirport.id).length > 0">
                                    <div class="rounded-xl border-2 border-amber-500/70 bg-amber-500/10 p-2.5 space-y-2">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-black text-[11px] text-amber-800 dark:text-amber-300 inline-flex items-center gap-1.5">
                                                <x-icon name="radar" class="w-3.5 h-3.5 shrink-0" />
                                                <span>صف برج مراقبت این هاب</span>
                                            </span>
                                            <span class="badge badge-error badge-xs font-black tabular-nums-ltr" x-text="airportTowerRequests(selectedAirport.id).length + ' در انتظار'"></span>
                                        </div>
                                        <template x-for="req in airportTowerRequests(selectedAirport.id)" :key="'ap-req-' + req.id">
                                            <div class="p-2 rounded-lg border space-y-1.5"
                                                 :class="req.is_emergency ? 'border-error bg-error/15' : 'border-base-300 bg-base-100'">
                                                <div class="flex items-center justify-between gap-1.5">
                                                    <span class="font-black tabular-nums-ltr" x-text="req.flight_number + (req.callsign ? ' (' + req.callsign + ')' : '')"></span>
                                                    <span class="badge badge-xs font-black tabular-nums-ltr"
                                                          :class="req.is_emergency ? 'badge-error animate-pulse' : 'badge-warning text-slate-950'"
                                                          x-text="requestRemainingSec(req) + 's'"></span>
                                                </div>
                                                <div class="text-[10.5px] font-bold inline-flex items-center gap-1">
                                                    <template x-if="req.is_emergency">
                                                        <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0 text-error" />
                                                    </template>
                                                    <span x-text="req.request_type_fa + ' — ' + req.airline_name"></span>
                                                </div>
                                                <progress class="progress w-full h-1.5"
                                                          :class="req.is_emergency ? 'progress-error' : 'progress-warning'"
                                                          :value="requestRemainingSec(req)" :max="req.is_emergency ? 15 : 20"></progress>
                                                <div class="grid grid-cols-3 gap-1.5">
                                                    <button type="button" :disabled="cmdBusy" @click="respondAtcRequest(req.id, 'approve')" class="btn btn-xs btn-success font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                                        <x-icon name="check" class="w-3.5 h-3.5 shrink-0" />
                                                        <span>تأیید</span>
                                                    </button>
                                                    <button type="button" :disabled="cmdBusy" @click="respondAtcRequest(req.id, 'hold')" class="btn btn-xs btn-warning text-slate-950 font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                                        <x-icon name="compass" class="w-3.5 h-3.5 shrink-0" />
                                                        <span>هولدینگ</span>
                                                    </button>
                                                    <button type="button" :disabled="cmdBusy" @click="respondAtcRequest(req.id, 'deny')" class="btn btn-xs btn-error font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                                        <x-icon name="close" class="w-3.5 h-3.5 shrink-0" />
                                                        <span>رد</span>
                                                    </button>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Active NOTAM Banner -->
                                <template x-if="selectedAirport.is_under_notam">
                                    <div class="p-2.5 rounded-xl bg-amber-500/20 border border-amber-500/60 text-amber-950 dark:text-amber-200 space-y-0.5">
                                        <div class="font-black text-[11px] inline-flex items-center gap-1.5">
                                            <x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />
                                            <span>حریم هوایی تحت نوتام <bdi dir="ltr" class="tabular-nums-ltr" x-text="selectedAirport.active_notam_code || ''"></bdi> بسته است</span>
                                        </div>
                                        <div class="text-[10.5px]" x-text="selectedAirport.active_notam_reason_fa || 'تمامی پروازها مسدود و منحرف شده‌اند.'"></div>
                                    </div>
                                </template>

                                <!-- Live Airport METAR Box -->
                                <template x-if="selectedAirport.metar">
                                    <div class="rounded-xl p-2.5 bg-slate-100/95 text-slate-800 border border-slate-300 dark:bg-slate-900/90 dark:text-slate-100 dark:border-slate-700 space-y-1">
                                        <div class="flex items-center justify-between gap-2 text-[10.5px]">
                                            <span class="font-black text-sky-700 dark:text-cyan-400">METAR زنده فرودگاه</span>
                                            <span class="badge badge-xs font-bold"
                                                  :class="selectedAirport.metar.is_storm ? 'badge-error' : (selectedAirport.metar.surface === 'DRY' ? 'badge-success' : 'badge-warning text-slate-950')"
                                                  x-text="selectedAirport.metar.surface + ' • ' + (selectedAirport.metar.phenomenon || 'CAVOK')"></span>
                                        </div>
                                        <div class="grid grid-cols-3 gap-1 text-[10px] text-slate-700 dark:text-slate-300">
                                            <span>باد: <bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="selectedAirport.metar.wind_dir_deg + '°/' + selectedAirport.metar.wind_kts + 'kt'"></bdi></span>
                                            <span>دید: <bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="(selectedAirport.metar.visibility_m || 9999) + 'm'"></bdi></span>
                                            <span><bdi dir="ltr" class="tabular-nums-ltr font-bold" x-text="'QNH ' + (selectedAirport.metar.qnh_hpa || 1013)"></bdi></span>
                                        </div>
                                        <template x-if="selectedAirport.metar.raw_metar">
                                            <div dir="ltr" class="font-mono text-[9.5px] text-emerald-800 bg-white/90 border border-slate-200 dark:text-emerald-300 dark:bg-slate-950/75 dark:border-slate-800 px-2 py-1 rounded text-left truncate" x-text="selectedAirport.metar.raw_metar"></div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Real Runway Info & Direct Runway Zoom -->
                                <template x-if="selectedAirport.runway">
                                    <div class="flex items-center justify-between gap-2 bg-base-200/70 rounded-xl px-2.5 py-2 border border-base-300">
                                        <div class="min-w-0">
                                            <div class="font-black text-[11px]">باند فعال: <bdi dir="ltr" class="tabular-nums-ltr" x-text="'RWY ' + (selectedAirport.active_runway_id || selectedAirport.runway.runway_id) + ' (' + (selectedAirport.runway_length_m || 3500).toLocaleString() + 'm)'"></bdi></div>
                                            <div class="text-[10px] text-base-content/70"><bdi dir="ltr" class="tabular-nums-ltr" x-text="'ILS ' + (selectedAirport.ils_category || 'CAT_I').replace(/_/g, ' ') + ' • TWR ' + (selectedAirport.runway.frequencies?.tower || '118.100')"></bdi></div>
                                        </div>
                                        <button type="button" @click="focusSelectedAirportRunway()"
                                                class="btn btn-xs btn-warning text-slate-950 font-black shrink-0 min-h-[38px] gap-1">
                                            <x-icon name="runway" class="w-3.5 h-3.5 shrink-0" />
                                            <span>زوم روی باند</span>
                                        </button>
                                    </div>
                                </template>

                                <!-- Live Operational Slot Occupancy Meter -->
                                <div class="rounded-xl p-2.5 border"
                                     :class="selectedAirport.live_ops_status === 'full' ? 'bg-error/10 border-error/40' : (selectedAirport.live_ops_status === 'busy' ? 'bg-warning/10 border-warning/40' : 'bg-base-200/70 border-base-300')">
                                    <div class="flex items-center justify-between gap-2 mb-1">
                                        <span class="font-bold text-[11px]">اسلات عملیاتی زنده (باند و گیت)</span>
                                        <span class="badge badge-xs font-black tabular-nums-ltr"
                                              :class="selectedAirport.live_ops_status === 'full' ? 'badge-error' : (selectedAirport.live_ops_status === 'busy' ? 'badge-warning text-slate-950' : 'badge-success')"
                                              x-text="(selectedAirport.live_ops_occupied ?? 0) + ' / ' + (selectedAirport.live_ops_max ?? selectedAirport.max_slots)"></span>
                                    </div>
                                    <progress class="progress w-full h-1.5"
                                              :class="selectedAirport.live_ops_status === 'full' ? 'progress-error' : (selectedAirport.live_ops_status === 'busy' ? 'progress-warning' : 'progress-success')"
                                              :value="selectedAirport.live_ops_occupied ?? 0"
                                              :max="selectedAirport.live_ops_max ?? selectedAirport.max_slots"></progress>
                                    <div class="flex items-center justify-between text-[10px] text-base-content/70 mt-1 tabular-nums-ltr">
                                        <span x-text="'اسلات مسافر: ' + (selectedAirport.used_pax_slots ?? 0) + '/' + (selectedAirport.pax_slots ?? 4)"></span>
                                        <span x-text="'اسلات بار: ' + (selectedAirport.used_cargo_slots ?? 0) + '/' + (selectedAirport.cargo_slots ?? 2)"></span>
                                    </div>
                                </div>

                                <div class="grid grid-cols-4 gap-1.5 text-center">
                                    <div class="bg-base-200/80 rounded-lg p-1.5 border border-base-300">
                                        <div class="text-[10px] text-base-content/70">باند/ILS</div>
                                        <div class="font-bold text-amber-700 dark:text-amber-400">L<span x-text="selectedAirport.runway_level"></span></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-lg p-1.5 border border-base-300">
                                        <div class="text-[10px] text-base-content/70">مسافر</div>
                                        <div class="font-bold text-sky-700 dark:text-cyan-400">L<span x-text="selectedAirport.passenger_terminal_level"></span></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-lg p-1.5 border border-base-300">
                                        <div class="text-[10px] text-base-content/70">بار</div>
                                        <div class="font-bold text-orange-700 dark:text-orange-400">L<span x-text="selectedAirport.cargo_terminal_level"></span></div>
                                    </div>
                                    <div class="bg-base-200/80 rounded-lg p-1.5 border border-base-300">
                                        <div class="text-[10px] text-base-content/70">MRO</div>
                                        <div class="font-bold text-purple-700 dark:text-purple-400">L<span x-text="selectedAirport.mro_level || selectedAirport.transit_hub_level"></span></div>
                                    </div>
                                </div>

                                <div>
                                    <div class="font-bold text-amber-700 dark:text-amber-400 mb-1.5">خروجی‌های زنده (Departures)</div>
                                    <template x-if="selectedAirport.departures.length === 0">
                                        <div class="text-base-content/70 text-[11px]">پرواز خروجی فعالی ثبت نشده است.</div>
                                    </template>
                                    <div class="space-y-1">
                                        <template x-for="d in selectedAirport.departures" :key="d.flight_id || ('dep-' + d.flight_number)">
                                            <button type="button" @click="d.flight_id && selectFlightFromList(d.flight_id)"
                                                    class="w-full flex items-center justify-between gap-2 bg-base-200/70 hover:bg-base-200 px-2.5 py-1.5 rounded-lg border border-base-300/60 cursor-pointer">
                                                <span class="font-bold text-amber-700 dark:text-amber-400 tabular-nums-ltr" x-text="d.flight_number"></span>
                                                <span class="truncate" x-text="'به ' + d.to_city + ' (' + d.to_iata + ')'"></span>
                                                <span class="badge badge-xs badge-ghost shrink-0" x-text="d.status_fa"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>

                                <div>
                                    <div class="font-bold text-sky-700 dark:text-cyan-400 mb-1.5">ورودی‌های زنده (Arrivals)</div>
                                    <template x-if="selectedAirport.arrivals.length === 0">
                                        <div class="text-base-content/70 text-[11px]">پرواز ورودی فعالی ثبت نشده است.</div>
                                    </template>
                                    <div class="space-y-1">
                                        <template x-for="a in selectedAirport.arrivals" :key="a.flight_id || ('arr-' + a.flight_number)">
                                            <button type="button" @click="a.flight_id && selectFlightFromList(a.flight_id)"
                                                    class="w-full flex items-center justify-between gap-2 bg-base-200/70 hover:bg-base-200 px-2.5 py-1.5 rounded-lg border border-base-300/60 cursor-pointer">
                                                <span class="font-bold text-sky-700 dark:text-cyan-400 tabular-nums-ltr" x-text="a.flight_number"></span>
                                                <span class="truncate" x-text="'از ' + a.from_city + ' (' + a.from_iata + ')'"></span>
                                                <span class="badge badge-xs badge-ghost shrink-0" x-text="a.status_fa"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>

                                <template x-if="!selectedAirport.is_mine">
                                    <a :href="contractsUrl + '?target=' + selectedAirport.id" class="btn btn-warning btn-sm btn-block min-h-[42px] text-slate-950 font-black">
                                        پیشنهاد قرارداد خط هوایی به این فرودگاه
                                    </a>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <!-- Mobile Collapsible Live Active Flights Panel -->
        <div class="lg:hidden border-t border-base-300 bg-base-100">
            <button type="button" @click="mobileListOpen = !mobileListOpen" :aria-expanded="mobileListOpen"
                    class="w-full px-4 py-3 flex items-center justify-between gap-2 text-xs font-black text-base-content min-h-[44px]">
                <span class="inline-flex items-center gap-2">
                    <x-icon name="plane" class="w-4 h-4 text-amber-700 dark:text-amber-400" />
                    <span>لیست زنده پروازهای فعلی روی رادار</span>
                    <span class="badge badge-sm badge-warning text-slate-950 font-black tabular-nums-ltr" x-text="visibleFlights.length"></span>
                </span>
                <span class="text-[11px] font-bold text-base-content/70" x-text="mobileListOpen ? 'بستن ▲' : 'مشاهده ▼'"></span>
            </button>

            <div x-show="mobileListOpen" x-cloak class="px-3 pb-3 max-h-80 overflow-y-auto space-y-2 border-t border-base-300/70 pt-2.5">
                <template x-if="visibleFlights.length === 0">
                    <div class="py-6 text-center text-xs text-base-content/70">هیچ پرواز فعالی با فیلتر انتخابی وجود ندارد.</div>
                </template>
                <template x-for="fl in visibleFlights" :key="'m-' + fl.id">
                    <button type="button"
                            @click="selectFlightFromList(fl.id); mobileListOpen = false;"
                            :class="selectedFlight && selectedFlight.id === fl.id ? 'border-amber-500 ring-2 ring-amber-400/50 bg-amber-500/10' : 'border-base-300 bg-base-200/50'"
                            class="w-full text-start rounded-xl border p-2.5 space-y-1.5 min-h-[44px]">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <img :src="fl.airline_logo" :alt="fl.airline_name" class="w-8 h-8 object-contain rounded-lg bg-white p-0.5 border border-base-300 shrink-0" />
                                <div class="min-w-0">
                                    <div class="font-black text-xs text-base-content truncate" x-text="fl.flight_number + ' • ' + fl.airline_name"></div>
                                    <div class="text-[11px] text-base-content/70 truncate" x-text="fl.is_diverting ? ('اضطراری ← ' + (fl.diverted_to_iata || 'جایگزین')) : (fl.origin.iata + ' → ' + fl.destination.iata + ' • ' + fl.aircraft_name)"></div>
                                </div>
                            </div>
                            <span class="badge badge-xs font-bold shrink-0"
                                  :class="(fl.emergency_type || fl.is_returning || fl.is_diverting) ? 'badge-error' : flightModeBadgeClass(fl)"
                                  x-text="fl.emergency_type ? 'MAYDAY' : flightModeShortLabel(fl)"></span>
                        </div>
                        <progress class="progress w-full h-1.5"
                                  :class="(fl.emergency_type || fl.is_returning || fl.is_diverting) ? 'progress-error' : 'progress-warning'"
                                  :value="fl.live_progress ?? 0" max="100"></progress>
                    </button>
                </template>
            </div>
        </div>
    </div>

    <!-- Live Interactive ATC Tower Queue & Bilingual ATC Radio Frequency Card -->
    <div id="live-atc-tower-box"
         data-tour="atc-tower-box"
         wire:ignore
         x-data="liveAtcRadioBox({
            initialLogs: @js($initialSnapshot['recent_atc'] ?? []),
            initialRequests: @js($initialSnapshot['pending_atc_requests'] ?? []),
            matchId: {{ $match->id }},
            myAirlineId: {{ $airline->id }},
            apiBase: @js(url('/m/' . $match->id))
         })"
         @radar-atc-updated.window="logs = $event.detail.logs || []; requests = $event.detail.requests || [];"
         @radar-audio-state.window="audioMuted = Boolean($event.detail?.muted)"
         class="bg-base-100 rounded-2xl border border-sky-500/40 p-4 shadow-sm space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2 flex-wrap">
                <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 fr24-pulse-dot"></span>
                <h3 class="font-black text-sm text-base-content">فرکانس زنده برج مراقبت و صف درخواست‌های ATC</h3>
                <span class="badge badge-xs badge-ghost border border-base-300 tabular-nums-ltr" x-text="filteredLogs().length + ' مکالمه'"></span>
                <template x-if="towerRequests().length > 0">
                    <span class="badge badge-xs badge-error font-black animate-pulse tabular-nums-ltr" x-text="towerRequests().length + ' درخواست برج مراقبت'"></span>
                </template>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <button type="button" @click="window.dispatchEvent(new CustomEvent('radar-toggle-audio'))"
                        :class="audioMuted ? 'btn-ghost border border-base-300' : 'btn-info font-bold'"
                        class="btn btn-xs min-h-[38px] sm:min-h-[32px] gap-1">
                    <template x-if="audioMuted">
                        <span class="inline-flex items-center gap-1">
                            <x-icon name="ban" class="w-3.5 h-3.5 shrink-0" />
                            <span>بی‌صدا</span>
                        </span>
                    </template>
                    <template x-if="!audioMuted">
                        <span class="inline-flex items-center gap-1">
                            <x-icon name="bell" class="w-3.5 h-3.5 shrink-0" />
                            <span>صدای ATC</span>
                        </span>
                    </template>
                </button>
                <div class="join flex-wrap">
                    <button type="button" @click="tab = 'all'" :class="tab === 'all' ? 'btn-info font-black' : 'btn-ghost border border-base-300'" class="btn btn-xs join-item min-h-[38px] sm:min-h-[32px]">همه فرکانس‌ها</button>
                    <button type="button" @click="tab = 'mine'" :class="tab === 'mine' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost border border-base-300'" class="btn btn-xs join-item min-h-[38px] sm:min-h-[32px]">ناوگان من</button>
                    <button type="button" @click="tab = 'alerts'" :class="tab === 'alerts' ? 'btn-error font-black' : 'btn-ghost border border-base-300'" class="btn btn-xs join-item min-h-[38px] sm:min-h-[32px]">اضطراری / TCAS</button>
                </div>
            </div>
        </div>

        <!-- Live Tower ATC Request Queue (Respond with Approve / Hold / Deny before AI fallback) -->
        <template x-if="towerRequests().length > 0">
            <div class="rounded-xl border-2 border-amber-500/60 bg-amber-500/10 p-3 space-y-2.5">
                <div class="flex items-center justify-between gap-2 text-xs">
                    <span class="font-black text-amber-800 dark:text-amber-300 inline-flex items-center gap-1.5">
                        <x-icon name="radar" class="w-4 h-4 shrink-0" />
                        <span>صف زنده درخواست‌های خلبانان به برج مراقبت هاب شما (در صورت اتمام زمان، کنترلر آفلاین پاسخ می‌دهد)</span>
                    </span>
                </div>
                <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-2.5">
                    <template x-for="req in towerRequests()" :key="'q-' + req.id">
                        <div class="rounded-xl border p-3 text-xs space-y-2"
                             :class="req.is_emergency ? 'border-error bg-error/15 ring-1 ring-error/50' : 'border-base-300 bg-base-100'">
                            <div class="flex items-center justify-between gap-2">
                                <button type="button" @click="window.dispatchEvent(new CustomEvent('radar-select-flight', { detail: { id: req.flight_id } }))"
                                        class="font-black text-base-content hover:underline tabular-nums-ltr text-start truncate min-h-[36px] flex items-center">
                                    <span x-text="req.flight_number + (req.callsign ? ' • ' + req.callsign : '')"></span>
                                </button>
                                <span class="badge badge-sm font-black tabular-nums-ltr shrink-0"
                                      :class="req.is_emergency ? 'badge-error animate-pulse' : 'badge-warning text-slate-950'"
                                      x-text="remainingSeconds(req) + 's'"></span>
                            </div>
                            <div class="flex items-center justify-between gap-2 text-[11px]">
                                <span class="font-bold inline-flex items-center gap-1" :class="req.is_emergency ? 'text-red-700 dark:text-rose-300' : 'text-amber-700 dark:text-amber-300'">
                                    <template x-if="req.is_emergency">
                                        <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                                    </template>
                                    <span x-text="req.request_type_fa"></span>
                                </span>
                                <span class="badge badge-xs badge-ghost tabular-nums-ltr" x-text="req.target_iata"></span>
                            </div>
                            <div class="text-[10.5px] text-base-content/75 truncate" x-text="req.airline_name + (req.payload?.reason_fa ? ' — ' + req.payload.reason_fa : '')"></div>
                            <progress class="progress w-full h-1.5"
                                      :class="req.is_emergency ? 'progress-error' : 'progress-warning'"
                                      :value="remainingSeconds(req)"
                                      :max="req.is_emergency ? 15 : 20"></progress>
                            <div class="grid grid-cols-3 gap-1.5 pt-0.5">
                                <button type="button" :disabled="respondingId === req.id" @click="respond(req.id, 'approve')"
                                        class="btn btn-xs btn-success font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                    <x-icon name="check" class="w-3.5 h-3.5 shrink-0" />
                                    <span>تأیید</span>
                                </button>
                                <button type="button" :disabled="respondingId === req.id" @click="respond(req.id, 'hold')"
                                        class="btn btn-xs btn-warning text-slate-950 font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                    <x-icon name="compass" class="w-3.5 h-3.5 shrink-0" />
                                    <span>هولدینگ</span>
                                </button>
                                <button type="button" :disabled="respondingId === req.id" @click="respond(req.id, 'deny')"
                                        class="btn btn-xs btn-error font-black min-h-[40px] sm:min-h-[34px] gap-1">
                                    <x-icon name="close" class="w-3.5 h-3.5 shrink-0" />
                                    <span>رد</span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </template>

        <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-2 max-h-64 overflow-y-auto pe-1">
            <template x-if="filteredLogs().length === 0">
                <div class="col-span-full text-center py-6 text-xs text-base-content/70 bg-base-200/40 rounded-xl">
                    با شروع عملیات سوار شدن، تاکسی، تیک‌آف، تغییر ارتفاع و درخواست‌های خلبان، مکالمات زنده برج مراقبت اینجا پخش می‌شوند.
                </div>
            </template>
            <template x-for="tx in filteredLogs()" :key="tx.id">
                <button type="button"
                        @click="tx.flight_id && window.dispatchEvent(new CustomEvent('radar-select-flight', { detail: { id: tx.flight_id } }))"
                        :class="tx.severity === 'danger' ? 'border-error/60 bg-error/10 hover:bg-error/15' : (tx.severity === 'warning' ? 'border-amber-500/60 bg-amber-500/10 hover:bg-amber-500/15' : 'border-base-300 bg-base-200/60 hover:border-sky-500/50')"
                        class="text-start rounded-xl border p-2.5 space-y-1 transition cursor-pointer">
                    <div class="flex items-center justify-between gap-2 text-[11px]">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="badge badge-xs font-black shrink-0 uppercase"
                                  :class="tx.speaker === 'pilot' ? (tx.severity === 'danger' ? 'badge-error' : 'badge-success') : (tx.speaker === 'tcas' ? 'badge-warning text-slate-950' : 'badge-info')"
                                  x-text="tx.speaker === 'pilot' ? 'PILOT' : (tx.speaker === 'tcas' ? 'TCAS' : (tx.speaker === 'tower' ? 'TWR' : (tx.speaker === 'ground' ? 'GND' : (tx.speaker === 'approach' ? 'APP' : 'CTR'))))"></span>
                            <span class="font-black text-base-content tabular-nums-ltr truncate" x-text="tx.flight_number"></span>
                            <span class="text-[10px] text-base-content/70 truncate" x-text="tx.station_name"></span>
                        </div>
                        <span class="text-[10px] text-base-content/70 tabular-nums-ltr shrink-0" x-text="tx.frequency_mhz + ' • ' + tx.time_hi"></span>
                    </div>
                    <div dir="ltr" class="font-mono text-[10.5px] text-base-content/90 leading-snug text-left line-clamp-2" x-text="tx.message_en"></div>
                    <div class="text-[11px] text-base-content/75 leading-snug line-clamp-2" x-text="tx.message_fa"></div>
                </button>
            </template>
        </div>
    </div>

    <!-- Bottom Command Row: Leaderboard Snapshot + Live World Events Feed -->
    <div class="grid lg:grid-cols-12 gap-4">
        <div class="lg:col-span-5 min-w-0 overflow-hidden bg-base-100 rounded-2xl border border-base-300 p-4 shadow-sm">
            <div class="flex items-center justify-between mb-3 gap-2">
                <h3 class="font-black text-sm flex items-center gap-1.5 text-base-content min-w-0 truncate">
                    <x-icon name="trophy" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                    <span class="truncate">رتبه‌بندی لحظه‌ای مسابقه (Net Worth)</span>
                </h3>
                <a href="{{ route('match.finance', $match) }}" wire:navigate class="text-xs font-bold text-amber-700 dark:text-amber-400 hover:underline shrink-0">جدول کامل</a>
            </div>
            <div class="space-y-2">
                @forelse($topAirlines as $row)
                    <div class="flex items-center justify-between gap-2 p-2.5 rounded-xl min-w-0 overflow-hidden {{ $row->id === $airline->id ? 'bg-amber-500/10 border border-amber-500/40' : 'bg-base-200/70' }}">
                        <div class="flex items-center gap-2 min-w-0 flex-1">
                            <span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-black shrink-0 {{ $row->rank_cached === 1 ? 'bg-amber-400 text-slate-950' : 'bg-base-300 text-base-content' }}">{{ $row->rank_cached }}</span>
                            <img src="{{ $row->logo_url }}" alt="{{ $row->name }}" class="w-7 h-7 object-contain bg-white rounded border border-base-300 p-0.5 shrink-0" />
                            <div class="min-w-0 flex-1">
                                <div class="font-bold text-xs text-base-content flex items-center gap-1.5 min-w-0">
                                    <span class="truncate">{{ $row->name }}</span>
                                    <span class="shrink-0"><x-ai-badge :airline="$row" compact /></span>
                                </div>
                                <div class="text-[10px] text-base-content/70 truncate">{{ $row->user->name }}</div>
                            </div>
                        </div>
                        <div class="text-end shrink-0">
                            <div class="font-black text-xs text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($row->net_worth_cached) }}</bdi></div>
                            <div class="text-[10px] text-base-content/70">اعتبار <bdi dir="ltr" class="tabular-nums-ltr">{{ round($row->reputation) }}%</bdi></div>
                        </div>
                    </div>
                @empty
                    <div class="text-xs text-base-content/70 py-6 text-center">هنوز ایرلاینی در این مسابقه ثبت نشده است.</div>
                @endforelse
            </div>
        </div>

        <div class="lg:col-span-7 min-w-0 overflow-hidden bg-base-100 rounded-2xl border border-base-300 p-4 shadow-sm">
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-black text-sm flex items-center gap-1.5 text-base-content">
                    <x-icon name="radar" class="w-4 h-4 text-sky-700 dark:text-cyan-400" />
                    <span>فید زنده رویدادهای اقتصادی، جوی و دیپلماتیک</span>
                </h3>
                <span class="badge badge-ghost badge-xs">زنده</span>
            </div>
            <div class="space-y-2 max-h-64 overflow-y-auto pe-1">
                @forelse($recentEvents as $ev)
                    <div class="p-2.5 rounded-xl bg-base-200/70 border-s-4 {{ $ev->severity === 'danger' ? 'border-error' : ($ev->severity === 'warning' ? 'border-warning' : ($ev->severity === 'success' ? 'border-success' : 'border-info')) }}">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-xs text-base-content">{{ $ev->title_fa }}</span>
                            <span class="text-[10px] text-base-content/70 tabular-nums-ltr shrink-0"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($ev->created_at)->format('H:i') }}</bdi></span>
                        </div>
                        <p class="text-xs text-base-content/75 mt-0.5 leading-relaxed">{{ $ev->description_fa }}</p>
                    </div>
                @empty
                    <div class="text-xs text-base-content/70 py-6 text-center">هنوز رویدادی در این مسابقه ثبت نشده است.</div>
                @endforelse
            </div>
        </div>
    </div>
    @endif

    <!-- Accessible NOTAM Bulletin & Quick Airspace Closure Modal -->
    @if($notamModalOpen)
        <div class="fixed inset-0 z-[75] flex items-center justify-center bg-slate-950/75 backdrop-blur-xs p-4"
             role="dialog" aria-modal="true" aria-labelledby="notam-bulletin-title"
             x-data
             x-init="$nextTick(() => $refs.notamModalCard?.focus())"
             x-on:keydown.escape.window="$wire.closeNotamModal()"
             wire:click.self="closeNotamModal">
            <div x-ref="notamModalCard" tabindex="-1" class="bg-base-100 text-base-content border border-amber-500/60 rounded-2xl w-full max-w-2xl max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6 space-y-4 shadow-2xl text-xs focus:outline-none">
                <div class="flex items-center justify-between gap-2 border-b border-base-300 pb-3">
                    <div>
                        <h3 id="notam-bulletin-title" class="font-black text-base text-amber-700 dark:text-amber-400 flex items-center gap-1.5">
                            <x-icon name="alert" class="w-5 h-5 shrink-0" />
                            <span>بولتن زنده نوتام‌ها و بستن حریم هوایی (NOTAM)</span>
                        </h3>
                        <p class="text-[11px] text-base-content/75 mt-0.5">نوتام کل حریم هوایی کشور صادرکننده را برای ۱۰۰٪ پروازها (خودتان، رقبا و متحدان) می‌بندد؛ در حالت اضطراری MAYDAY قوانین بشردوستانه ICAO اعمال می‌شود.</p>
                    </div>
                    <button type="button" wire:click="closeNotamModal" aria-label="بستن بولتن نوتام"
                            class="btn btn-sm btn-ghost btn-square min-h-[40px] min-w-[40px]">
                        <x-icon name="close" class="w-4 h-4" />
                    </button>
                </div>

                @if($modalError)
                    <div role="alert" class="alert alert-error text-xs font-bold py-2.5">
                        <x-icon name="alert" class="w-4 h-4 shrink-0" />
                        <span>{{ $modalError }}</span>
                    </div>
                @endif

                <div class="space-y-2">
                    <div class="font-black text-base-content">نوتام‌های فعال هم‌اکنون در اتاق مسابقه ({{ $activeNotamsList->count() }})</div>
                    @forelse($activeNotamsList as $nt)
                        <div class="p-3 rounded-xl bg-amber-500/15 border border-amber-500/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <img src="{{ $nt->issuerAirline->logo_url }}" alt="{{ $nt->issuerAirline->name }}" class="w-9 h-9 object-contain bg-white rounded-lg p-1 border border-base-300 shrink-0" />
                                <div class="min-w-0">
                                    <div class="font-black text-amber-900 dark:text-amber-200 flex items-center gap-1.5 flex-wrap">
                                        <span class="tabular-nums-ltr">{{ $nt->notam_code }}</span>
                                        <span>— {{ $nt->matchAirport->airport->country_fa }} ({{ $nt->matchAirport->airport->iata_code }})</span>
                                    </div>
                                    <div class="text-[11px] text-base-content/80 truncate">{{ $nt->reason_fa }} • صادرکننده: {{ $nt->issuerAirline->name }} • {{ $nt->affected_flights_count }} پرواز منحرف‌شده</div>
                                </div>
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <button type="button"
                                        @click="window.dispatchEvent(new CustomEvent('radar-focus-country', { detail: { lng: {{ (float) $nt->matchAirport->airport->longitude }}, lat: {{ (float) $nt->matchAirport->airport->latitude }} } })); $wire.closeNotamModal();"
                                        class="btn btn-xs btn-outline border-amber-600/50 text-amber-800 dark:text-amber-300 min-h-[34px]">
                                    نمایش روی رادار
                                </button>
                                @if($nt->issuer_airline_id === $airline->id && $myCancelQuote && $myCancelQuote['can_cancel'])
                                    <button type="button" wire:click="cancelActiveNotam({{ $nt->id }})"
                                            wire:confirm="نوتام شما زودتر لغو و حریم هوایی باز شود؟ کارمزد بازگشایی ATC: ${{ number_format($myCancelQuote['cancel_fee']) }}"
                                            class="btn btn-xs btn-error font-bold min-h-[34px]">
                                        لغو (${{ number_format($myCancelQuote['cancel_fee']) }})
                                    </button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="p-3 rounded-xl bg-base-200/60 text-center text-base-content/70">هم‌اکنون هیچ حریم هوایی تحت نوتام بسته نیست.</div>
                    @endforelse
                </div>

                @if(! ($myNotamQuote['active_notam'] ?? null))
                    <form wire:submit="issueQuickNotam" novalidate class="pt-3 border-t border-base-300 space-y-3">
                        <div class="font-black text-base-content">صدور فوری نوتام برای حریم هوایی کشور شما</div>
                        <div class="grid grid-cols-3 gap-2">
                            @foreach([15 => '۱۵ دقیقه', 30 => '۳۰ دقیقه', 60 => '۶۰ دقیقه'] as $d => $lbl)
                                <button type="button" wire:click="$set('notamDuration', {{ $d }})"
                                        class="btn btn-sm min-h-[40px] {{ (int) $notamDuration === $d ? 'btn-warning text-slate-950 font-black' : 'btn-outline border-base-300' }}">
                                    {{ $lbl }}
                                </button>
                            @endforeach
                        </div>

                        <div class="grid sm:grid-cols-2 gap-2.5">
                            <div>
                                <label for="modal_notam_reason" class="form-label">دلیل رسمی (ICAO)</label>
                                <select wire:model="notamReasonCode" id="modal_notam_reason" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                                    @foreach($notamReasons as $code => $preset)
                                        <option value="{{ $code }}">{{ $preset['label_fa'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="modal_notam_notes" class="form-label">توضیح اختیاری</label>
                                <input wire:model="notamNotes" id="modal_notam_notes" type="text" maxlength="280" placeholder="توضیح کوتاه برای سایر ایرلاین‌ها..."
                                       class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-base-200/70 border border-base-300 space-y-2">
                            <div class="space-y-1 text-[11px]">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-base-content/75">هزینه پایه (<bdi dir="ltr" class="tabular-nums-ltr">{{ $myNotamQuote['duration_minutes'] }}m</bdi>)</span>
                                    <strong class="tabular-nums-ltr"><bdi dir="ltr">${{ number_format($myNotamQuote['base_cost'] ?? 0) }}</bdi></strong>
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-base-content/75">ضریب سطح هاب</span>
                                    <strong class="tabular-nums-ltr"><bdi dir="ltr">${{ number_format($myNotamQuote['hub_level_fee'] ?? 0) }}</bdi></strong>
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-base-content/75">اختلال پروازها (<bdi dir="ltr" class="tabular-nums-ltr">{{ $myNotamQuote['disrupted_flights_count'] ?? 0 }}</bdi>)</span>
                                    <strong class="tabular-nums-ltr"><bdi dir="ltr">${{ number_format($myNotamQuote['disrupted_flights_fee'] ?? 0) }}</bdi></strong>
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-base-content/75">قراردادهای فعال (<bdi dir="ltr" class="tabular-nums-ltr">{{ $myNotamQuote['active_contracts_count'] ?? 0 }}</bdi>)</span>
                                    <strong class="tabular-nums-ltr"><bdi dir="ltr">${{ number_format($myNotamQuote['disrupted_contracts_fee'] ?? 0) }}</bdi></strong>
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-base-content/75">ضریب ارزش خالص (Net Worth)</span>
                                    <strong class="tabular-nums-ltr"><bdi dir="ltr">${{ number_format($myNotamQuote['net_worth_fee'] ?? 0) }}</bdi></strong>
                                </div>
                            </div>
                            <div class="pt-2 border-t border-base-300 flex flex-wrap items-center justify-between gap-2">
                                <div class="space-y-0.5">
                                    <div>هزینه کل پویا: <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr text-sm"><bdi dir="ltr">${{ number_format($myNotamQuote['total_cost']) }}</bdi></strong></div>
                                    <div class="text-[10.5px] text-base-content/75">اعتبار <bdi dir="ltr" class="tabular-nums-ltr">-{{ $myNotamQuote['reputation_hit'] }}</bdi> • دیپلماسی <bdi dir="ltr" class="tabular-nums-ltr">-{{ $myNotamQuote['diplomatic_hit'] ?? 0 }}</bdi> • کولداون <bdi dir="ltr" class="tabular-nums-ltr">{{ $myNotamQuote['cooldown_minutes'] }}m</bdi></div>
                                </div>
                                @if(! $myNotamQuote['can_issue'] && $myNotamQuote['block_reason'])
                                    <span class="badge badge-error font-bold">{{ $myNotamQuote['block_reason'] }}</span>
                                @endif
                            </div>
                        </div>

                        <button type="submit" @disabled(! $myNotamQuote['can_issue']) wire:loading.attr="disabled" wire:target="issueQuickNotam"
                                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px] gap-1.5">
                            <span wire:loading.remove wire:target="issueQuickNotam" class="inline-flex items-center gap-1.5">
                                <x-icon name="alert" class="w-4 h-4 shrink-0" />
                                <span>صدور فوری نوتام و بستن حریم هوایی (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($myNotamQuote['total_cost']) }}</bdi>)</span>
                            </span>
                            <span wire:loading wire:target="issueQuickNotam" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>

<script>
function liveAtcRadioBox(cfg) {
    return {
        logs: Array.isArray(cfg.initialLogs) ? cfg.initialLogs : [],
        requests: Array.isArray(cfg.initialRequests) ? cfg.initialRequests : [],
        apiBase: cfg.apiBase || '',
        myAirlineId: Number(cfg.myAirlineId || 0),
        tab: 'all',
        audioMuted: false,
        respondingId: null,
        nowMs: Date.now(),
        _timer: null,
        init() {
            this._timer = setInterval(() => { this.nowMs = Date.now(); }, 1000);
            try {
                this.audioMuted = localStorage.getItem('airlines_radar_audio_muted') === '1';
            } catch (_) {}
        },
        destroy() {
            if (this._timer) clearInterval(this._timer);
        },
        towerRequests() {
            return (this.requests || []).filter((r) => Boolean(r.is_my_tower) && r.status === 'pending');
        },
        remainingSeconds(req) {
            if (req.expires_at_ms) {
                return Math.max(0, Math.round((Number(req.expires_at_ms) - this.nowMs) / 1000));
            }
            return Math.max(0, Number(req.remaining_seconds || 0));
        },
        async respond(reqId, decision) {
            if (!this.apiBase || this.respondingId === reqId) return;
            this.respondingId = reqId;
            try {
                const { data } = await window.axios.post(`${this.apiBase}/atc-requests/${reqId}/respond`, { decision });
                const label = decision === 'approve' ? 'تأیید شد' : (decision === 'hold' ? 'به مدار انتظار (Holding) هدایت شد' : 'رد شد');
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: decision === 'deny' ? 'info' : 'success', message: `پاسخ برج مراقبت ثبت شد: ${label}.` } }));
                this.requests = this.requests.filter((r) => r.id !== reqId);
                window.dispatchEvent(new CustomEvent('radar-refresh-now'));
            } catch (e) {
                const msg = e?.response?.data?.message || 'خطا در ارسال پاسخ برج مراقبت.';
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: msg } }));
            } finally {
                this.respondingId = null;
            }
        },
        filteredLogs() {
            if (this.tab === 'mine') return this.logs.filter((x) => x.is_mine);
            if (this.tab === 'alerts') return this.logs.filter((x) => x.severity === 'warning' || x.severity === 'danger' || x.speaker === 'tcas');
            return this.logs;
        },
    };
}

function flightRadarController(cfg) {
    return {
        radar: null,
        mapTheme: (typeof window.getAviationTheme === 'function' ? window.getAviationTheme() : 'dark'),
        manualSatellite: false,
        filtersOpen: false,
        mobileListOpen: false,
        connectionError: false,
        filter: 'all',
        showRoutes: true,
        showDiversions: true,
        showStorms: true,
        showWind: true,
        showNoFlyZones: true,
        showNotams: true,
        audioMuted: false,
        search: '',
        follow: false,
        flightCount: (cfg.initialSnapshot?.flights || []).length,
        noFlyCount: (cfg.initialSnapshot?.no_fly_zones || []).length,
        notamCount: (cfg.initialSnapshot?.active_notams || []).length,
        matchIsPaused: Boolean(cfg.initialSnapshot?.is_paused ?? cfg.isPaused ?? false),
        snapshotAirports: (cfg.initialSnapshot?.airports || []),
        snapshotDiversionAirports: (cfg.initialSnapshot?.diversion_airports || []),
        snapshotReceivedAtMs: Date.now(),
        visibleFlights: (cfg.initialSnapshot?.flights || []),
        pendingAtcRequests: (cfg.initialSnapshot?.pending_atc_requests || []),
        selectedFlight: null,
        selectedAirport: null,
        selectedDiversionPin: null,
        contractsUrl: cfg.contractsUrl,
        apiBase: cfg.atcRequestUrlBase || '',
        myAirlineId: Number(cfg.myAirlineId || 0),
        emergencyTypes: Array.isArray(cfg.emergencyTypes) ? cfg.emergencyTypes : [],
        selectedEmergencyType: 'mayday_fuel',
        diversionPanelOpen: false,
        diversionLoading: false,
        diversionOptions: [],
        cmdBusy: false,
        nowTickMs: Date.now(),
        _clockTimer: null,
        _navigatingHandler: null,
        _echoChannel: null,
        _seenToastKeys: new Set(),

        init() {
            if (this._booted) return;
            this._booted = true;
            this._clockTimer = setInterval(() => { this.nowTickMs = Date.now(); }, 1000);
            try {
                this.audioMuted = localStorage.getItem('airlines_radar_audio_muted') === '1';
            } catch (_) {}

            this._navigatingHandler = () => this.cleanupResources();
            document.addEventListener('livewire:navigating', this._navigatingHandler, { once: true });

            const tryBoot = () => {
                if (typeof window.initFlightRadarMap !== 'function') {
                    setTimeout(tryBoot, 80);
                    return;
                }
                const initialTheme = typeof window.getAviationTheme === 'function' ? window.getAviationTheme() : 'dark';
                this.mapTheme = initialTheme;
                this.radar = window.initFlightRadarMap({
                    containerId: 'fr24-live-map',
                    matchId: cfg.matchId,
                    airlineId: cfg.myAirlineId,
                    snapshotUrl: cfg.snapshotUrl,
                    initialSnapshot: cfg.initialSnapshot,
                    initialTheme,
                    onStateUpdate: (snap) => {
                        this.flightCount = (snap.flights || []).length;
                        this.noFlyCount = (snap.no_fly_zones || []).length;
                        this.notamCount = (snap.active_notams || []).length;
                        this.matchIsPaused = Boolean(snap.is_paused);
                        this.snapshotAirports = snap.airports || [];
                        if (Array.isArray(snap.diversion_airports) && snap.diversion_airports.length > 0) {
                            this.snapshotDiversionAirports = snap.diversion_airports;
                        }
                        this.snapshotReceivedAtMs = Date.now();
                        this.pendingAtcRequests = snap.pending_atc_requests || [];
                        if (this.selectedAirport) {
                            const updatedAp = (snap.airports || []).find((a) => a.id === this.selectedAirport.id);
                            if (updatedAp) this.selectedAirport = updatedAp;
                        }
                        window.dispatchEvent(new CustomEvent('radar-atc-updated', {
                            detail: {
                                logs: snap.recent_atc || [],
                                requests: snap.pending_atc_requests || [],
                            },
                        }));
                    },
                    onFlightsListUpdate: (list) => {
                        this.visibleFlights = list || [];
                    },
                    onConnectionError: (hasErr) => {
                        this.connectionError = Boolean(hasErr);
                    },
                    onSelectFlight: (flight, isLiveTick) => {
                        const prevId = this.selectedFlight?.id;
                        this.selectedAirport = null;
                        this.selectedDiversionPin = null;
                        this.selectedFlight = flight;
                        if (!isLiveTick && prevId !== flight?.id) {
                            this.diversionPanelOpen = false;
                            this.diversionOptions = [];
                            this.resetEmergencyTypeForSelectedFlight();
                            window.dispatchEvent(new CustomEvent('onboarding-step-visited', { detail: { key: 'explore_radar' } }));
                        }
                    },
                    onSelectAirport: (airport) => {
                        this.selectedFlight = null;
                        this.selectedDiversionPin = null;
                        this.follow = false;
                        this.diversionPanelOpen = false;
                        if (this.radar) this.radar.clearSelection();
                        this.selectedAirport = airport;
                        window.dispatchEvent(new CustomEvent('onboarding-step-visited', { detail: { key: 'explore_radar' } }));
                    },
                });

                // Extra listener on private-airline channel for .atc.request.resolved instant toast (cleaned up on livewire:navigating)
                if (window.Echo && this.myAirlineId) {
                    try {
                        this._echoChannel = window.Echo.private(`airline.${this.myAirlineId}`);
                        this._echoChannel.listen('.atc.request.resolved', (payload) => {
                            const reqId = payload?.id ?? payload?.request_id ?? '';
                            const flightNo = payload?.flight_number ?? payload?.flightNumber ?? 'پرواز';
                            const reasonFa = payload?.reason_fa ?? payload?.response?.reason_fa ?? `پاسخ برج مراقبت برای ${flightNo} دریافت شد.`;
                            const status = payload?.status ?? payload?.decision ?? '';
                            const key = reqId ? `resolved:${reqId}` : `resolved:${payload?.flight_id ?? ''}:${status}:${Date.now()}`;
                            if (!this._seenToastKeys.has(key)) {
                                this._seenToastKeys.add(key);
                                window.dispatchEvent(new CustomEvent('game-toast', {
                                    detail: {
                                        type: (status === 'denied' || status === 'deny') ? 'error' : 'info',
                                        message: reasonFa,
                                    },
                                }));
                            }
                            this.refresh();
                        });
                    } catch (_) {}
                }
            };
            tryBoot();
        },

        cleanupResources() {
            if (this._clockTimer) {
                clearInterval(this._clockTimer);
                this._clockTimer = null;
            }
            if (this.radar) {
                try {
                    this.radar.destroy();
                } catch (_) {}
                this.radar = null;
            }
            if (this._echoChannel) {
                try {
                    this._echoChannel.stopListening('.atc.request.resolved');
                } catch (_) {}
                this._echoChannel = null;
            }
            if (this._navigatingHandler) {
                document.removeEventListener('livewire:navigating', this._navigatingHandler);
                this._navigatingHandler = null;
            }
        },

        destroy() {
            this.cleanupResources();
        },

        onAtcEventAlert(detail, kind) {
            if (kind === 'emergency') {
                const emg = detail?.emergency || detail?.flight || detail || {};
                const fid = emg.flight_id ?? emg.id ?? '';
                const etype = emg.emergency_type ?? '';
                const key = `emg:${fid}:${etype}`;
                if (this._seenToastKeys.has(key)) return;
                this._seenToastKeys.add(key);
                const fn = emg.flight_number || 'پرواز';
                const label = emg.emergency_label_fa || emg.emergency_type_fa || 'وضعیت اضطراری';
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: `🆘 اعلام اضطرار ${fn}: ${label}` } }));
            } else if (kind === 'request') {
                const req = detail?.request || detail || {};
                const isMyTower = Boolean(req.is_my_tower)
                    || Number(req.responder_airline_id || 0) === this.myAirlineId
                    || Number(req.target_owner_airline_id || 0) === this.myAirlineId;
                if (!isMyTower) return;
                const reqId = req.id ?? '';
                const key = reqId ? `req:${reqId}` : `req:${req.flight_id ?? ''}:${Date.now()}`;
                if (this._seenToastKeys.has(key)) return;
                this._seenToastKeys.add(key);
                window.dispatchEvent(new CustomEvent('game-toast', {
                    detail: {
                        type: req.is_emergency ? 'error' : 'info',
                        message: `🗼 درخواست جدید برج مراقبت از ${req.flight_number || 'پرواز'}: ${req.request_type_fa || 'ATC'}`,
                    },
                }));
            }
        },

        onDiversionPinClicked(divAp) {
            if (!divAp) return;
            if (!this.selectedFlight) {
                this.selectedAirport = null;
                this.selectedDiversionPin = divAp;
            }
        },

        myTowerRequests() {
            return (this.pendingAtcRequests || []).filter((r) => Boolean(r.is_my_tower) && r.status === 'pending');
        },

        airportTowerRequests(matchAirportId) {
            return this.myTowerRequests().filter((r) => Number(r.target_match_airport_id) === Number(matchAirportId));
        },

        requestRemainingSec(req) {
            if (req.expires_at_ms) {
                return Math.max(0, Math.round((Number(req.expires_at_ms) - this.nowTickMs) / 1000));
            }
            return Math.max(0, Number(req.remaining_seconds || 0));
        },

        scrollToTowerQueue() {
            const el = document.getElementById('live-atc-tower-box');
            if (el) {
                const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                el.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
            }
        },

        flightModeShortLabel(fl) {
            if (!fl) return '';
            if (fl.flight_mode === 'cargo') return 'باری CARGO';
            if (fl.service_tier === 'vip') return 'VIP اختصاصی';
            return 'مسافری';
        },

        flightModeFullLabel(fl) {
            if (!fl) return '';
            if (fl.flight_mode === 'cargo') return 'باری خالص (CARGO)';
            if (fl.service_tier === 'vip') return 'VIP اختصاصی';
            return 'مسافری عادی';
        },

        flightModeBadgeClass(fl) {
            if (!fl) return 'badge-ghost';
            if (fl.flight_mode === 'cargo') return 'badge-warning text-slate-950';
            if (fl.service_tier === 'vip') return 'badge-secondary';
            return 'badge-info';
        },

        isSelectedFlightOnGround(fl = null) {
            const sf = fl || this.selectedFlight;
            if (!sf) return true;
            if (Boolean(sf.on_ground)) return true;
            const groundCodes = ['GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT', 'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING'];
            if (groundCodes.includes(String(sf.live_phase_code || '').toUpperCase())) return true;
            const groundPhases = ['onboarding', 'gate_boarding', 'pushback', 'taxi_out', 'lineup', 'lineup_wait', 'takeoff', 'takeoff_roll', 'landing', 'flare_rollout', 'taxi_in', 'offboarding'];
            if (groundPhases.includes(String(sf.live_phase || '').toLowerCase())) return true;
            if (Number(sf.live_progress ?? 0) >= 100) return true;
            return false;
        },

        formatWindOrBank(sf) {
            if (!sf) return '—';
            if (this.isSelectedFlightOnGround(sf)) {
                const nearOrigin = Number(sf.live_progress ?? 0) < 50;
                let metar = nearOrigin ? sf.origin_metar : sf.dest_metar;
                if (!metar) {
                    const targetApId = nearOrigin ? sf.origin?.id : sf.destination?.id;
                    const ap = (this.snapshotAirports || []).find((a) => Number(a.id) === Number(targetApId));
                    metar = ap?.metar || null;
                }
                if (metar && metar.wind_kts !== undefined) {
                    const dir = String(Math.round(Number(metar.wind_dir_deg || 0))).padStart(3, '0');
                    const spd = Math.round(Number(metar.wind_kts || 0));
                    return `${dir}° / ${spd}kt`;
                }
                const gWind = Math.round(Number(sf.wind_kts ?? sf.wind_component_kts ?? 0));
                return `${gWind >= 0 ? '+' : ''}${gWind}kt (سطح)`;
            }
            const wind = Math.round(Number(sf.wind_kts ?? sf.wind_component_kts ?? 0));
            const bank = Math.round(Number(sf.bank_deg ?? 0));
            return `${wind >= 0 ? '+' : ''}${wind}kt • ${bank}°`;
        },

        canCommandSelectedFlight() {
            const sf = this.selectedFlight;
            if (!sf || !sf.is_mine) return false;
            if (this.matchIsPaused) return false;
            if (this.isSelectedFlightOnGround(sf)) return false;
            return ['flying', 'holding', 'returning', 'diverting'].includes(sf.status);
        },

        activeSpeedMode() {
            const mode = String(this.selectedFlight?.speed_mode || 'normal').toLowerCase();
            return ['econ', 'normal', 'high_speed'].includes(mode) ? mode : 'normal';
        },

        currentCruiseAltFt() {
            const raw = Number(this.selectedFlight?.cleared_cruise_alt_ft || this.selectedFlight?.live_altitude_ft || 34000);
            return Math.round(raw / 1000) * 1000;
        },

        maxCruiseAltFt() {
            return Number(this.selectedFlight?.max_cruise_alt_ft || 43000);
        },

        minCruiseAltFt() {
            return Number(this.selectedFlight?.min_cruise_alt_ft || 9000);
        },

        canStepClimbUp() {
            return this.currentCruiseAltFt() < this.maxCruiseAltFt();
        },

        canStepClimbDown() {
            return this.currentCruiseAltFt() > this.minCruiseAltFt();
        },

        sendStepClimb(deltaFt) {
            const cur = this.currentCruiseAltFt();
            const targetAlt = Math.max(this.minCruiseAltFt(), Math.min(this.maxCruiseAltFt(), cur + Number(deltaFt)));
            if (targetAlt === cur) return;
            this.sendPilotAtcRequest('step_climb_fl', {
                target_alt_ft: targetAlt,
                target_fl: Math.round(targetAlt / 100),
            });
        },

        commandCooldown(type) {
            const baseSec = Number(this.selectedFlight?.command_cooldowns?.[type] || 0);
            if (baseSec <= 0) return 0;
            const elapsedSec = Math.max(0, (this.nowTickMs - this.snapshotReceivedAtMs) / 1000);
            return Math.max(0, Math.ceil(baseSec - elapsedSec));
        },

        isCommandPending(type) {
            const pending = this.selectedFlight?.pending_request_types;
            return Array.isArray(pending) && pending.includes(type);
        },

        resetEmergencyTypeForSelectedFlight() {
            const allowed = this.availableEmergencyTypes();
            if (!allowed.length) return;
            const defaultType = allowed.find((e) => e.value === 'mayday_fuel') || allowed[0];
            this.selectedEmergencyType = defaultType.value;
        },

        availableEmergencyTypes() {
            const isCargo = this.selectedFlight?.flight_mode === 'cargo';
            return this.emergencyTypes.filter((e) => !(isCargo && e.passenger_only));
        },

        isSelectedEmergencyMayday() {
            const found = this.emergencyTypes.find((e) => e.value === this.selectedEmergencyType);
            return found ? Boolean(found.is_mayday) : true;
        },

        async sendPilotAtcRequest(requestType, payload = {}) {
            if (!this.selectedFlight || this.cmdBusy) return;
            this.cmdBusy = true;
            try {
                const { data } = await window.axios.post(`${this.apiBase}/flights/${this.selectedFlight.id}/atc-request`, {
                    request_type: requestType,
                    payload,
                });
                const req = data?.atc_request;
                const statusMsg = req?.response?.reason_fa || `${req?.request_type_fa || 'درخواست ATC'} ثبت شد (${req?.status_fa || 'ارسال‌شده'}).`;
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: req?.status === 'denied' ? 'error' : 'success', message: statusMsg } }));
                await this.refresh();
            } catch (e) {
                const msg = e?.response?.data?.message || 'خطا در ارسال درخواست به برج مراقبت.';
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: msg } }));
            } finally {
                this.cmdBusy = false;
            }
        },

        async toggleDiversionPanel() {
            this.diversionPanelOpen = !this.diversionPanelOpen;
            if (this.diversionPanelOpen) {
                await this.loadDiversionOptions();
            }
        },

        async loadDiversionOptions() {
            if (!this.selectedFlight) return;
            this.diversionLoading = true;
            try {
                const { data } = await window.axios.get(`${this.apiBase}/flights/${this.selectedFlight.id}/diversion-options`, {
                    params: { emergency_type: this.selectedEmergencyType, limit: 12 },
                });
                this.diversionOptions = Array.isArray(data?.options) ? data.options : [];
            } catch (e) {
                this.diversionOptions = [];
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: 'خطا در دریافت لیست فرودگاه‌های جایگزین.' } }));
            } finally {
                this.diversionLoading = false;
            }
        },

        async declareEmergencyDivert(opt) {
            if (!this.selectedFlight || this.cmdBusy) return;
            this.cmdBusy = true;
            try {
                const { data } = await window.axios.post(`${this.apiBase}/flights/${this.selectedFlight.id}/emergency-divert`, {
                    target_type: opt.type,
                    target_id: opt.id,
                    emergency_type: this.selectedEmergencyType,
                });
                window.dispatchEvent(new CustomEvent('radar-emergency-declared', { detail: { flight: data?.flight, source: 'player_ui' } }));
                window.dispatchEvent(new CustomEvent('game-toast', {
                    detail: {
                        type: 'success',
                        message: `فرمان فرود اضطراری به مقصد ${opt.city_fa || opt.name_fa} (${opt.iata}) به برج مراقبت مخابره شد.`,
                    },
                }));
                this.diversionPanelOpen = false;
                await this.refresh();
            } catch (e) {
                const msg = e?.response?.data?.message || 'اعلام وضعیت اضطراری ناموفق بود.';
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: msg } }));
            } finally {
                this.cmdBusy = false;
            }
        },

        async respondAtcRequest(reqId, decision) {
            if (this.cmdBusy) return;
            this.cmdBusy = true;
            try {
                await window.axios.post(`${this.apiBase}/atc-requests/${reqId}/respond`, { decision });
                const label = decision === 'approve' ? 'تأیید شد' : (decision === 'hold' ? 'به هولدینگ رفت' : 'رد شد');
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: decision === 'deny' ? 'info' : 'success', message: `پاسخ برج مراقبت ثبت شد: ${label}.` } }));
                this.pendingAtcRequests = this.pendingAtcRequests.filter((r) => r.id !== reqId);
                await this.refresh();
            } catch (e) {
                const msg = e?.response?.data?.message || 'خطا در ارسال پاسخ برج مراقبت.';
                window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'error', message: msg } }));
            } finally {
                this.cmdBusy = false;
            }
        },

        toggleAudio() {
            window.dispatchEvent(new CustomEvent('radar-toggle-audio'));
        },

        syncWithAppTheme(appTheme) {
            if (this.manualSatellite) return;
            const target = appTheme === 'light' ? 'light' : 'dark';
            this.mapTheme = target;
            this.radar?.setTheme(target);
        },

        setMapTheme(t) {
            this.manualSatellite = (t === 'satellite');
            this.mapTheme = t;
            this.radar?.setTheme(t);
        },
        setFilter(m) { this.filter = m; this.radar?.setFilter(m); },
        toggleRoutes() { this.radar?.setShowRoutes(this.showRoutes); },
        toggleDiversions() { this.radar?.setShowDiversions(this.showDiversions); },
        toggleStorms() { this.radar?.setShowStorms(this.showStorms); },
        toggleWind() { this.radar?.setShowWind(this.showWind); },
        toggleNoFlyZones() { this.radar?.setShowNoFlyZones(this.showNoFlyZones); },
        toggleNotams() { this.radar?.setShowNotams(this.showNotams); },
        applySearch() { this.radar?.setSearch(this.search); },
        selectFlightFromList(flightId) {
            this.selectedAirport = null;
            this.selectedDiversionPin = null;
            this.radar?.selectFlightById(flightId, { flyTo: true });
        },
        focusSelectedFlightRunway() {
            if (!this.selectedFlight) return;
            const sf = this.selectedFlight;
            const onGround = ['onboarding', 'pushback', 'taxi_out', 'lineup', 'takeoff', 'landing', 'taxi_in', 'offboarding'].includes(sf.live_phase);
            if (onGround && sf.live_lng && sf.live_lat) {
                this.radar?.focusRunway(sf.live_lng, sf.live_lat);
                return;
            }
            if (sf.is_diverting && sf.diverted_to_iata) {
                const divCode = String(sf.diverted_to_iata).toUpperCase();
                const divHub = (this.snapshotAirports || []).find((a) => String(a?.iata || '').toUpperCase() === divCode);
                const divAlt = divHub || (this.snapshotDiversionAirports || []).find((d) => String(d?.iata || '').toUpperCase() === divCode);
                if (divAlt && Number.isFinite(Number(divAlt.lng)) && Number.isFinite(Number(divAlt.lat))) {
                    this.radar?.focusRunway(Number(divAlt.lng), Number(divAlt.lat));
                    return;
                }
                if (Number.isFinite(Number(sf.diverted_to_lng)) && Number.isFinite(Number(sf.diverted_to_lat))) {
                    this.radar?.focusRunway(Number(sf.diverted_to_lng), Number(sf.diverted_to_lat));
                    return;
                }
            }
            const target = (sf.is_returning || (sf.live_progress ?? 0) < 35) ? sf.origin : sf.destination;
            this.radar?.focusRunway(target.lng, target.lat);
        },
        focusSelectedAirportRunway() {
            if (!this.selectedAirport) return;
            this.radar?.focusRunway(this.selectedAirport.lng, this.selectedAirport.lat);
        },
        focusCountry(lng, lat) {
            this.radar?.focusCountry(lng, lat);
        },
        toggleFollow() { this.follow = !this.follow; this.radar?.setFollow(this.follow); },
        closeFlightPanel() { this.selectedFlight = null; this.follow = false; this.diversionPanelOpen = false; this.radar?.clearSelection(); },
        refresh() {
            const p = this.radar?.refreshNow?.();
            return p && typeof p.then === 'function' ? p : Promise.resolve();
        },
        formatCountdown(sec) {
            const safe = Math.max(0, Math.floor(sec || 0));
            const m = Math.floor(safe / 60);
            const s = safe % 60;
            return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
        }
    };
}
</script>
