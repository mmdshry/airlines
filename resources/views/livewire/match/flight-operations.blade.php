<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5" wire:poll.15s>
    <!-- DIVERTED_GROUNDED Recovery Banner (Zero-Teleport Ferry from Alternate Airport) -->
    @if($divertedGroundedAircraft->isNotEmpty())
        <div class="bg-error/10 rounded-2xl border-2 border-error/60 p-4 sm:p-5 shadow-md space-y-3 text-xs">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <div class="flex items-center gap-2">
                    <span class="badge badge-error font-black animate-pulse gap-1">
                        <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                        <span>فرود اضطراری (DIVERTED GROUNDED)</span>
                    </span>
                    <h2 class="font-black text-sm text-red-800 dark:text-rose-200">هواپیماهای زمین‌گیر در فرودگاه جایگزین — نیاز به اعزام پرواز بازگشت (Ferry)</h2>
                </div>
                <span class="text-[11px] text-base-content/75">قانون عدم تله‌پورت: هواپیما تا پرواز فیزیکی بازگشت به شبکه در همان فرودگاه می‌ماند.</span>
            </div>

            <div class="grid md:grid-cols-2 gap-3">
                @foreach($divertedGroundedAircraft as $dg)
                    @php
                        $locIata = $dg->currentDiversionAirport?->iata_code ?? $dg->currentAirport?->airport?->iata_code ?? 'ALT';
                        $locCity = $dg->currentDiversionAirport?->city_fa ?? $dg->currentAirport?->airport?->city_fa ?? 'فرودگاه جایگزین';
                    @endphp
                    <div class="p-3.5 rounded-xl bg-base-100 border border-error/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="space-y-1 min-w-0">
                            <div class="font-black text-sm text-base-content flex items-center gap-1.5 flex-wrap">
                                <span class="tabular-nums-ltr">{{ $dg->callsign }}</span>
                                <span class="text-xs font-normal text-base-content/70">({{ $dg->airplane->name }})</span>
                            </div>
                            <div class="text-[11px] text-base-content/80">
                                موقعیت فعلی: <strong class="text-red-700 dark:text-rose-400">{{ $locCity }} (<span class="tabular-nums-ltr">{{ $locIata }}</span>)</strong>
                                • سلامت: <strong class="tabular-nums-ltr">{{ number_format($dg->condition, 1) }}%</strong>
                            </div>
                        </div>
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 shrink-0">
                            @if($permittedHubs->count() > 1)
                                <label for="diversion_hub_{{ $dg->id }}" class="sr-only">انتخاب هاب مقصد بازگشت {{ $dg->callsign }}</label>
                                <select id="diversion_hub_{{ $dg->id }}" name="diversion_target_hub_{{ $dg->id }}" wire:model="diversionTargetHubByAircraft.{{ $dg->id }}" class="select select-bordered select-xs bg-base-100 min-h-[38px]">
                                    <option value="">هاب اصلی ({{ $airline->homeAirport?->airport?->iata_code }})</option>
                                    @foreach($permittedHubs as $ph)
                                        <option value="{{ $ph->id }}">{{ $ph->airport->iata_code }} — {{ $ph->airport->city_fa }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <button type="button"
                                    wire:click="dispatchFerryFromDiversion({{ $dg->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="dispatchFerryFromDiversion({{ $dg->id }})"
                                    class="btn btn-error btn-sm font-black min-h-[38px] whitespace-nowrap">
                                <span wire:loading.remove wire:target="dispatchFerryFromDiversion({{ $dg->id }})">اعزام Ferry بازگشت از فرودگاه جایگزین</span>
                                <span wire:loading wire:target="dispatchFerryFromDiversion({{ $dg->id }})" class="loading loading-spinner loading-xs"></span>
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Create Strict 2-Mode Recurring A<->B Schedule + Real-World Economics Preview -->
    <div class="grid lg:grid-cols-12 gap-5">
        <div data-tour="schedule-builder" class="lg:col-span-7 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
            <div class="flex items-start justify-between gap-2 flex-wrap">
                <div>
                    <h1 class="text-lg font-black text-base-content flex items-center gap-2">
                        <x-icon name="plane" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                        <span>راه‌اندازی خط پروازی خودکار رفت‌وبرگشت (۲حالته مجزا)</span>
                    </h1>
                    <p class="text-xs text-base-content/70 mt-1 leading-relaxed">
                        قانون مطلق هوانوردی: پرواز <strong>مسافری/VIP</strong> و پرواز <strong>باری (CARGO)</strong> کاملاً مجزا هستند و انتخاب هواپیما حالت خط را خودکار قفل می‌کند.
                    </p>
                </div>

                @if($selectedMode)
                    <span class="badge badge-md font-black py-2.5 px-3 gap-1.5 {{ $selectedMode === 'cargo' ? 'badge-warning text-slate-950' : ($selectedTier === 'vip' ? 'badge-secondary' : 'badge-info') }}">
                        @if($selectedMode === 'cargo')
                            <x-icon name="box" class="w-4 h-4 shrink-0" />
                            <span>حالت قفل‌شده: باری خالص (CARGO)</span>
                        @elseif($selectedTier === 'vip')
                            <x-icon name="sparkles" class="w-4 h-4 shrink-0" />
                            <span>حالت قفل‌شده: VIP اختصاصی</span>
                        @else
                            <x-icon name="plane" class="w-4 h-4 shrink-0" />
                            <span>حالت قفل‌شده: مسافری عادی</span>
                        @endif
                    </span>
                @endif
            </div>

            <form wire:submit="createSchedule" novalidate class="space-y-3 text-xs">
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label for="ops_contract" class="form-label">۱. انتخاب قرارداد مسیر فعال (با حقوق ترافیکی)</label>
                        <select wire:model.live="selectedContractId" id="ops_contract" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]" required>
                            <option value="">-- انتخاب مسیر فعال --</option>
                            @foreach($activeContracts as $c)
                                @php
                                    $rightsTag = ($c->passenger_rights && $c->cargo_rights) ? 'مسافری + باری' : ($c->cargo_rights ? 'فقط باری CARGO' : 'فقط مسافری/VIP');
                                @endphp
                                <option value="{{ $c->id }}">
                                    {{ $c->code }} ({{ $c->originAirport->airport->city_fa }} ↔ {{ $c->destinationAirport->airport->city_fa }}) • [{{ $rightsTag }}] • فرود ${{ $c->landing_fee_per_ton }}/t
                                </option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('selectedContractId')" />
                        @if($activeContracts->isEmpty())
                            <a href="{{ route('match.contracts', $match) }}" wire:navigate class="inline-block mt-1 text-[11px] font-bold text-amber-700 dark:text-amber-400 hover:underline">
                                قرارداد فعالی ندارید — رفتن به صفحه قراردادها
                            </a>
                        @endif
                    </div>

                    <div>
                        <label for="ops_aircraft" class="form-label">۲. انتخاب هواپیمای آزاد (خودکار حالت خط را قفل می‌کند)</label>
                        <select wire:model.live="selectedAircraftId" id="ops_aircraft" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]" required>
                            <option value="">-- انتخاب هواپیمای آماده --</option>
                            @foreach($idleAircraft as $ac)
                                @php
                                    $acIata = $ac->currentAirport?->airport?->iata_code ?? '؟';
                                    $acMode = $ac->effectiveFlightMode();
                                    $acTier = $ac->effectiveSubMode();
                                    $modeTag = $acMode->isCargo() ? 'باری CARGO' : ($acTier->value === 'vip' ? 'VIP' : 'مسافری');
                                    $capStr = $acMode->isCargo()
                                        ? ('بار ' . number_format($ac->effectiveCargoCapacityKg()) . 'kg')
                                        : ('صندلی ' . $ac->effectiveTotalSeats());
                                    $atRouteEnd = ! $selectedOrigin || in_array($ac->current_match_airport_id, [$selectedOrigin->id, $selectedDestination?->id], true);
                                @endphp
                                <option value="{{ $ac->id }}">
                                    [{{ $acIata }} | {{ $modeTag }}] {{ $ac->callsign }} — {{ $ac->airplane->name }} ({{ number_format($ac->airplane->range_km) }}km | {{ $capStr }}){{ ! $atRouteEnd ? ' — نیاز به Ferry' : '' }}
                                </option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('selectedAircraftId')" />
                        @if($idleAircraft->isEmpty())
                            <a href="{{ route('match.fleet', $match) }}" wire:navigate class="inline-block mt-1 text-[11px] font-bold text-amber-700 dark:text-amber-400 hover:underline">
                                هواپیمای آزادی ندارید — خرید یا اجاره در ناوگان
                            </a>
                        @endif
                    </div>
                </div>

                @if($contractModeMismatch && $selectedAircraftModel && $selectedContract)
                    <div class="p-3 rounded-xl bg-error/15 border border-error/50 text-red-800 dark:text-rose-200 font-bold flex items-start gap-2">
                        <x-icon name="ban" class="w-4 h-4 shrink-0 mt-0.5" />
                        <span>عدم تطابق حقوق پروازی! قرارداد <bdi dir="ltr" class="tabular-nums-ltr">{{ $selectedContract->code }}</bdi> مجوز حالت <strong>{{ $selectedAircraftModel->effectiveFlightMode()->labelFa() }}</strong> را ندارد. لطفاً قرارداد مناسب ببندید یا هواپیمای منطبق انتخاب کنید.</span>
                    </div>
                @endif

                @if($aircraftNeedsFerry && $selectedAircraftModel && $selectedOrigin)
                    <div class="p-3 rounded-xl bg-secondary/15 border border-secondary/40 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
                        <div class="space-y-0.5">
                            <div class="font-black text-purple-800 dark:text-purple-300">تله‌پورت مجاز نیست — نیاز به پرواز انتقال خالی (Ferry Flight)</div>
                            <div class="text-base-content/80">
                                هواپیمای <strong>{{ $selectedAircraftModel->callsign }}</strong> هم‌اکنون در <strong>{{ $selectedAircraftModel->currentAirport?->airport?->city_fa }} ({{ $selectedAircraftModel->currentAirport?->airport?->iata_code }})</strong> پارک شده و باید پیش از شروع خط به <strong>{{ $selectedOrigin->airport->iata_code }}</strong> منتقل شود.
                            </div>
                        </div>
                        <button type="button"
                                wire:click="quickFerryToRoute({{ $selectedAircraftModel->id }}, {{ $selectedOrigin->id }})"
                                wire:loading.attr="disabled"
                                class="btn btn-secondary btn-sm font-black shrink-0 min-h-[38px]">
                            انتقال خالی به {{ $selectedOrigin->airport->iata_code }}
                        </button>
                    </div>
                @endif

                <!-- Strict Mode-Locked Pricing Inputs -->
                <div class="pt-3 border-t border-base-300 space-y-2.5">
                    @if(! $selectedMode)
                        <div class="p-3 rounded-xl bg-base-200/60 border border-base-300 text-center text-base-content/70">
                            ابتدا یک هواپیما انتخاب کنید تا فیلدهای نرخ بلیط (مسافری / VIP) یا نرخ بار (CARGO) متناسب با آن نمایش داده شود.
                        </div>
                    @elseif($selectedMode === 'cargo')
                        <!-- CARGO ONLY INPUTS (Zero Passenger inputs!) -->
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <div>
                                <label for="ops_gen_cargo" class="form-label">نرخ بار عمومی ($/kg)</label>
                                <input wire:model.live.debounce.300ms="genCargoRate" id="ops_gen_cargo" type="number" step="0.01" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('genCargoRate')" />
                            </div>
                            <div>
                                <label for="ops_exp_cargo" class="form-label">نرخ بار فوری اکسپرس ($/kg)</label>
                                <input wire:model.live.debounce.300ms="expCargoRate" id="ops_exp_cargo" type="number" step="0.01" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('expCargoRate')" />
                            </div>
                            <div>
                                <label for="ops_fuel_reserve" class="form-label">ذخیره سوخت احتیاطی (ICAO)</label>
                                <select wire:model="fuelReservePct" id="ops_fuel_reserve" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                                    <option value="10">۱۰٪ (حداقل اقتصادی)</option>
                                    <option value="15">۱۵٪ (استاندارد ICAO)</option>
                                    <option value="25">۲۵٪ (ایمنی بالا / مسیر طوفانی)</option>
                                </select>
                                <x-input-error :messages="$errors->get('fuelReservePct')" />
                            </div>
                        </div>
                    @elseif($selectedTier === 'vip')
                        <!-- VIP ONLY INPUTS (Private Jet / ALL_VIP — Zero Eco/Biz/Cargo inputs!) -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label for="ops_vip" class="form-label">نرخ بلیط VIP اختصاصی ($)</label>
                                <input wire:model.live.debounce.300ms="vipPrice" id="ops_vip" type="number" step="10" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('vipPrice')" />
                            </div>
                            <div>
                                <label for="ops_fuel_reserve" class="form-label">ذخیره سوخت احتیاطی (ICAO)</label>
                                <select wire:model="fuelReservePct" id="ops_fuel_reserve" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                                    <option value="10">۱۰٪ (حداقل اقتصادی)</option>
                                    <option value="15">۱۵٪ (استاندارد ICAO)</option>
                                    <option value="25">۲۵٪ (ایمنی بالا / مسیر طوفانی)</option>
                                </select>
                                <x-input-error :messages="$errors->get('fuelReservePct')" />
                            </div>
                        </div>
                    @else
                        <!-- PASSENGER REGULAR INPUTS (Eco / Biz / VIP — Zero Cargo inputs!) -->
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                            <div>
                                <label for="ops_eco" class="form-label">بلیط اکونومی ($)</label>
                                <input wire:model.live.debounce.300ms="ecoPrice" id="ops_eco" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('ecoPrice')" />
                            </div>
                            <div>
                                <label for="ops_biz" class="form-label">بلیط بیزنس ($)</label>
                                <input wire:model.live.debounce.300ms="bizPrice" id="ops_biz" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('bizPrice')" />
                            </div>
                            <div>
                                <label for="ops_vip" class="form-label">بلیط VIP ($)</label>
                                <input wire:model.live.debounce.300ms="vipPrice" id="ops_vip" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                                <x-input-error :messages="$errors->get('vipPrice')" />
                            </div>
                            <div>
                                <label for="ops_fuel_reserve" class="form-label">ذخیره سوخت ICAO</label>
                                <select wire:model="fuelReservePct" id="ops_fuel_reserve" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                                    <option value="10">۱۰٪ (اقتصادی)</option>
                                    <option value="15">۱۵٪ (استاندارد)</option>
                                    <option value="25">۲۵٪ (ایمنی بالا)</option>
                                </select>
                                <x-input-error :messages="$errors->get('fuelReservePct')" />
                            </div>
                        </div>
                    @endif
                </div>

                <button type="submit"
                        @disabled($contractModeMismatch || ($preview && (! $preview['within_range'] || ! empty($preview['path_blocked']))))
                        wire:loading.attr="disabled" wire:target="createSchedule"
                        class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
                    <span wire:loading.remove wire:target="createSchedule">فعال‌سازی خط پروازی خودکار</span>
                    <span wire:loading wire:target="createSchedule" class="inline-flex items-center gap-2">
                        <span class="loading loading-spinner loading-xs"></span>
                        در حال ثبت خط پروازی...
                    </span>
                </button>
            </form>
        </div>

        <!-- Itemized Real-World Economics & Payload-Range Preview Calculator -->
        <div class="lg:col-span-5 bg-base-100 rounded-2xl border border-amber-500/40 p-5 shadow-sm space-y-3 text-xs">
            <h2 class="font-black text-base text-amber-700 dark:text-amber-400 flex items-center gap-2">
                <x-icon name="chart" class="w-5 h-5" />
                <span>پیش‌بینی واقعی هزینه‌ها، Payload-Range و سود خالص</span>
            </h2>
            @if($destSlotStats && $selectedDestination)
                <div class="p-2.5 rounded-xl border flex items-center justify-between gap-2 {{ $destSlotStats['status'] === 'full' ? 'bg-error/10 border-error/40' : ($destSlotStats['status'] === 'busy' ? 'bg-warning/10 border-warning/40' : 'bg-base-200/60 border-base-300') }}">
                    <span class="font-bold">اشغال زنده اسلات عملیاتی مقصد ({{ $selectedDestination->airport->iata_code }}) • باند <span class="tabular-nums-ltr">{{ number_format($selectedDestination->runwayLengthM()) }}m</span></span>
                    <span class="badge badge-sm font-black tabular-nums-ltr {{ $destSlotStats['status'] === 'full' ? 'badge-error' : ($destSlotStats['status'] === 'busy' ? 'badge-warning text-slate-950' : 'badge-success') }}">
                        {{ $destSlotStats['occupied'] }} / {{ $destSlotStats['max'] }}
                    </span>
                </div>
            @endif

            @if($preview)
                @php
                    $isCargoPrev = ($preview['flight_mode'] ?? 'passenger') === 'cargo';
                @endphp
                @if($preview['is_detoured'])
                    <div class="p-2.5 rounded-xl bg-warning/15 border border-warning/40 text-amber-900 dark:text-amber-200 space-y-0.5">
                        <div class="font-black flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5">
                                <x-icon name="ban" class="w-4 h-4 shrink-0" />
                                <span>دور زدن حریم هوایی بسته</span>
                            </span>
                            <bdi dir="ltr" class="tabular-nums-ltr">+{{ number_format($preview['detour_distance_km']) }} km</bdi>
                        </div>
                        <div class="text-[11px]">کشورها: <strong>{{ collect($preview['avoided_countries'])->pluck('country_fa')->implode('، ') }}</strong> • سوخت اضافه: <strong class="tabular-nums-ltr"><bdi dir="ltr">+${{ number_format($preview['detour_fuel_cost']) }}</bdi></strong></div>
                    </div>
                @endif

                @if(! empty($preview['path_blocked']))
                    <div class="p-2.5 rounded-xl bg-error/15 border border-error/40 text-red-800 dark:text-rose-200 font-bold flex items-center gap-1.5">
                        <x-icon name="ban" class="w-4 h-4 shrink-0" />
                        <span>محاصره کامل هوایی! هیچ مسیر آزادی وجود ندارد.</span>
                    </div>
                @elseif(! $preview['within_range'])
                    <div class="p-2.5 rounded-xl bg-error/15 border border-error/40 text-red-800 dark:text-rose-200 font-bold flex items-center gap-1.5">
                        <x-icon name="alert" class="w-4 h-4 shrink-0" />
                        <span>بُرد هواپیما (<bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($preview['range_km']) }} km</bdi>) کمتر از مسافت مسیر (<bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($preview['distance_km']) }} km</bdi>) است!</span>
                    </div>
                @endif

                <div class="grid grid-cols-2 gap-2">
                    <div class="p-2.5 rounded-xl bg-base-200 border border-base-300/60">
                        <div class="text-[10px] text-base-content/70">مسافت / زمان / سوخت بارگیری</div>
                        <div class="font-black text-base-content tabular-nums-ltr mt-0.5">{{ number_format($preview['distance_km']) }} km • {{ $preview['duration_game_minutes'] }}m</div>
                        <div class="text-[10px] text-base-content/70 tabular-nums-ltr">سوخت کل ICAO: {{ number_format($preview['fuel_required_kg'] ?? 0) }} kg</div>
                    </div>
                    <div class="p-2.5 rounded-xl bg-base-200 border border-base-300/60">
                        <div class="text-[10px] text-base-content/70">سقف Payload-Range و تخمین اشغال</div>
                        @if($isCargoPrev)
                            <div class="font-black text-orange-700 dark:text-orange-400 tabular-nums-ltr mt-0.5">{{ number_format(($preview['est_gen_kg'] ?? 0) + ($preview['est_exp_kg'] ?? 0)) }} kg ({{ round(($preview['est_load_factor'] ?? 0) * 100) }}%)</div>
                            <div class="text-[10px] text-base-content/70 tabular-nums-ltr">حد Payload-Range: {{ number_format($preview['payload_cap_kg'] ?? 0) }} kg</div>
                        @else
                            <div class="font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr mt-0.5">{{ ($preview['est_eco'] ?? 0) + ($preview['est_biz'] ?? 0) + ($preview['est_vip'] ?? 0) }} مسافر ({{ round(($preview['est_load_factor'] ?? 0) * 100) }}%)</div>
                            <div class="text-[10px] text-base-content/70 tabular-nums-ltr">حد Payload-Range: {{ number_format($preview['max_pax_by_payload'] ?? 0) }} نفر ({{ number_format($preview['payload_cap_kg'] ?? 0) }} kg)</div>
                        @endif
                    </div>
                </div>

                <!-- Itemized Real-World Aviation Cost Breakdown (Zero Revenue Share!) -->
                <div class="space-y-1 bg-base-200/70 rounded-xl p-3 border border-base-300/60 text-[11.5px]">
                    <div class="flex justify-between font-bold pb-1 border-b border-base-300/70">
                        <span>درآمد ناخالص تخمینی ({{ $isCargoPrev ? 'باری CARGO' : 'مسافری / VIP' }})</span>
                        <strong class="text-emerald-700 dark:text-emerald-400 tabular-nums-ltr">+${{ number_format($preview['est_gross']) }}</strong>
                    </div>
                    <div class="flex justify-between"><span>سوخت (شاخص <span class="tabular-nums-ltr">{{ number_format($match->global_fuel_index, 2) }}x</span>)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_fuel_cost'] ?? $preview['est_fuel']) }}</span></div>
                    <div class="flex justify-between"><span>عوارض فرود (MTOW Landing Fee)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_landing_fee'] ?? $preview['est_landing']) }}</span></div>
                    @if($isCargoPrev)
                        <div class="flex justify-between"><span>هندلینگ پایانه بار (Cargo Handling)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_cargo_handling_fee'] ?? 0) }}</span></div>
                    @else
                        <div class="flex justify-between"><span>عوارض ترمینال مسافر (Pax Terminal Fee)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_pax_terminal_fee'] ?? 0) }}</span></div>
                        <div class="flex justify-between"><span>کترینگ و خدمات کابین (Catering)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_catering_cost'] ?? 0) }}</span></div>
                    @endif
                    <div class="flex justify-between"><span>عوارض ناوبری عبوری (FIR Overflight Nav)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_overflight_nav_fee'] ?? 0) }}</span></div>
                    <div class="flex justify-between"><span>پارکینگ گیت و اپرون (Gate Parking)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_gate_parking_fee'] ?? 0) }}</span></div>
                    <div class="flex justify-between"><span>خدمه پروازی و کابین (Crew)</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($preview['est_crew_cost'] ?? $preview['est_crew']) }}</span></div>
                    <div class="flex justify-between"><span>ذخیره تعمیرات + بیمه پرواز</span><span class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format(($preview['est_maintenance_reserve_cost'] ?? 0) + ($preview['est_insurance_cost'] ?? 0)) }}</span></div>

                    @if(($preview['est_wet_lease_lessor_covered_cost'] ?? 0) > 0)
                        <div class="flex justify-between text-sky-700 dark:text-cyan-400 font-bold">
                            <span>پوشش اجاره Wet (توسط موجر پرداخت می‌شود)</span>
                            <span class="tabular-nums-ltr">${{ number_format($preview['est_wet_lease_lessor_covered_cost']) }}</span>
                        </div>
                    @endif

                    <div class="flex justify-between pt-2 border-t border-base-300 text-sm font-black">
                        <span>سود خالص تخمینی هر لگ</span>
                        <span class="tabular-nums-ltr {{ ($preview['est_net_profit'] ?? $preview['est_net']) >= 0 ? 'text-amber-700 dark:text-amber-400' : 'text-red-700 dark:text-rose-400' }}">
                            {{ ($preview['est_net_profit'] ?? $preview['est_net']) >= 0 ? '+' : '-' }}${{ number_format(abs($preview['est_net_profit'] ?? $preview['est_net'])) }}
                        </span>
                    </div>
                </div>

                <div class="text-[11px] text-base-content/70 leading-relaxed">
                    @if($isCargoPrev)
                        نرخ مرجع بار: عمومی <strong class="tabular-nums-ltr">${{ $preview['reference_prices']['general_cargo'] }}/kg</strong> • فوری <strong class="tabular-nums-ltr">${{ $preview['reference_prices']['express_cargo'] }}/kg</strong>
                    @else
                        نرخ مرجع بلیط: اکونومی <strong class="tabular-nums-ltr">${{ $preview['reference_prices']['economy'] }}</strong> • بیزنس <strong class="tabular-nums-ltr">${{ $preview['reference_prices']['business'] }}</strong> • VIP <strong class="tabular-nums-ltr">${{ $preview['reference_prices']['vip'] }}</strong>
                    @endif
                </div>
            @else
                <div class="text-base-content/70 py-10 text-center bg-base-200/40 rounded-xl">
                    برای مشاهده ریز هزینه‌های واقعی هوانوردی (سوخت، MTOW، ترمینال، FIR، کترینگ، گیت، کرو و حد Payload-Range)، مسیر و هواپیما را انتخاب کنید.
                </div>
            @endif
        </div>
    </div>

    <!-- Active Recurring Schedules (Separated/Badged by PASSENGER / VIP / CARGO) -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <h2 class="font-black text-base text-base-content">خطوط پروازی خودکار فعال من ({{ $mySchedules->count() }})</h2>
            <div class="flex items-center gap-1.5 text-[11px]">
                <span class="badge badge-info badge-sm font-bold">مسافری: {{ $mySchedules->filter(fn ($s) => $s->isPassenger() && ! $s->isVip())->count() }}</span>
                <span class="badge badge-secondary badge-sm font-bold">VIP: {{ $mySchedules->filter(fn ($s) => $s->isVip())->count() }}</span>
                <span class="badge badge-warning text-slate-950 badge-sm font-bold">باری CARGO: {{ $mySchedules->filter(fn ($s) => $s->isCargo())->count() }}</span>
            </div>
        </div>

        <!-- Mobile Bento Cards -->
        <div class="md:hidden space-y-3">
            @forelse($mySchedules as $s)
                @php
                    $isCargoS = $s->isCargo();
                    $isVipS = $s->isVip();
                @endphp
                <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 text-xs space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="font-black text-sm text-base-content flex items-center gap-1.5 flex-wrap">
                                <span class="tabular-nums-ltr">{{ $s->airlineAirplane->callsign }}</span>
                                <span class="badge badge-xs font-black {{ $isCargoS ? 'badge-warning text-slate-950' : ($isVipS ? 'badge-secondary' : 'badge-info') }}">
                                    {{ $isCargoS ? 'CARGO باری' : ($isVipS ? 'VIP اختصاصی' : 'مسافری') }}
                                </span>
                            </div>
                            <div class="text-[11px] text-base-content/70 truncate">{{ $s->airlineAirplane->airplane->name }}</div>
                        </div>
                        <span class="route-code-ltr font-black text-sm text-amber-700 dark:text-amber-400 shrink-0">
                            <span>{{ $s->outboundOrigin->airport->iata_code }}</span>
                            <span>↔</span>
                            <span>{{ $s->outboundDestination->airport->iata_code }}</span>
                        </span>
                    </div>
                    <div class="bg-base-100 rounded-lg p-2.5 border border-base-300/60">
                        @if($isCargoS)
                            <div class="text-[10px] text-base-content/70">نرخ بار عمومی / فوری ($/kg)</div>
                            <div class="font-bold text-orange-700 dark:text-orange-400 tabular-nums-ltr">${{ $s->general_cargo_rate_per_kg }} / ${{ $s->express_cargo_rate_per_kg }}</div>
                        @elseif($isVipS)
                            <div class="text-[10px] text-base-content/70">نرخ بلیط VIP اختصاصی</div>
                            <div class="font-bold text-purple-700 dark:text-purple-400 tabular-nums-ltr">${{ number_format($s->vip_price) }}</div>
                        @else
                            <div class="text-[10px] text-base-content/70">نرخ بلیط (اکونومی / بیزنس / VIP)</div>
                            <div class="font-bold tabular-nums-ltr">${{ $s->eco_price }} / ${{ $s->biz_price }} / ${{ $s->vip_price }}</div>
                        @endif
                    </div>
                    <div class="flex items-center justify-between gap-2 pt-1 flex-wrap">
                        <div class="flex items-center gap-1.5">
                            <span class="badge badge-ghost badge-sm">لگ بعدی: {{ $s->next_leg === 'outbound' ? 'رفت' : 'برگشت' }}</span>
                            <span class="badge badge-sm badge-outline tabular-nums-ltr">ذخیره سوخت {{ $s->fuel_reserve_pct ?? 15 }}%</span>
                        </div>
                        <div class="flex gap-1.5">
                            <button type="button" wire:click="startEditSchedule({{ $s->id }})" class="btn btn-xs btn-outline btn-info min-h-[36px]">تغییر قیمت</button>
                            <button type="button" wire:click="stopSchedule({{ $s->id }})" wire:confirm="این خط پروازی متوقف شود؟" class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400 min-h-[36px]">توقف خط</button>
                        </div>
                    </div>
                </div>
            @empty
                <div class="text-center py-6 text-xs text-base-content/70 bg-base-200/40 rounded-xl">هنوز خط پروازی خودکاری ثبت نکرده‌اید.</div>
            @endforelse
        </div>

        <!-- Desktop Table -->
        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="خطوط پروازی فعال">
            <table class="table table-sm w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>حالت عملیات</th>
                        <th>هواپیما</th>
                        <th>مسیر رفت‌وبرگشت</th>
                        <th>تعرفه فعال</th>
                        <th>پرواز بعدی</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($mySchedules as $s)
                        @php
                            $isCargoS = $s->isCargo();
                            $isVipS = $s->isVip();
                        @endphp
                        <tr>
                            <td>
                                <span class="badge badge-xs font-black {{ $isCargoS ? 'badge-warning text-slate-950' : ($isVipS ? 'badge-secondary' : 'badge-info') }}">
                                    {{ $isCargoS ? 'باری CARGO' : ($isVipS ? 'VIP اختصاصی' : 'مسافری عادی') }}
                                </span>
                            </td>
                            <td class="font-bold text-base-content">{{ $s->airlineAirplane->callsign }} <span class="text-base-content/70 block text-[10px] font-normal">{{ $s->airlineAirplane->airplane->name }}</span></td>
                            <td>
                                <span class="route-code-ltr font-bold text-base-content">
                                    <span>{{ $s->outboundOrigin->airport->iata_code }}</span>
                                    <span>↔</span>
                                    <span>{{ $s->outboundDestination->airport->iata_code }}</span>
                                </span>
                            </td>
                            <td class="tabular-nums-ltr font-bold">
                                @if($isCargoS)
                                    <span class="text-orange-700 dark:text-orange-400">عمومی ${{ $s->general_cargo_rate_per_kg }}/kg • فوری ${{ $s->express_cargo_rate_per_kg }}/kg</span>
                                @elseif($isVipS)
                                    <span class="text-purple-700 dark:text-purple-400">VIP ${{ number_format($s->vip_price) }}</span>
                                @else
                                    <span>Eco ${{ $s->eco_price }} • Biz ${{ $s->biz_price }} • VIP ${{ $s->vip_price }}</span>
                                @endif
                            </td>
                            <td>
                                <span>{{ $s->next_leg === 'outbound' ? 'رفت' : 'برگشت' }}</span>
                                <span class="block text-[10px] text-base-content/70 tabular-nums-ltr">سوخت ذخیره {{ $s->fuel_reserve_pct ?? 15 }}%</span>
                            </td>
                            <td>
                                <div class="flex items-center gap-1.5">
                                    <button type="button" wire:click="startEditSchedule({{ $s->id }})" class="btn btn-xs btn-outline btn-info">تغییر قیمت</button>
                                    <button type="button" wire:click="stopSchedule({{ $s->id }})" wire:confirm="این خط پروازی متوقف شود؟" class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400">توقف خط</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center py-6 text-base-content/70">هنوز خط پروازی خودکاری ثبت نکرده‌اید.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Route Profitability & Load Factor Analytics -->
    <x-route-analytics-panel :analytics="$routeAnalytics" />

    <!-- Live Flight Monitor (Strictly Badged PASSENGER / VIP / CARGO) -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <div class="flex items-center justify-between gap-2">
            <h2 class="font-black text-base text-base-content">مانیتور پروازهای اتاق مسابقه (شفافیت قیمت رقبا)</h2>
            <span class="badge badge-ghost badge-xs shrink-0">۲۵ پرواز اخیر</span>
        </div>

        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="مانیتور پروازها">
            <table class="table table-xs w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>شماره پرواز</th>
                        <th>حالت</th>
                        <th>ایرلاین</th>
                        <th>مسیر</th>
                        <th>هواپیما</th>
                        <th>نرخ</th>
                        <th>بار / مسافر</th>
                        <th>سود خالص</th>
                        <th>وضعیت</th>
                        <th>کنترل</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentFlights as $fl)
                        @php
                            $isCargoF = $fl->isCargo();
                            $isVipF = $fl->isVip();
                        @endphp
                        <tr class="{{ $fl->airline_id === $airline->id ? 'bg-amber-500/5' : '' }}">
                            <td class="font-black tabular-nums-ltr">
                                {{ $fl->flight_number }}
                                @if($fl->flight_type->value === 'ferry')
                                    <span class="badge badge-xs badge-secondary block mt-0.5">Ferry</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge badge-xs font-black {{ $isCargoF ? 'badge-warning text-slate-950' : ($isVipF ? 'badge-secondary' : 'badge-info') }}">
                                    {{ $isCargoF ? 'CARGO' : ($isVipF ? 'VIP' : 'مسافری') }}
                                </span>
                            </td>
                            <td class="font-bold">{{ $fl->airline->name }}</td>
                            <td>
                                <span class="route-code-ltr font-bold">
                                    <span>{{ $fl->originAirport->airport->iata_code }}</span>
                                    <span>→</span>
                                    <span>{{ $fl->divertedToDiversionAirport?->iata_code ?? $fl->divertedToMatchAirport?->airport?->iata_code ?? $fl->destinationAirport->airport->iata_code }}</span>
                                </span>
                                @if($fl->detour_distance_km > 0)
                                    <span class="block text-[10px] font-bold text-amber-700 dark:text-amber-400">دور زدن <bdi dir="ltr" class="tabular-nums-ltr">+{{ number_format($fl->detour_distance_km) }} km</bdi></span>
                                @endif
                            </td>
                            <td class="text-[11px]">{{ $fl->airlineAirplane->airplane->name }}</td>
                            <td class="tabular-nums-ltr">
                                @if($fl->flight_type->value === 'ferry')
                                    <span class="text-base-content/70">انتقال خالی</span>
                                @elseif($isCargoF)
                                    <span class="text-orange-700 dark:text-orange-400 font-bold"><bdi dir="ltr">${{ $fl->general_cargo_rate }} / ${{ $fl->express_cargo_rate }}/kg</bdi></span>
                                @elseif($isVipF)
                                    <span class="text-purple-700 dark:text-purple-400 font-bold"><bdi dir="ltr">${{ number_format($fl->vip_price) }}</bdi></span>
                                @else
                                    <bdi dir="ltr">${{ $fl->eco_price }} / ${{ $fl->biz_price }}</bdi>
                                @endif
                            </td>
                            <td class="tabular-nums-ltr">
                                @if($isCargoF)
                                    <strong class="text-orange-700 dark:text-orange-400"><bdi dir="ltr">{{ number_format($fl->totalCargoKg()) }} kg</bdi></strong>
                                @else
                                    <strong class="text-sky-700 dark:text-cyan-400">{{ $fl->totalPassengers() }} نفر</strong>
                                @endif
                            </td>
                            <td class="font-bold tabular-nums-ltr {{ $fl->net_profit >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                <bdi dir="ltr">{{ $fl->is_revenue_settled ? ($fl->net_profit >= 0 ? '+' : '-') . '$' . number_format(abs($fl->net_profit)) : '—' }}</bdi>
                            </td>
                            <td>
                                <span class="badge badge-xs {{ $fl->status->badgeClass() }}">{{ $fl->status->labelFa() }}</span>
                                @if($fl->emergency_type)
                                    <span class="flex items-center gap-1 text-[10px] text-red-700 dark:text-rose-400 font-bold mt-0.5 truncate max-w-[160px]">
                                        <x-icon name="shield-alert" class="w-3 h-3 shrink-0" />
                                        <span class="truncate">{{ $fl->emergency_type->labelFa() }}</span>
                                    </span>
                                @elseif($fl->crash_reason_fa)
                                    <span class="flex items-center gap-1 text-[10px] text-red-700 dark:text-rose-400 font-bold mt-0.5 max-w-[180px] truncate" title="{{ $fl->crash_reason_fa }}">
                                        <x-icon name="alert" class="w-3 h-3 shrink-0" />
                                        <span class="truncate">{{ $fl->crash_reason_fa }}</span>
                                    </span>
                                @endif
                            </td>
                            <td>
                                @if($fl->airline_id === $airline->id && in_array($fl->status->value, ['scheduled', 'boarding', 'delayed'], true))
                                    <div class="flex gap-1">
                                        <button type="button" wire:click="delayFlight({{ $fl->id }})" class="btn btn-xs btn-ghost text-amber-700 dark:text-amber-400">تأخیر</button>
                                        <button type="button" wire:click="cancelFlight({{ $fl->id }})" wire:confirm="لغو پرواز شامل خسارت و افت اعتبار است. ادامه؟" class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400">لغو</button>
                                    </div>
                                @else
                                    <span class="text-base-content/70">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center py-6 text-base-content/70">هنوز پروازی در این اتاق ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Mobile Monitor Cards (Full Desktop Parity: Prices, Detour, Emergency/Crash & Delay/Cancel Controls) -->
        <div class="md:hidden space-y-2.5">
            @forelse($recentFlights as $fl)
                @php
                    $isCargoF = $fl->isCargo();
                    $isVipF = $fl->isVip();
                    $canControlMobile = $fl->airline_id === $airline->id && in_array($fl->status->value, ['scheduled', 'boarding', 'delayed'], true);
                @endphp
                <div class="p-3.5 rounded-xl border text-xs space-y-2 {{ $fl->airline_id === $airline->id ? 'bg-amber-500/10 border-amber-500/40' : 'bg-base-200/70 border-base-300' }}">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="font-black text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $fl->flight_number }}</bdi></span>
                            @if($fl->flight_type->value === 'ferry')
                                <span class="badge badge-xs badge-secondary font-bold">Ferry</span>
                            @endif
                            <span class="badge badge-xs font-black {{ $isCargoF ? 'badge-warning text-slate-950' : ($isVipF ? 'badge-secondary' : 'badge-info') }}">{{ $isCargoF ? 'CARGO' : ($isVipF ? 'VIP' : 'مسافری') }}</span>
                            <span class="badge badge-xs {{ $fl->status->badgeClass() }}">{{ $fl->status->labelFa() }}</span>
                        </div>
                        <span class="route-code-ltr font-black text-amber-700 dark:text-amber-400 shrink-0">
                            <span>{{ $fl->originAirport->airport->iata_code }}</span>
                            <span>→</span>
                            <span>{{ $fl->divertedToDiversionAirport?->iata_code ?? $fl->divertedToMatchAirport?->airport?->iata_code ?? $fl->destinationAirport->airport->iata_code }}</span>
                        </span>
                    </div>

                    <div class="text-[11px] text-base-content/75 truncate">{{ $fl->airline->name }} • {{ $fl->airlineAirplane->airplane->name }}</div>

                    @if($fl->detour_distance_km > 0)
                        <div class="text-[11px] font-bold text-amber-700 dark:text-amber-400">
                            دور زدن حریم بسته: <bdi dir="ltr" class="tabular-nums-ltr">+{{ number_format($fl->detour_distance_km) }} km</bdi>
                        </div>
                    @endif

                    @if($fl->emergency_type)
                        <div class="flex items-center gap-1.5 text-[11px] text-red-700 dark:text-rose-400 font-bold bg-error/10 border border-error/30 rounded-lg px-2.5 py-1.5">
                            <x-icon name="shield-alert" class="w-3.5 h-3.5 shrink-0" />
                            <span>{{ $fl->emergency_type->labelFa() }}</span>
                        </div>
                    @elseif($fl->crash_reason_fa)
                        <div class="flex items-center gap-1.5 text-[11px] text-red-700 dark:text-rose-400 font-bold bg-error/10 border border-error/30 rounded-lg px-2.5 py-1.5">
                            <x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />
                            <span>{{ $fl->crash_reason_fa }}</span>
                        </div>
                    @endif

                    <div class="grid grid-cols-3 gap-1.5 bg-base-100 rounded-lg p-2 border border-base-300/60 text-center">
                        <div>
                            <div class="text-[10px] text-base-content/70">نرخ</div>
                            <div class="font-bold tabular-nums-ltr">
                                @if($fl->flight_type->value === 'ferry')
                                    <span class="text-base-content/70">خالی</span>
                                @elseif($isCargoF)
                                    <span class="text-orange-700 dark:text-orange-400"><bdi dir="ltr">${{ $fl->general_cargo_rate }}/${{ $fl->express_cargo_rate }}</bdi></span>
                                @elseif($isVipF)
                                    <span class="text-purple-700 dark:text-purple-400"><bdi dir="ltr">${{ number_format($fl->vip_price) }}</bdi></span>
                                @else
                                    <bdi dir="ltr">${{ $fl->eco_price }} / ${{ $fl->biz_price }}</bdi>
                                @endif
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">{{ $isCargoF ? 'بار' : 'مسافر' }}</div>
                            <div class="font-bold tabular-nums-ltr">
                                @if($isCargoF)
                                    <bdi dir="ltr">{{ number_format($fl->totalCargoKg()) }} kg</bdi>
                                @else
                                    {{ $fl->totalPassengers() }} نفر
                                @endif
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">سود خالص</div>
                            <div class="font-black tabular-nums-ltr {{ $fl->net_profit >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                <bdi dir="ltr">{{ $fl->is_revenue_settled ? ($fl->net_profit >= 0 ? '+' : '-') . '$' . number_format(abs($fl->net_profit)) : '—' }}</bdi>
                            </div>
                        </div>
                    </div>

                    @if($canControlMobile)
                        <div class="grid grid-cols-2 gap-2 pt-1">
                            <button type="button" wire:click="delayFlight({{ $fl->id }})"
                                    class="btn btn-xs btn-outline border-amber-500/60 text-amber-700 dark:text-amber-400 font-bold min-h-[40px]">
                                تأخیر پرواز
                            </button>
                            <button type="button" wire:click="cancelFlight({{ $fl->id }})"
                                    wire:confirm="لغو پرواز شامل خسارت و افت اعتبار است. ادامه؟"
                                    class="btn btn-xs btn-outline btn-error font-bold min-h-[40px]">
                                لغو پرواز
                            </button>
                        </div>
                    @endif
                </div>
            @empty
                <div class="text-center py-6 text-xs text-base-content/70 bg-base-200/40 rounded-xl">هنوز پروازی ثبت نشده است.</div>
            @endforelse
        </div>
    </div>

    <!-- Accessible Strict 2-Mode Edit Schedule Pricing Modal -->
    @if($editingScheduleId)
        <div class="fixed inset-0 z-[75] flex items-center justify-center bg-slate-950/75 backdrop-blur-xs p-4"
             role="dialog" aria-modal="true" aria-labelledby="edit-schedule-title"
             x-data
             x-init="$nextTick(() => $refs.editScheduleCard?.focus())"
             x-on:keydown.escape.window="$wire.closeEditSchedule()"
             wire:click.self="closeEditSchedule">
            <div x-ref="editScheduleCard" tabindex="-1" class="bg-base-100 text-base-content border border-info/50 rounded-2xl w-full max-w-md max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6 space-y-4 shadow-2xl text-xs focus:outline-none">
                <div class="flex justify-between items-center gap-2">
                    <h3 id="edit-schedule-title" class="font-black text-base text-base-content">
                        ویرایش تعرفه خط ({{ $editMode === 'cargo' ? 'باری CARGO' : ($editTier === 'vip' ? 'VIP اختصاصی' : 'مسافری عادی') }})
                    </h3>
                    <button type="button" wire:click="closeEditSchedule" aria-label="بستن"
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

                <form wire:submit="saveSchedulePricing" novalidate class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @if($editMode === 'cargo')
                        <div>
                            <label for="edit_gen_cargo" class="form-label">بار عمومی ($/kg)</label>
                            <input wire:model="editGenCargo" id="edit_gen_cargo" type="number" step="0.01" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editGenCargo')" />
                        </div>
                        <div>
                            <label for="edit_exp_cargo" class="form-label">بار فوری ($/kg)</label>
                            <input wire:model="editExpCargo" id="edit_exp_cargo" type="number" step="0.01" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editExpCargo')" />
                        </div>
                    @elseif($editTier === 'vip')
                        <div class="sm:col-span-2">
                            <label for="edit_vip" class="form-label">بلیط VIP اختصاصی ($)</label>
                            <input wire:model="editVip" id="edit_vip" type="number" step="10" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editVip')" />
                        </div>
                    @else
                        <div>
                            <label for="edit_eco" class="form-label">اکونومی ($)</label>
                            <input wire:model="editEco" id="edit_eco" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editEco')" />
                        </div>
                        <div>
                            <label for="edit_biz" class="form-label">بیزنس ($)</label>
                            <input wire:model="editBiz" id="edit_biz" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editBiz')" />
                        </div>
                        <div>
                            <label for="edit_vip" class="form-label">VIP ($)</label>
                            <input wire:model="editVip" id="edit_vip" type="number" step="1" min="0" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('editVip')" />
                        </div>
                    @endif
                    <div class="{{ $editMode === 'cargo' || $editTier === 'vip' ? 'sm:col-span-2' : '' }}">
                        <label for="edit_fuel_reserve" class="form-label">ذخیره سوخت احتیاطی ICAO</label>
                        <select wire:model="editFuelReservePct" id="edit_fuel_reserve" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                            <option value="10">۱۰٪ (اقتصادی)</option>
                            <option value="15">۱۵٪ (استاندارد ICAO)</option>
                            <option value="25">۲۵٪ (ایمنی بالا)</option>
                        </select>
                        <x-input-error :messages="$errors->get('editFuelReservePct')" />
                    </div>
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveSchedulePricing"
                            class="btn btn-info sm:col-span-2 font-black min-h-[44px]">
                        <span wire:loading.remove wire:target="saveSchedulePricing">ذخیره قیمت‌های جدید</span>
                        <span wire:loading wire:target="saveSchedulePricing" class="loading loading-spinner loading-xs"></span>
                    </button>
                </form>
            </div>
        </div>
    @endif
</div>
