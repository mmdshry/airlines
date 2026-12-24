<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5">
    <!-- Header & Horizontally Scrollable Pill Tabs -->
    <div data-tour="fleet-market" class="bg-base-100 rounded-2xl border border-base-300 p-4 shadow-sm flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <h1 class="text-lg sm:text-xl font-black text-base-content">آشیانه ناوگان، تبدیل P2F و فروشگاه {{ $totalCatalogCount }} هواپیما</h1>
            <p class="text-xs text-base-content/70 mt-1">
                موجودی نقد: <strong class="text-emerald-700 dark:text-emerald-400 tabular-nums-ltr">${{ number_format($cashBalance) }}</strong>
                • شاخص سوخت: <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr">{{ number_format($match->global_fuel_index, 2) }}x</strong>
                • آشیانه MRO هاب: <strong class="text-purple-700 dark:text-purple-400">سطح {{ $homeMroLevel }} {{ $homeMroLevel >= 2 ? '(مجاز به P2F)' : '(برای P2F سطح ۲ لازم است)' }}</strong>
            </p>
        </div>

        <div role="tablist" aria-label="بخش‌های ناوگان" class="flex items-center gap-1.5 overflow-x-auto flex-nowrap bg-base-200 p-1.5 rounded-xl border border-base-300">
            <button type="button" role="tab" aria-selected="{{ $tab === 'my_fleet' ? 'true' : 'false' }}" wire:click="setTab('my_fleet')"
                    class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ $tab === 'my_fleet' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost text-base-content/80' }}">
                ناوگان من ({{ $myFleet->count() }})
            </button>
            <button type="button" role="tab" aria-selected="{{ $tab === 'showroom' ? 'true' : 'false' }}" wire:click="setTab('showroom')"
                    class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ $tab === 'showroom' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost text-base-content/80' }}">
                فروشگاه نو (قیمت بازار واقعی)
            </button>
            <button type="button" role="tab" aria-selected="{{ $tab === 'classic_used' ? 'true' : 'false' }}" wire:click="setTab('classic_used')"
                    class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ $tab === 'classic_used' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost text-base-content/80' }}">
                کلاسیک و کارکرده (Used Market)
            </button>
            <button type="button" role="tab" aria-selected="{{ $tab === 'leases' ? 'true' : 'false' }}" wire:click="setTab('leases')"
                    class="btn btn-sm min-h-[38px] whitespace-nowrap shrink-0 {{ $tab === 'leases' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost text-base-content/80' }}">
                بازار اجاره LRF (Dry / Wet)
            </button>
        </div>
    </div>

    <!-- Side-by-Side Aircraft Comparison Strip (Up to 3 models) -->
    @if($comparedModels->isNotEmpty())
        <div class="bg-base-100 rounded-2xl border border-amber-500/50 p-4 shadow-md space-y-3">
            <div class="flex items-center justify-between gap-2">
                <h2 class="font-black text-sm text-amber-700 dark:text-amber-400 flex items-center gap-1.5">
                    <x-icon name="scale" class="w-4 h-4" />
                    <span>مقایسه فنی کنار هم ({{ $comparedModels->count() }} / 3)</span>
                </h2>
                <button type="button" wire:click="clearCompare" class="btn btn-xs btn-ghost border border-base-300 min-h-[34px]">پاک کردن مقایسه</button>
            </div>
            <div class="table-wrapper" tabindex="0" role="region" aria-label="جدول مقایسه هواپیماها">
                <table class="table table-xs w-full">
                    <thead>
                        <tr class="bg-base-200">
                            <th class="sticky start-0 z-20 bg-base-200">شاخص فنی واقعی</th>
                            @foreach($comparedModels as $cm)
                                <th>
                                    <div class="flex items-center gap-2 min-w-[150px]">
                                        <div class="aircraft-stage h-8 w-14 rounded px-1 shrink-0">
                                            <img src="{{ $cm->image_url }}" alt="{{ $cm->name }}" class="h-7 object-contain" />
                                        </div>
                                        <span class="font-bold text-base-content">{{ $cm->name }}</span>
                                    </div>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">قیمت واقعی بازار</th>
                            @foreach($comparedModels as $cm)
                                <td class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($cm->purchase_price) }}</bdi></td>
                            @endforeach
                        </tr>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">بُرد / ماخ / V-Rotate</th>
                            @foreach($comparedModels as $cm)<td class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($cm->range_km) }} km • M{{ number_format((float) $cm->cruise_mach, 2) }} • {{ $cm->v_rotate_kts }}kt</bdi></td>@endforeach
                        </tr>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">باند تیک‌آف / فرود (متر)</th>
                            @foreach($comparedModels as $cm)<td class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($cm->takeoff_runway_m) }}m / {{ number_format($cm->landing_runway_m) }}m</bdi></td>@endforeach
                        </tr>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">ظرفیت (حالت مجزا)</th>
                            @foreach($comparedModels as $cm)
                                <td class="tabular-nums-ltr font-bold">
                                    @if($cm->isCargoOnly())
                                        <span class="text-orange-700 dark:text-orange-400">باری <bdi dir="ltr">{{ number_format($cm->effectiveCargoKg()) }} kg</bdi></span>
                                    @else
                                        <span><bdi dir="ltr">{{ $cm->base_seats }}</bdi> صندلی (سقف <bdi dir="ltr">{{ $cm->max_exit_seats }}</bdi>)</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">Max Payload / Max Fuel</th>
                            @foreach($comparedModels as $cm)<td class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($cm->max_payload_kg) }} kg / {{ number_format($cm->max_fuel_kg) }} kg</bdi></td>@endforeach
                        </tr>
                        <tr>
                            <th class="sticky start-0 z-10 bg-base-100 text-xs">خدمه و هزینه ساعتی کرو</th>
                            @foreach($comparedModels as $cm)<td class="tabular-nums-ltr"><bdi dir="ltr">{{ $cm->crew_pilots }}</bdi> خلبان + <bdi dir="ltr">{{ $cm->crew_cabin }}</bdi> کابین • <bdi dir="ltr">${{ number_format($cm->crew_cost_per_hour) }}/h</bdi></td>@endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- TAB 1: MY FLEET -->
    @if($tab === 'my_fleet')
        <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-4">
            @forelse($myFleet as $ac)
                @php
                    $plane = $ac->airplane;
                    $cond = (float) $ac->condition;
                    $condColor = $cond >= 70 ? 'progress-success' : ($cond >= 45 ? 'progress-warning' : 'progress-error');
                    $isCargoAc = $ac->effectiveFlightMode()->isCargo();
                    $isVipAc = $ac->effectiveSubMode()->value === 'vip';
                    $isWetLeased = $ac->activeLease && $ac->activeLease->lease_type->value === 'wet' && $ac->activeLease->lessee_airline_id === $airline->id;
                    $checkAInt = max(100, (int) ($plane->check_a_interval_fh ?: 500));
                    $checkCInt = max(1000, (int) ($plane->check_c_interval_fh ?: 6000));
                    $checkAPct = min(100, round(((float) $ac->fh_since_check_a / $checkAInt) * 100));
                    $checkCPct = min(100, round(((float) $ac->fh_since_check_c / $checkCInt) * 100));
                    $isAtHome = $homeHub && $ac->current_match_airport_id === $homeHub->id && ! $ac->isGroundedAtDiversion();
                    $canConvertP2f = $ac->owner_airline_id === $airline->id
                        && $ac->operator_airline_id === $airline->id
                        && $ac->status->value === 'idle'
                        && ! $ac->isP2fConverted()
                        && $plane->isP2fConvertible();
                    $p2fDiscount = (float) config("game.airport_modules.mro_hangar.{$homeMroLevel}.p2f_discount", 0.0);
                    $p2fEstCost = (int) round(max(1_000_000, (int) $plane->p2f_conversion_cost) * max(0.5, 1.0 - $p2fDiscount));
                @endphp
                <div wire:key="my-plane-{{ $ac->id }}" class="bg-base-100 rounded-2xl border {{ $ac->isGroundedAtDiversion() ? 'border-error ring-1 ring-error/40' : ($ac->isP2fConverting() ? 'border-accent ring-1 ring-accent/40' : 'border-base-300') }} shadow-sm flex flex-col">
                    <div class="aircraft-stage h-36 rounded-t-2xl overflow-hidden border-b border-base-300 p-4">
                        <img src="{{ $plane->image_url }}" alt="{{ $plane->name }}" class="max-h-28 object-contain" />
                        <span class="absolute top-2.5 right-2.5 badge badge-sm {{ $ac->status->badgeClass() }} font-bold">{{ $ac->status->labelFa() }}</span>
                        <span class="absolute top-2.5 left-2.5 badge badge-sm badge-neutral tabular-nums-ltr font-black">{{ $ac->callsign }}</span>
                        <span class="absolute bottom-2 right-2.5 badge badge-xs font-black gap-1 {{ $isCargoAc ? 'badge-warning text-slate-950' : ($isVipAc ? 'badge-secondary' : 'badge-info') }}">
                            @if($ac->isP2fConverted())
                                <x-icon name="box" class="w-3 h-3 shrink-0" />
                                <span>P2F باری</span>
                            @elseif($isCargoAc)
                                <x-icon name="box" class="w-3 h-3 shrink-0" />
                                <span>باری CARGO</span>
                            @elseif($isVipAc)
                                <x-icon name="sparkles" class="w-3 h-3 shrink-0" />
                                <span>VIP اختصاصی</span>
                            @else
                                <x-icon name="plane" class="w-3 h-3 shrink-0" />
                                <span>مسافری</span>
                            @endif
                        </span>
                    </div>

                    <div class="p-4 space-y-3 flex-1 flex flex-col justify-between text-xs">
                        <div class="space-y-2.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-black text-sm text-base-content truncate">{{ $plane->name }}</div>
                                    <div class="text-[11px] text-base-content/70">{{ $plane->category->labelFa() }} • {{ $ac->cabin_layout->labelFa() }}</div>
                                    @if($isWetLeased)
                                        <span class="badge badge-xs badge-info font-bold mt-1">Wet Lease (کرو، بیمه و تعمیرات با موجر)</span>
                                    @endif
                                </div>
                                <div class="text-end shrink-0">
                                    <div class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($ac->depreciatedValue()) }}</bdi></div>
                                    <div class="text-[10px] text-base-content/70">ارزش روز</div>
                                </div>
                            </div>

                            <!-- DIVERTED_GROUNDED Alert Box -->
                            @if($ac->isGroundedAtDiversion())
                                <div class="p-2.5 rounded-xl bg-error/15 border border-error/50 text-red-800 dark:text-rose-200 space-y-1.5">
                                    <div class="font-black flex items-start gap-1.5">
                                        <x-icon name="shield-alert" class="w-4 h-4 shrink-0 mt-0.5" />
                                        <span>زمین‌گیر پس از فرود اضطراری در {{ $ac->currentDiversionAirport?->city_fa ?? $ac->currentAirport?->airport?->city_fa }} (<bdi dir="ltr" class="tabular-nums-ltr">{{ $ac->currentDiversionAirport?->iata_code ?? $ac->currentAirport?->airport?->iata_code }}</bdi>)</span>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5">
                                        <button type="button" wire:click="quickFerryFromDiversion({{ $ac->id }})" wire:loading.attr="disabled"
                                                class="btn btn-xs btn-error font-black min-h-[38px]">
                                            اعزام Ferry بازگشت به هاب اصلی
                                        </button>
                                        <button type="button" wire:click="openFerryModal({{ $ac->id }})" class="btn btn-xs btn-outline btn-error min-h-[38px]">
                                            انتخاب هاب مقصد
                                        </button>
                                    </div>
                                </div>
                            @endif

                            <!-- P2F_CONVERTING Progress Box -->
                            @if($ac->isP2fConverting())
                                <div class="p-2.5 rounded-xl bg-accent/15 border border-accent/50 text-base-content space-y-1">
                                    <div class="font-black text-purple-700 dark:text-accent flex items-center gap-1.5">
                                        <x-icon name="box" class="w-4 h-4 shrink-0" />
                                        <span>در خط تبدیل ساختاری P2F به باری خالص (<bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($plane->p2f_cargo_capacity_kg) }} kg</bdi>)</span>
                                    </div>
                                    @if($ac->p2f_completes_at)
                                        <div class="text-[10.5px] text-base-content/75">تکمیل تخمینی: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($ac->p2f_completes_at)->format('H:i:s') }}</bdi></strong></div>
                                    @endif
                                </div>
                            @endif

                            <!-- Strict 2-Mode Core Telemetry Box (ZERO belly cargo on passenger/private planes!) -->
                            <div class="grid grid-cols-3 gap-1.5 text-center bg-base-200/70 rounded-xl p-2 border border-base-300/60">
                                <div>
                                    <div class="text-[10px] text-base-content/70">مکان فعلی</div>
                                    <div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $ac->currentDiversionAirport?->iata_code ?? $ac->currentAirport?->airport?->iata_code }}</bdi></div>
                                    <div class="text-[9px] text-base-content/70 truncate">{{ $ac->currentDiversionAirport?->city_fa ?? $ac->currentAirport?->airport?->city_fa }}</div>
                                </div>
                                @if($isCargoAc)
                                    <div>
                                        <div class="text-[10px] text-base-content/70">ظرفیت باری خالص</div>
                                        <div class="font-black text-orange-700 dark:text-orange-400 tabular-nums-ltr"><bdi dir="ltr">{{ number_format($ac->effectiveCargoCapacityKg()) }} kg</bdi></div>
                                    </div>
                                    <div>
                                        <div class="text-[10px] text-base-content/70">Max Payload</div>
                                        <div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ number_format($plane->max_payload_kg) }} kg</bdi></div>
                                    </div>
                                @else
                                    <div>
                                        <div class="text-[10px] text-base-content/70">صندلی E/B/V</div>
                                        <div class="font-bold text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr">{{ $ac->eco_seats }}/{{ $ac->biz_seats }}/{{ $ac->vip_seats }}</bdi></div>
                                    </div>
                                    <div>
                                        <div class="text-[10px] text-base-content/70">کل صندلی</div>
                                        <div class="font-bold text-base-content tabular-nums-ltr">{{ $ac->effectiveTotalSeats() }} نفر</div>
                                    </div>
                                @endif
                            </div>

                            <!-- Real Aviation Specs Strip -->
                            <div class="grid grid-cols-2 gap-x-2 gap-y-1 bg-base-200/40 rounded-xl p-2 border border-base-300/50 text-[10.5px]">
                                <div>باند T/O & LND: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($plane->takeoff_runway_m) }}m / {{ number_format($plane->landing_runway_m) }}m</bdi></strong></div>
                                <div>V-Rot / Mach: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ $plane->v_rotate_kts }}kt / M{{ number_format((float) $plane->cruise_mach, 2) }}</bdi></strong></div>
                                <div>سوخت / Payload: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($plane->max_fuel_kg) }} / {{ number_format($plane->max_payload_kg) }}kg</bdi></strong></div>
                                <div>کرو: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ $plane->crew_pilots }}P+{{ $plane->crew_cabin }}C (${{ number_format($plane->crew_cost_per_hour) }}/h)</bdi></strong></div>
                            </div>

                            <!-- FH + FC Maintenance & Check A / Check C Gauges -->
                            <div class="space-y-1.5">
                                <div class="flex justify-between text-[11px]">
                                    <span class="text-base-content/80">سلامت فنی — <strong class="{{ $cond < 35 ? 'text-red-700 dark:text-rose-400' : ($cond < 70 ? 'text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400') }}">{{ $cond < 35 ? 'خطر نقص میان‌پرواز!' : ($cond < 70 ? 'نیاز به سرویس' : 'ایمن') }}</strong></span>
                                    <span class="font-black text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ number_format($cond, 1) }}%</bdi></span>
                                </div>
                                <progress class="progress {{ $condColor }} w-full h-2" value="{{ $cond }}" max="100"></progress>

                                <div class="grid grid-cols-2 gap-2 pt-0.5 text-[10px]">
                                    <div>
                                        <div class="flex justify-between tabular-nums-ltr">
                                            <span>Check A</span>
                                            <span class="{{ $ac->needsCheckA() ? 'text-red-700 dark:text-rose-400 font-black' : '' }}"><bdi dir="ltr">{{ number_format((float) $ac->fh_since_check_a, 0) }}/{{ $checkAInt }} FH</bdi></span>
                                        </div>
                                        <progress class="progress {{ $checkAPct >= 90 ? 'progress-error' : 'progress-info' }} w-full h-1" value="{{ $checkAPct }}" max="100"></progress>
                                    </div>
                                    <div>
                                        <div class="flex justify-between tabular-nums-ltr">
                                            <span>Check C</span>
                                            <span class="{{ $ac->needsCheckC() ? 'text-red-700 dark:text-rose-400 font-black' : '' }}"><bdi dir="ltr">{{ number_format((float) $ac->fh_since_check_c, 0) }}/{{ $checkCInt }} FH</bdi></span>
                                        </div>
                                        <progress class="progress {{ $checkCPct >= 90 ? 'progress-error' : 'progress-secondary' }} w-full h-1" value="{{ $checkCPct }}" max="100"></progress>
                                    </div>
                                </div>

                                <div class="text-[10px] text-base-content/70 flex items-center justify-between gap-2 flex-wrap">
                                    <span>ساعات: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format($ac->total_flight_hours, 1) }} FH</bdi></strong> • سیکل: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format((int) $ac->total_flight_cycles) }} FC</bdi></strong></span>
                                    @if($ac->operator_airline_id === $airline->id)
                                        <div class="flex items-center gap-1.5">
                                            <label for="auto_maint_{{ $ac->id }}" class="text-base-content/75 font-semibold">خودکار:</label>
                                            <select id="auto_maint_{{ $ac->id }}"
                                                    name="auto_maintenance_{{ $ac->id }}"
                                                    aria-label="آستانه سرویس خودکار {{ $ac->callsign }}"
                                                    wire:change="updateAutoMaint({{ $ac->id }}, $event.target.value)"
                                                    class="select select-bordered select-xs min-h-[38px] text-[11px] bg-base-100">
                                                @foreach([45, 55, 70, 80] as $pct)
                                                    <option value="{{ $pct }}" @selected((int) $ac->auto_maintenance_threshold === $pct)>زیر {{ $pct }}%</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        @if($ac->operator_airline_id === $airline->id)
                            <div class="space-y-2 pt-2.5 border-t border-base-300">
                                <div class="flex flex-wrap gap-1.5">
                                    @if($ac->status->value === 'idle')
                                        <button type="button" wire:click="openFerryModal({{ $ac->id }})" class="btn btn-xs btn-secondary font-bold min-h-[38px]">
                                            انتقال خالی (Ferry)
                                        </button>
                                    @endif
                                    @if(in_array($ac->status->value, ['idle', 'scheduled', 'diverted_grounded'], true))
                                        <button type="button" wire:click="maintain({{ $ac->id }}, 'check_a')" wire:loading.attr="disabled" wire:target="maintain({{ $ac->id }}, 'check_a')"
                                                class="btn btn-xs btn-outline btn-info min-h-[38px]">
                                            Check A (<bdi dir="ltr">+35%</bdi>)
                                        </button>
                                        <button type="button" wire:click="maintain({{ $ac->id }}, 'check_c')" wire:loading.attr="disabled" wire:target="maintain({{ $ac->id }}, 'check_c')"
                                                class="btn btn-xs btn-outline btn-success min-h-[38px]">
                                            Check C (<bdi dir="ltr">100%</bdi>)
                                        </button>
                                    @endif
                                    @if(! $isCargoAc && $plane->category->supportsCabinConfig() && $ac->status->value === 'idle')
                                        <div x-data="{ cabinMenuOpen: false }" @click.outside="cabinMenuOpen = false" @keydown.escape.window="cabinMenuOpen = false" class="relative">
                                            <button type="button"
                                                    @click="cabinMenuOpen = !cabinMenuOpen"
                                                    aria-haspopup="menu"
                                                    :aria-expanded="cabinMenuOpen"
                                                    class="btn btn-xs btn-outline min-h-[38px]">
                                                تغییر کابین
                                            </button>
                                            <ul x-show="cabinMenuOpen" x-cloak role="menu"
                                                class="menu bg-base-100 rounded-xl absolute bottom-full start-0 mb-1.5 z-40 w-52 max-w-[calc(100vw-3rem)] p-1.5 shadow-xl border border-base-300 text-xs">
                                                <li role="none"><button type="button" role="menuitem" @click="cabinMenuOpen = false" wire:click="retrofit({{ $ac->id }}, 'lcc')" class="min-h-[38px]">تمام‌اکونومی (LCC)</button></li>
                                                <li role="none"><button type="button" role="menuitem" @click="cabinMenuOpen = false" wire:click="retrofit({{ $ac->id }}, 'balanced')" class="min-h-[38px]">متعادل (Standard)</button></li>
                                                <li role="none"><button type="button" role="menuitem" @click="cabinMenuOpen = false" wire:click="retrofit({{ $ac->id }}, 'luxury')" class="min-h-[38px]">لوکس و بیزنس (Premium)</button></li>
                                                <li role="none">
                                                    <button type="button" role="menuitem" @click="cabinMenuOpen = false" wire:click="retrofit({{ $ac->id }}, 'all_vip')" class="min-h-[38px] font-bold text-purple-700 dark:text-purple-400">
                                                        <x-icon name="sparkles" class="w-3.5 h-3.5 shrink-0" />
                                                        <span>تمام VIP تجاری (All-VIP)</span>
                                                    </button>
                                                </li>
                                            </ul>
                                        </div>
                                    @endif
                                </div>

                                <!-- Formal P2F Conversion Action -->
                                @if($canConvertP2f)
                                    <button type="button"
                                            wire:click="convertToP2f({{ $ac->id }})"
                                            wire:confirm="هواپیمای {{ $ac->callsign }} با هزینه ${{ number_format($p2fEstCost) }} به هواپیمای باری خالص P2F ({{ number_format($plane->p2f_cargo_capacity_kg) }} kg) تبدیل شود؟ این عملیات دائمی است و صندلی‌ها حذف می‌شوند."
                                            wire:loading.attr="disabled"
                                            @disabled(! $isAtHome || $homeMroLevel < 2)
                                            class="btn btn-xs btn-outline btn-accent btn-block font-bold min-h-[38px] gap-1.5">
                                        <x-icon name="box" class="w-3.5 h-3.5 shrink-0" />
                                        @if($homeMroLevel < 2)
                                            <span>تبدیل به باری P2F (نیاز به آشیانه MRO سطح ۲)</span>
                                        @elseif(! $isAtHome)
                                            <span>تبدیل به باری P2F (هواپیما باید در هاب خانگی باشد)</span>
                                        @else
                                            <span>تبدیل به باری P2F (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($p2fEstCost) }}</bdi> ← <bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($plane->p2f_cargo_capacity_kg) }} kg</bdi>)</span>
                                        @endif
                                    </button>
                                @endif

                                @if($ac->owner_airline_id === $airline->id && $ac->status->value === 'idle' && $ac->purchase_value > 0)
                                    <div class="flex flex-wrap gap-1.5">
                                        <button type="button" wire:click="openSellModal({{ $ac->id }})" class="btn btn-xs btn-ghost border border-base-300 min-h-[38px]">آگهی فروش</button>
                                        <button type="button" wire:click="openLeaseModal({{ $ac->id }})" class="btn btn-xs btn-ghost border border-base-300 min-h-[38px]">آگهی اجاره LRF</button>
                                        <button type="button" wire:click="sellInstant({{ $ac->id }})" wire:confirm="فروش فوری به بازار با ۷۲٪ ارزش روز انجام شود؟" class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400 min-h-[38px]">فروش فوری (۷۲٪)</button>
                                    </div>
                                @endif
                            </div>
                        @else
                            <div class="badge badge-accent badge-sm font-bold">اجاره داده شده به رقیب (درآمد ساعتی LRF)</div>
                        @endif
                    </div>
                </div>
            @empty
                <div class="col-span-full text-center py-10 bg-base-100 rounded-2xl border border-base-300 text-sm text-base-content/70 space-y-3">
                    <p>هیچ هواپیمایی در ناوگان ندارید. از فروشگاه نو یا بازار کارکرده خرید یا اجاره کنید.</p>
                    <button type="button" wire:click="setTab('showroom')" class="btn btn-warning btn-sm text-slate-950 font-black">مشاهده فروشگاه هواپیماها</button>
                </div>
            @endforelse
        </div>
    @endif

    <!-- TAB 2 & 3: MODERN SHOWROOM & CLASSIC/USED MARKET -->
    @if(in_array($tab, ['showroom', 'classic_used'], true))
        @if($tab === 'classic_used' && $playerUsedPlanes->isNotEmpty())
            <div class="bg-base-100 rounded-2xl border border-sky-500/40 p-4 space-y-3">
                <h2 class="font-black text-sm text-sky-700 dark:text-cyan-400">هواپیماهای دست‌دوم عرضه‌شده توسط سایر بازیکنان</h2>
                <div class="grid md:grid-cols-3 gap-3">
                    @foreach($playerUsedPlanes as $up)
                        <div class="p-3 rounded-xl bg-base-200 border border-base-300 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <div class="aircraft-stage h-10 w-16 rounded p-0.5 shrink-0">
                                    <img src="{{ $up->airplane->image_url }}" class="h-9 object-contain" alt="{{ $up->airplane->name }}" />
                                </div>
                                <div class="min-w-0">
                                    <div class="font-bold text-xs text-base-content truncate">{{ $up->airplane->name }} ({{ $up->callsign }})</div>
                                    <div class="text-[10px] text-base-content/70">فروشنده: {{ $up->ownerAirline->name }} • مکان: <strong class="tabular-nums-ltr">{{ $up->currentAirport?->airport?->iata_code }}</strong> • سلامت {{ round($up->condition) }}%</div>
                                    <div class="font-black text-xs text-amber-700 dark:text-amber-400 tabular-nums-ltr">${{ number_format($up->sale_price) }}</div>
                                </div>
                            </div>
                            @if($up->owner_airline_id !== $airline->id)
                                <button type="button" wire:click="buyUsedPlayerPlane({{ $up->id }})" wire:loading.attr="disabled"
                                        class="btn btn-xs btn-warning text-slate-950 font-black min-h-[36px] shrink-0">خرید</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <!-- Pro Collapsible Filters Bar -->
        <div x-data="{ showFilters: false }" class="bg-base-100 rounded-2xl border border-base-300 p-4 shadow-sm space-y-3 text-xs">
            <div class="flex items-center gap-2">
                <label for="fleet_search" class="sr-only">جستجوی مدل یا سازنده</label>
                <input wire:model.live.debounce.250ms="search" id="fleet_search" type="search"
                       placeholder="جستجوی مدل یا سازنده (مثلاً Boeing 777-300ER, A350, Gulfstream)..."
                       class="input input-bordered input-sm flex-1 min-w-0 bg-base-100 min-h-[40px]" />
                <button type="button" @click="showFilters = !showFilters" :aria-expanded="showFilters"
                        class="btn btn-sm btn-ghost border border-base-300 md:hidden min-h-[40px] gap-1 shrink-0">
                    <x-icon name="filter" class="w-4 h-4" />
                    <span x-text="showFilters ? 'بستن' : 'فیلترها'"></span>
                </button>
                @if($search !== '' || $categoryFilter !== '' || $manufacturerFilter !== '' || $minRange > 0 || $maxRunwayM < 5000)
                    <button type="button" wire:click="resetFilters" class="btn btn-sm btn-ghost text-red-700 dark:text-rose-400 min-h-[40px] shrink-0">
                        حذف فیلتر
                    </button>
                @endif
            </div>

            <div :class="showFilters ? 'grid' : 'hidden md:grid'" class="grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5 pt-1">
                <div>
                    <label for="filter_category" class="form-label">دسته هواپیما</label>
                    <select wire:model.live="categoryFilter" id="filter_category" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="">همه دسته‌ها</option>
                        <option value="narrowbody">باریک‌پیکر مسافری</option>
                        <option value="widebody">پهن‌پیکر دوربرد</option>
                        <option value="regional">منطقه‌ای و ملخی</option>
                        <option value="private">جت شخصی VIP</option>
                        <option value="cargo">باری اختصاصی (Cargo)</option>
                        <option value="supersonic">فراصوت (Concorde)</option>
                    </select>
                </div>

                <div>
                    <label for="filter_manufacturer" class="form-label">سازنده</label>
                    <select wire:model.live="manufacturerFilter" id="filter_manufacturer" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="">همه سازندگان</option>
                        @foreach($manufacturers as $mfg)
                            <option value="{{ $mfg }}">{{ $mfg }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="filter_range" class="form-label">حداقل بُرد</label>
                    <select wire:model.live="minRange" id="filter_range" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="0">هر بُرد پروازی</option>
                        <option value="3000">حداقل ۳٬۰۰۰ کیلومتر</option>
                        <option value="6000">حداقل ۶٬۰۰۰ کیلومتر</option>
                        <option value="10000">حداقل ۱۰٬۰۰۰ کیلومتر</option>
                    </select>
                </div>

                <div>
                    <label for="filter_runway_m" class="form-label">حداکثر باند تیک‌آف (متر)</label>
                    <select wire:model.live="maxRunwayM" id="filter_runway_m" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="5000">همه طول باندها</option>
                        <option value="1800">تا ۱٬۸۰۰ متر (کوتاه)</option>
                        <option value="2500">تا ۲٬۵۰۰ متر (متوسط)</option>
                        <option value="3200">تا ۳٬۲۰۰ متر (بین‌المللی)</option>
                    </select>
                </div>

                <div>
                    <label for="filter_cabin" class="form-label">چیدمان کابین مسافری</label>
                    <select wire:model.live="selectedCabinLayout" id="filter_cabin" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="balanced">متعادل (Standard)</option>
                        <option value="lcc">تمام‌اکونومی (LCC)</option>
                        <option value="luxury">لوکس و بیزنس (Premium)</option>
                        <option value="all_vip">تمام VIP تجاری (All-VIP)</option>
                    </select>
                </div>

                <div>
                    <label for="filter_sort" class="form-label">مرتب‌سازی</label>
                    <select wire:model.live="sortBy" id="filter_sort" class="select select-bordered select-sm w-full bg-base-100 min-h-[40px]">
                        <option value="purchase_price">ارزان‌ترین (قیمت واقعی)</option>
                        <option value="range_km">بیشترین بُرد</option>
                        <option value="speed_kmh">سریع‌ترین</option>
                        <option value="base_seats">بیشترین صندلی</option>
                        <option value="cargo_capacity_kg">بیشترین ظرفیت بار</option>
                        <option value="fuel_burn_kg_per_km">کم‌مصرف‌ترین سوخت</option>
                        <option value="takeoff_runway_m">کوتاه‌ترین باند (متر)</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-4">
            @forelse($catalogAirplanes as $ap)
                @php
                    $buyPrice = (int) $ap->purchase_price; // Exact real-world Net / Used Market USD value
                    $dryTerms = $leaseTermsByModel[$ap->id]['dry'] ?? ['monthly_rate' => 0, 'hourly_rate' => 0, 'deposit_amount' => 0];
                    $wetTerms = $leaseTermsByModel[$ap->id]['wet'] ?? ['monthly_rate' => 0, 'hourly_rate' => 0, 'deposit_amount' => 0];
                    $isCompared = in_array($ap->id, $compareIds, true);
                    $isCargoModel = $ap->isCargoOnly();
                @endphp
                <div wire:key="cat-{{ $ap->id }}" class="bg-base-100 rounded-2xl border {{ $isCompared ? 'border-amber-500 ring-1 ring-amber-500' : 'border-base-300' }} shadow-sm overflow-hidden flex flex-col">
                    <div class="aircraft-stage p-4 h-36 border-b border-base-300">
                        <img src="{{ $ap->image_url }}" alt="{{ $ap->name }}" loading="lazy" class="max-h-28 object-contain" />
                        <div class="absolute top-2.5 right-2.5 flex flex-col gap-1 items-end">
                            <span class="badge badge-xs {{ $ap->era->value === 'supersonic' ? 'badge-secondary' : ($ap->is_used_market_only ? 'badge-warning text-slate-950' : 'badge-info') }} font-bold">{{ $ap->era->labelFa() }}</span>
                            @if($ap->isP2fConvertible())
                                <span class="badge badge-xs badge-accent font-bold">قابل تبدیل P2F</span>
                            @endif
                        </div>
                        <button type="button" wire:click="toggleCompare({{ $ap->id }})"
                                class="absolute top-2 left-2 btn btn-xs min-h-[36px] {{ $isCompared ? 'btn-warning text-slate-950 font-black' : 'bg-white/95 text-slate-800 border-slate-300 hover:bg-slate-100' }}">
                            {{ $isCompared ? '✓ در مقایسه' : '+ مقایسه' }}
                        </button>
                    </div>

                    <div class="p-4 space-y-3 text-xs flex-1 flex flex-col justify-between">
                        <div class="space-y-2.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-black text-sm text-base-content truncate">{{ $ap->name }}</div>
                                    <div class="text-[11px] text-base-content/70">{{ $ap->manufacturer }} • {{ $ap->category->labelFa() }}</div>
                                </div>
                                <div class="text-end shrink-0">
                                    <div class="font-black text-sm text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($buyPrice) }}</bdi></div>
                                    <div class="text-[10px] text-base-content/70">{{ $ap->is_used_market_only ? 'ارزش بازار کارکرده' : 'قیمت Net Market' }}</div>
                                </div>
                            </div>

                            <!-- Real-World Physical Specs Grid (ZERO belly cargo on passenger/private models!) -->
                            <div class="grid grid-cols-3 gap-1.5 text-center bg-base-200/70 rounded-xl p-2 border border-base-300/60">
                                <div><div class="text-[9.5px] text-base-content/70">بُرد</div><div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ number_format($ap->range_km) }} km</bdi></div></div>
                                <div><div class="text-[9.5px] text-base-content/70">V-Rot / Mach</div><div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $ap->v_rotate_kts }}kt • M{{ number_format((float) $ap->cruise_mach, 2) }}</bdi></div></div>
                                <div><div class="text-[9.5px] text-base-content/70">مصرف سوخت</div><div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $ap->fuel_burn_kg_per_km }} kg/km</bdi></div></div>
                                @if($isCargoModel)
                                    <div><div class="text-[9.5px] text-base-content/70">ظرفیت باری</div><div class="font-black text-orange-700 dark:text-orange-400 tabular-nums-ltr"><bdi dir="ltr">{{ number_format($ap->effectiveCargoKg()) }} kg</bdi></div></div>
                                @else
                                    <div><div class="text-[9.5px] text-base-content/70">صندلی (سقف)</div><div class="font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr">{{ $ap->base_seats }} ({{ $ap->max_exit_seats }})</bdi></div></div>
                                @endif
                                <div><div class="text-[9.5px] text-base-content/70">باند T/O & LND</div><div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ number_format($ap->takeoff_runway_m) }}/{{ number_format($ap->landing_runway_m) }}m</bdi></div></div>
                                <div><div class="text-[9.5px] text-base-content/70">کرو و هزینه</div><div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $ap->crew_pilots }}+{{ $ap->crew_cabin }} • ${{ number_format($ap->crew_cost_per_hour) }}/h</bdi></div></div>
                            </div>

                            <div class="flex items-center justify-between text-[10px] text-base-content/75 px-1 tabular-nums-ltr">
                                <span>Max Payload: <strong><bdi dir="ltr">{{ number_format($ap->max_payload_kg) }} kg</bdi></strong></span>
                                <span>Max Fuel: <strong><bdi dir="ltr">{{ number_format($ap->max_fuel_kg) }} kg</bdi></strong></span>
                            </div>

                            <!-- Real LRF Dry & Wet Lease Calculator -->
                            @if(! $ap->is_used_market_only)
                                <div class="rounded-xl bg-base-200/50 border border-base-300/70 p-2 space-y-1 text-[10.5px]">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-bold text-base-content/80">Dry Lease (<bdi dir="ltr" class="tabular-nums-ltr">0.85%/mo</bdi>):</span>
                                        <span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($dryTerms['monthly_rate']) }}/mo • ${{ number_format($dryTerms['hourly_rate']) }}/h</bdi></span>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-bold text-sky-700 dark:text-cyan-400">Wet/ACMI (<bdi dir="ltr" class="tabular-nums-ltr">1.35%/mo</bdi>):</span>
                                        <span class="tabular-nums-ltr font-bold text-sky-700 dark:text-cyan-400"><bdi dir="ltr">${{ number_format($wetTerms['monthly_rate']) }}/mo • ${{ number_format($wetTerms['hourly_rate']) }}/h</bdi></span>
                                    </div>
                                    <div class="text-[9.5px] text-base-content/70">ودیعه ۲ ماهه قابل بازگشت • Wet Lease شامل پوشش کرو، بیمه و تعمیرات</div>
                                </div>
                            @endif
                        </div>

                        <div class="space-y-1.5 pt-2.5 border-t border-base-300">
                            <button type="button" wire:click="buyFromCatalog({{ $ap->id }})" wire:loading.attr="disabled" wire:target="buyFromCatalog({{ $ap->id }})"
                                    class="btn btn-warning btn-sm btn-block text-slate-950 font-black min-h-[40px]">
                                <span wire:loading.remove wire:target="buyFromCatalog({{ $ap->id }})">خرید نقدی (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($buyPrice) }}</bdi>)</span>
                                <span wire:loading wire:target="buyFromCatalog({{ $ap->id }})" class="loading loading-spinner loading-xs"></span>
                            </button>
                            @if(! $ap->is_used_market_only)
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button type="button" wire:click="leaseFromMarket({{ $ap->id }}, 'dry')" wire:loading.attr="disabled"
                                            class="btn btn-outline btn-xs min-h-[38px] text-[10.5px]">
                                        اجاره Dry (ودیعه <bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($dryTerms['deposit_amount']) }}</bdi>)
                                    </button>
                                    <button type="button" wire:click="leaseFromMarket({{ $ap->id }}, 'wet')" wire:loading.attr="disabled"
                                            class="btn btn-outline btn-info btn-xs min-h-[38px] text-[10.5px]">
                                        اجاره Wet (ودیعه <bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($wetTerms['deposit_amount']) }}</bdi>)
                                    </button>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-span-full bg-base-100 rounded-2xl border border-base-300 p-10 text-center space-y-3">
                    <p class="text-sm font-bold text-base-content/75">هیچ هواپیمایی مطابق فیلترهای انتخابی شما پیدا نشد.</p>
                    <button type="button" wire:click="resetFilters" class="btn btn-sm btn-warning text-slate-950 font-black">پاک کردن فیلترها</button>
                </div>
            @endforelse
        </div>

        <div class="pt-2">{{ $catalogAirplanes->links('vendor.livewire.tailwind-fa') }}</div>
    @endif

    <!-- TAB 4: LEASES MARKET -->
    @if($tab === 'leases')
        <div class="grid lg:grid-cols-2 gap-5">
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 space-y-3">
                <h2 class="font-black text-sm text-base-content">هواپیماهای آگهی‌شده برای اجاره توسط بازیکنان (LRF واقعی)</h2>
                @forelse($openLeases as $lease)
                    <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="aircraft-stage h-10 w-16 rounded p-0.5 shrink-0">
                                <img src="{{ $lease->airlineAirplane->airplane->image_url }}" class="h-9 object-contain" alt="{{ $lease->airlineAirplane->airplane->name }}" />
                            </div>
                            <div class="min-w-0">
                                <div class="font-black text-base-content truncate">{{ $lease->airlineAirplane->airplane->name }} ({{ $lease->airlineAirplane->callsign }})</div>
                                <div class="text-base-content/70 flex items-center gap-1.5 flex-wrap">
                                    <span>موجر: {{ $lease->lessorAirline?->name }}</span>
                                    <span class="badge badge-xs {{ $lease->lease_type->value === 'wet' ? 'badge-info' : 'badge-ghost' }} font-bold">{{ $lease->lease_type->labelFa() }}</span>
                                </div>
                                @if($lease->lease_type->value === 'wet')
                                    <div class="text-[10px] text-sky-700 dark:text-cyan-400 font-bold">شامل پوشش کرو، بیمه بدنه و تعمیرات دوره‌ای توسط موجر</div>
                                @endif
                                <div class="text-amber-700 dark:text-amber-400 font-bold tabular-nums-ltr">${{ number_format($lease->hourly_rate) }}/h • ودیعه ۲ ماهه (قابل بازگشت) ${{ number_format($lease->deposit_amount) }} • {{ $lease->duration_game_days }} روز</div>
                            </div>
                        </div>
                        @if($lease->lessor_airline_id !== $airline->id)
                            <button type="button" wire:click="acceptLease({{ $lease->id }})" wire:loading.attr="disabled"
                                    class="btn btn-warning btn-sm text-slate-950 font-black min-h-[40px] shrink-0">اجاره کن</button>
                        @endif
                    </div>
                @empty
                    <div class="text-xs text-base-content/70 py-6 text-center bg-base-200/40 rounded-xl">
                        آگهی اجاره بازیکنان در حال حاضر خالی است. از تب «فروشگاه نو» می‌توانید مستقیم اجاره Dry یا Wet بگیرید.
                    </div>
                @endforelse
            </div>

            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 space-y-3">
                <h2 class="font-black text-sm text-base-content">قراردادهای اجاره فعال من</h2>
                @forelse($myActiveLeases as $al)
                    <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 text-xs flex items-center justify-between gap-3">
                        <div class="min-w-0 space-y-0.5">
                            <div class="font-black text-base-content truncate">{{ $al->airlineAirplane->airplane->name }} ({{ $al->airlineAirplane->callsign }})</div>
                            <div class="text-base-content/70">
                                نقش: <strong>{{ $al->lessor_airline_id === $airline->id ? 'موجر (درآمد)' : 'مستأجر (پرداخت)' }}</strong>
                                • {{ $al->lease_type->labelFa() }}
                            </div>
                            <div class="text-[10px] text-base-content/70">ودیعه قابل بازگشت: <strong class="tabular-nums-ltr">${{ number_format($al->deposit_amount) }}</strong>{{ $al->lease_type->value === 'wet' ? ' • تعهد کرو/تعمیرات با موجر' : '' }}</div>
                        </div>
                        <div class="text-end tabular-nums-ltr font-black text-amber-700 dark:text-amber-400 shrink-0">${{ number_format($al->hourly_rate) }}/h</div>
                    </div>
                @empty
                    <div class="text-xs text-base-content/70 py-6 text-center bg-base-200/40 rounded-xl">قرارداد اجاره فعالی ندارید.</div>
                @endforelse
            </div>
        </div>
    @endif

    <!-- Accessible Sell / Offer Lease / Ferry Modal -->
    @if($actionAircraftId)
        <div class="fixed inset-0 z-[75] flex items-center justify-center bg-slate-950/75 backdrop-blur-xs p-4"
             role="dialog" aria-modal="true" aria-labelledby="fleet-modal-title"
             x-data
             x-init="$nextTick(() => $refs.fleetModalCard?.focus())"
             x-on:keydown.escape.window="$wire.closeActionModal()"
             wire:click.self="closeActionModal">
            <div x-ref="fleetModalCard" tabindex="-1" class="bg-base-100 text-base-content border border-base-300 rounded-2xl w-full max-w-md max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6 space-y-4 shadow-2xl focus:outline-none">
                <div class="flex items-center justify-between gap-2">
                    <h3 id="fleet-modal-title" class="font-black text-base text-base-content">
                        {{ $actionMode === 'ferry' ? 'اعزام پرواز انتقال خالی (Ferry Flight)' : ($actionMode === 'sell' ? 'آگهی فروش در بازار دست‌دوم' : 'آگهی اجاره LRF هواپیما به رقبا') }}
                    </h3>
                    <button type="button" wire:click="closeActionModal" aria-label="بستن"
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

                @if($actionMode === 'ferry' && $ferryAircraft)
                    <form wire:submit="submitFerryFlight" novalidate class="space-y-3 text-xs">
                        <div class="p-3 rounded-xl bg-base-200/80 border border-base-300 space-y-1">
                            <div class="font-black text-sm text-base-content">{{ $ferryAircraft->callsign }} — {{ $ferryAircraft->airplane->name }}</div>
                            <div class="text-base-content/75">
                                مبدأ فعلی: <strong class="text-amber-700 dark:text-amber-400">{{ $ferryAircraft->currentDiversionAirport?->city_fa ?? $ferryAircraft->currentAirport?->airport?->city_fa }} ({{ $ferryAircraft->currentDiversionAirport?->iata_code ?? $ferryAircraft->currentAirport?->airport?->iata_code }})</strong>
                                • بُرد: <strong class="tabular-nums-ltr">{{ number_format($ferryAircraft->airplane->range_km) }} km</strong>
                            </div>
                        </div>

                        <div>
                            <label for="ferry_dest_airport" class="form-label">انتخاب فرودگاه مقصد مجاز</label>
                            <select wire:model.live="ferryDestAirportId" id="ferry_dest_airport" class="select select-bordered w-full bg-base-100 min-h-[44px]" required>
                                <option value="">-- انتخاب فرودگاه مقصد --</option>
                                @foreach($ferryDestinations as $destMa)
                                    <option value="{{ $destMa->id }}">
                                        {{ $destMa->airport->iata_code }} — {{ $destMa->airport->city_fa }} ({{ $destMa->airport->country_fa }}) • باند {{ number_format($destMa->runwayLengthM()) }}m
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('ferryDestAirportId')" />
                        </div>

                        @if($ferryPreview)
                            <div class="p-3 rounded-xl bg-base-200/70 border border-base-300 space-y-1.5">
                                <div class="flex justify-between">
                                    <span>مسافت واقعی پرواز</span>
                                    <strong class="tabular-nums-ltr">{{ number_format($ferryPreview['actual_distance_km']) }} km ({{ $ferryPreview['duration_game_minutes'] }} دقیقه)</strong>
                                </div>
                                <div class="flex justify-between">
                                    <span>هزینه سوخت انتقال (بدون مسافر)</span>
                                    <strong class="text-red-700 dark:text-rose-400 tabular-nums-ltr">-${{ number_format($ferryPreview['total_fuel_cost']) }}</strong>
                                </div>
                            </div>
                            @if(! $ferryPreview['within_range'])
                                <div class="p-2.5 rounded-xl bg-error/15 border border-error/40 text-red-800 dark:text-rose-200 font-bold">
                                    بُرد هواپیما ({{ number_format($ferryPreview['range_km']) }} km) برای این مسیر کافی نیست!
                                </div>
                            @endif
                        @endif

                        <button type="submit" wire:loading.attr="disabled" wire:target="submitFerryFlight"
                                @if($ferryPreview && ! $ferryPreview['within_range']) disabled @endif
                                class="btn btn-secondary w-full font-black min-h-[44px]">
                            <span wire:loading.remove wire:target="submitFerryFlight">اعزام پرواز انتقال خالی روی رادار</span>
                            <span wire:loading wire:target="submitFerryFlight" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </form>
                @elseif($actionMode === 'sell')
                    <form wire:submit="submitListForSale" novalidate class="space-y-3 text-xs">
                        <div>
                            <label for="asking_price" class="form-label">قیمت پیشنهادی فروش (۵۵٪ تا ۱۳۵٪ ارزش روز — ضدتقلب)</label>
                            <input wire:model="askingPrice" id="asking_price" type="number" min="10000" class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('askingPrice')" />
                        </div>
                        <button type="submit" wire:loading.attr="disabled" wire:target="submitListForSale"
                                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
                            <span wire:loading.remove wire:target="submitListForSale">ثبت آگهی فروش</span>
                            <span wire:loading wire:target="submitListForSale" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </form>
                @else
                    <form wire:submit="submitOfferLease" novalidate class="space-y-3 text-xs">
                        <div>
                            <label for="lease_type" class="form-label">نوع اجاره (LRF واقعی)</label>
                            <select wire:model.live="leaseType" id="lease_type" class="select select-bordered w-full bg-base-100 min-h-[44px]">
                                <option value="dry">Dry Lease (0.85%/mo — فقط بدنه هواپیما)</option>
                                <option value="wet">Wet Lease / ACMI (1.35%/mo — کرو، بیمه و تعمیرات با موجر)</option>
                            </select>
                            <x-input-error :messages="$errors->get('leaseType')" />
                        </div>
                        @if($leaseModalTerms)
                            <div class="p-2.5 rounded-xl bg-base-200/80 border border-base-300 space-y-1 text-[11px]">
                                <div class="flex justify-between"><span>نرخ مرجع LRF ماهانه / ساعتی:</span><strong class="tabular-nums-ltr">${{ number_format($leaseModalTerms['monthly_rate']) }}/mo • ${{ number_format($leaseModalTerms['hourly_rate']) }}/h</strong></div>
                                <div class="flex justify-between"><span>ودیعه ۲ ماهه قابل بازگشت:</span><strong class="tabular-nums-ltr text-amber-700 dark:text-amber-400">${{ number_format($leaseModalTerms['deposit_amount']) }}</strong></div>
                            </div>
                        @endif
                        <div>
                            <label for="lease_hourly_rate" class="form-label">نرخ اجاره به ازای هر ساعت بازی ($)</label>
                            <input wire:model="leaseHourlyRate" id="lease_hourly_rate" type="number" min="50" class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('leaseHourlyRate')" />
                        </div>
                        <div>
                            <label for="lease_days" class="form-label">مدت اجاره (۱۵ تا ۱۸۰ روز بازی)</label>
                            <input wire:model="leaseDays" id="lease_days" type="number" min="15" max="180" class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('leaseDays')" />
                        </div>
                        <button type="submit" wire:loading.attr="disabled" wire:target="submitOfferLease"
                                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
                            <span wire:loading.remove wire:target="submitOfferLease">ثبت آگهی اجاره</span>
                            <span wire:loading wire:target="submitOfferLease" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>
