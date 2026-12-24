<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5" wire:poll.10s>
    <!-- Header & Strict 2-Board Dedicated Tab Switcher -->
    <div data-tour="freight-board" class="bg-base-100 rounded-2xl border {{ $boardTab === 'cargo' ? 'border-orange-500/50' : 'border-purple-500/50' }} p-4 sm:p-5 shadow-sm space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div>
                <h1 class="text-lg sm:text-xl font-black {{ $boardTab === 'cargo' ? 'text-orange-700 dark:text-orange-400' : 'text-purple-700 dark:text-purple-400' }} flex items-center gap-2">
                    <x-icon name="box" class="w-5 h-5 shrink-0" />
                    <span>{{ $boardTab === 'cargo' ? 'تابلوی چارتر باری اختصاصی (CARGO Only)' : 'تابلوی چارتر VIP اختصاصی (Private & All-VIP Only)' }}</span>
                </h1>
                <p class="text-xs text-base-content/70 mt-1 leading-relaxed">
                    @if($boardTab === 'cargo')
                        سفارش‌های <strong>بار فوری (Express)</strong> و <strong>بار فله (Bulk Cargo)</strong> — منحصراً قابل انجام با هواپیماهای باری خالص (Freighter) یا تبدیل‌شده <strong>P2F</strong> (بدون تداخل با ناوگان مسافری!).
                    @else
                        ماموریت‌های <strong>چارتر VIP اختصاصی</strong> — منحصراً قابل انجام با <strong>جت‌های خصوصی (Private Jet)</strong> یا هواپیماهای چیدمان <strong>تمام-VIP (ALL_VIP)</strong>.
                    @endif
                </p>
            </div>

            <div role="tablist" aria-label="تفکیک تابلوی چارتر" class="flex flex-wrap items-center gap-1.5 bg-base-200 p-1.5 rounded-xl border border-base-300 w-full lg:w-auto lg:shrink-0">
                <button type="button" role="tab" aria-selected="{{ $boardTab === 'cargo' ? 'true' : 'false' }}"
                        wire:click="setBoardTab('cargo')"
                        class="btn btn-sm min-h-[40px] flex-1 lg:flex-none px-2.5 sm:px-3.5 gap-1.5 {{ $boardTab === 'cargo' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost text-base-content/80' }}">
                    <x-icon name="box" class="w-4 h-4 shrink-0" />
                    <span class="truncate">چارتر باری (CARGO)</span>
                    <span class="badge badge-xs shrink-0 {{ $boardTab === 'cargo' ? 'badge-neutral' : 'badge-warning text-slate-950' }} tabular-nums-ltr font-black">{{ $cargoOrders->count() }}</span>
                </button>
                <button type="button" role="tab" aria-selected="{{ $boardTab === 'vip' ? 'true' : 'false' }}"
                        wire:click="setBoardTab('vip')"
                        class="btn btn-sm min-h-[40px] flex-1 lg:flex-none px-2.5 sm:px-3.5 gap-1.5 {{ $boardTab === 'vip' ? 'btn-secondary font-black' : 'btn-ghost text-base-content/80' }}">
                    <x-icon name="sparkles" class="w-4 h-4 shrink-0" />
                    <span class="truncate">چارتر VIP اختصاصی</span>
                    <span class="badge badge-xs shrink-0 {{ $boardTab === 'vip' ? 'badge-neutral' : 'badge-secondary' }} tabular-nums-ltr font-black">{{ $vipOrders->count() }}</span>
                </button>
            </div>
        </div>

        <!-- Eligible Fleet Indicator for Active Tab -->
        <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-300 text-xs">
            @if($boardTab === 'cargo')
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="badge badge-warning text-slate-950 font-black py-2 px-3">
                        <bdi dir="ltr" class="tabular-nums-ltr me-1">{{ $cargoIdleAircraft->count() }}</bdi> فروند هواپیمای باری/P2F آماده
                    </span>
                    @if($cargoIdleAircraft->isEmpty())
                        <span class="text-base-content/75">برای دریافت سفارش‌های باری، از <a href="{{ route('match.fleet', $match) }}" wire:navigate class="font-bold text-amber-700 dark:text-amber-400 hover:underline">آشیانه ناوگان</a> هواپیمای باری بخرید یا هواپیمای مسافری خود را به P2F تبدیل کنید.</span>
                    @endif
                </div>
            @else
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="badge badge-secondary font-black py-2 px-3">
                        <bdi dir="ltr" class="tabular-nums-ltr me-1">{{ $vipIdleAircraft->count() }}</bdi> فروند جت خصوصی / تمام-VIP آماده
                    </span>
                    @if($vipIdleAircraft->isEmpty())
                        <span class="text-base-content/75">برای دریافت چارتر VIP، از <a href="{{ route('match.fleet', $match) }}" wire:navigate class="font-bold text-purple-700 dark:text-purple-400 hover:underline">آشیانه ناوگان</a> جت شخصی بخرید یا کابین هواپیما را به تمام-VIP (ALL_VIP) تغییر دهید.</span>
                    @endif
                </div>
            @endif
            <span class="text-[11px] text-base-content/70">قانون واقع‌گرایانه بدون تله‌پورت + مجوز عملیات مبدأ و مقصد</span>
        </div>
    </div>

    @php
        $activeOrders = $boardTab === 'cargo' ? $cargoOrders : $vipOrders;
        $eligiblePool = $boardTab === 'cargo' ? $cargoIdleAircraft : $vipIdleAircraft;
    @endphp

    <!-- Dedicated Live Orders Grid (Strictly Isolated per Mode) -->
    <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-4">
        @forelse($activeOrders as $order)
            @php
                $elig = $eligibilityByOrder[$order->id] ?? ['status' => 'no_capable_aircraft', 'status_label_fa' => 'بررسی...', 'reason_fa' => null, 'ready_aircraft_ids' => [], 'ferry_aircraft_ids' => [], 'detour_distance_km' => 0];
                $status = $elig['status'];
                $isVipOrder = $order->isVipCharter();
                $cardBorder = match ($status) {
                    'ready' => 'border-emerald-500/60 ring-1 ring-emerald-500/20',
                    'needs_ferry' => 'border-secondary/50',
                    'notam_closed' => 'border-amber-500/60 bg-amber-500/5 opacity-90',
                    'sanctioned' => 'border-error/45 opacity-85',
                    default => 'border-base-300',
                };
                $badgeCls = match ($status) {
                    'ready' => 'badge-success font-black',
                    'needs_ferry' => 'badge-secondary font-bold',
                    'notam_closed' => 'badge-warning text-slate-950 font-black',
                    'sanctioned' => 'badge-error font-bold',
                    'missing_origin_permit', 'missing_dest_permit' => 'badge-warning text-slate-950 font-bold',
                    default => 'badge-ghost border border-base-300',
                };
                $ferryCandidateId = $elig['ferry_aircraft_ids'][0] ?? null;
                $ferryCandidate = $ferryCandidateId ? $eligiblePool->firstWhere('id', $ferryCandidateId) : null;
            @endphp
            <div wire:key="order-{{ $boardTab }}-{{ $order->id }}" class="bg-base-100 rounded-2xl border {{ $cardBorder }} p-4 shadow-sm flex flex-col justify-between gap-3 text-xs">
                <div class="space-y-2.5">
                    <div class="flex items-center justify-between gap-2 flex-wrap">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="badge badge-sm {{ $order->order_type->badgeClass() }} font-bold">
                                {{ $order->order_type->labelFa() }}
                            </span>
                            <span class="badge badge-sm {{ $badgeCls }}">
                                {{ $elig['status_label_fa'] }}
                            </span>
                        </div>
                        <span class="font-black text-sm text-emerald-700 dark:text-emerald-400 tabular-nums-ltr"><bdi dir="ltr">+${{ number_format($order->base_reward) }}</bdi></span>
                    </div>

                    <div class="font-black text-sm text-base-content leading-snug">{{ $order->title_fa }}</div>

                    <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/60 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="route-code-ltr font-black text-sm text-base-content">
                                <span>{{ $order->originAirport->airport->iata_code }}</span>
                                <span>→</span>
                                <span>{{ $order->destinationAirport->airport->iata_code }}</span>
                            </div>
                            <div class="text-[11px] text-base-content/70 truncate mt-0.5">
                                {{ $order->originAirport->airport->city_fa }} به {{ $order->destinationAirport->airport->city_fa }}
                            </div>
                        </div>
                        <div class="text-end shrink-0">
                            <div class="font-bold text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ number_format($order->distance_km) }} km</bdi></div>
                            @if(! $isVipOrder)
                                <div class="text-[11px] font-bold text-orange-700 dark:text-orange-400">
                                    <bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($order->weight_kg / 1000, 1) }}</bdi> تن (<bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($order->weight_kg) }} kg</bdi>)
                                </div>
                            @else
                                <div class="text-[11px] font-bold text-purple-700 dark:text-purple-400"><bdi dir="ltr" class="tabular-nums-ltr">{{ $order->vip_pax_count }}</bdi> مسافر VIP اختصاصی</div>
                            @endif
                        </div>
                    </div>

                    @if(($elig['detour_distance_km'] ?? 0) > 0)
                        <div class="px-2.5 py-1.5 rounded-lg bg-warning/15 border border-warning/40 text-[11px] text-amber-900 dark:text-amber-200 font-bold flex items-center gap-1.5">
                            <x-icon name="ban" class="w-3.5 h-3.5 shrink-0" />
                            <span>مسیر شامل <bdi dir="ltr" class="tabular-nums-ltr">+{{ number_format($elig['detour_distance_km']) }} km</bdi> دور زدن حریم هوایی بسته است.</span>
                        </div>
                    @endif

                    <div class="text-[11px] text-base-content/75 flex items-center justify-between gap-2">
                        <span>مهلت تحویل: <strong class="tabular-nums-ltr text-base-content"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($order->deadline_at)->format('H:i') }}</bdi></strong></span>
                        <span class="text-red-700 dark:text-rose-400 font-semibold">جریمه تأخیر: <bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($order->failure_penalty) }}</bdi></span>
                    </div>

                    @if($elig['reason_fa'])
                        <div class="text-[11px] leading-relaxed p-2 rounded-lg bg-base-200/70 text-base-content/80">
                            {{ $elig['reason_fa'] }}
                        </div>
                    @endif
                </div>

                <!-- Strictly Mode-Isolated Aircraft Dropdown & Action Footer -->
                <div class="pt-2.5 border-t border-base-300 space-y-2">
                    @if($status === 'ready')
                        <div class="flex flex-col sm:flex-row gap-2">
                            <label for="order_aircraft_{{ $order->id }}" class="sr-only">انتخاب هواپیما برای سفارش {{ $order->title_fa }}</label>
                            <select wire:model="selectedAircraftByOrder.{{ $order->id }}" id="order_aircraft_{{ $order->id }}"
                                    class="select select-bordered select-sm flex-1 min-w-0 w-full bg-base-100 min-h-[42px]">
                                <option value="">
                                    {{ $isVipOrder ? "انتخاب جت VIP حاضر در {$order->originAirport->airport->iata_code}..." : "انتخاب هواپیمای باری حاضر در {$order->originAirport->airport->iata_code}..." }}
                                </option>
                                @foreach($eligiblePool as $ac)
                                    @if(in_array($ac->id, $elig['ready_aircraft_ids'], true))
                                        <option value="{{ $ac->id }}">
                                            @if($isVipOrder)
                                                ✓ [{{ $ac->currentAirport?->airport?->iata_code }}] {{ $ac->callsign }} ({{ $ac->airplane->name }} | {{ $ac->vip_seats }} صندلی VIP)
                                            @else
                                                ✓ [{{ $ac->currentAirport?->airport?->iata_code }}] {{ $ac->callsign }} ({{ $ac->airplane->name }} | ظرفیت {{ number_format($ac->effectiveCargoCapacityKg()) }} kg)
                                            @endif
                                        </option>
                                    @endif
                                @endforeach
                            </select>
                            <button type="button" wire:click="dispatchOrder({{ $order->id }})" wire:loading.attr="disabled" wire:target="dispatchOrder({{ $order->id }})"
                                    class="btn {{ $isVipOrder ? 'btn-secondary' : 'btn-warning text-slate-950' }} btn-sm font-black min-h-[42px] shrink-0">
                                <span wire:loading.remove wire:target="dispatchOrder({{ $order->id }})">اعزام فوری</span>
                                <span wire:loading wire:target="dispatchOrder({{ $order->id }})" class="loading loading-spinner loading-xs"></span>
                            </button>
                        </div>
                    @elseif($status === 'needs_ferry' && $ferryCandidate)
                        <button type="button"
                                wire:click="ferryAircraftForOrder({{ $order->id }}, {{ $ferryCandidate->id }})"
                                wire:loading.attr="disabled"
                                wire:target="ferryAircraftForOrder({{ $order->id }}, {{ $ferryCandidate->id }})"
                                class="btn btn-secondary btn-sm btn-block font-black min-h-[42px]">
                            انتقال خالی {{ $ferryCandidate->callsign }} از {{ $ferryCandidate->currentAirport?->airport?->iata_code }} به {{ $order->originAirport->airport->iata_code }}
                        </button>
                    @elseif($status === 'missing_origin_permit')
                        <a href="{{ route('match.contracts', ['match' => $match, 'target' => $order->origin_match_airport_id]) }}" wire:navigate
                           class="btn btn-outline btn-warning btn-sm btn-block font-bold min-h-[40px]">
                            عقد قرارداد {{ $isVipOrder ? 'مسافری' : 'باری (CARGO)' }} با مبدأ ({{ $order->originAirport->airport->iata_code }})
                        </a>
                    @elseif($status === 'missing_dest_permit')
                        <a href="{{ route('match.contracts', ['match' => $match, 'target' => $order->destination_match_airport_id]) }}" wire:navigate
                           class="btn btn-outline btn-warning btn-sm btn-block font-bold min-h-[40px]">
                            عقد قرارداد {{ $isVipOrder ? 'مسافری' : 'باری (CARGO)' }} با مقصد ({{ $order->destinationAirport->airport->iata_code }})
                        </a>
                    @else
                        <div class="text-center text-[11px] font-bold text-base-content/70 py-1.5">
                            {{ $isVipOrder ? 'نیاز به جت شخصی / ALL_VIP واجد شرایط' : 'نیاز به هواپیمای باری / P2F واجد شرایط' }}
                        </div>
                    @endif
                </div>
            </div>
        @empty
            <div class="col-span-full text-center py-12 bg-base-100 rounded-2xl border border-base-300 text-sm text-base-content/70">
                {{ $boardTab === 'cargo' ? 'سفارش‌های جدید چارتر باری (Express / Bulk) در تیک بعدی بازی ظاهر می‌شوند.' : 'سفارش‌های جدید چارتر VIP اختصاصی در تیک بعدی بازی ظاهر می‌شوند.' }}
            </div>
        @endforelse
    </div>

    <!-- My Claimed & Completed Charter Orders -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <h2 class="font-black text-base text-base-content">سابقه سفارش‌های چارتری من (باری و VIP)</h2>

        <div class="md:hidden space-y-2.5">
            @forelse($myOrders as $mo)
                <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 text-xs space-y-2">
                    <div class="flex items-start justify-between gap-2">
                        <span class="font-black text-base-content">{{ $mo->title_fa }}</span>
                        <div class="flex items-center gap-1 shrink-0 flex-wrap justify-end">
                            <span class="badge badge-xs {{ $mo->order_type->badgeClass() }} font-bold">{{ $mo->order_type->labelFa() }}</span>
                            <span class="badge badge-xs badge-info font-bold">{{ $mo->status->labelFa() }}</span>
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-2 text-[11px]">
                        <span class="route-code-ltr font-bold">
                            <span>{{ $mo->originAirport->airport->iata_code }}</span>
                            <span>→</span>
                            <span>{{ $mo->destinationAirport->airport->iata_code }}</span>
                        </span>
                        <span class="tabular-nums-ltr text-base-content/75">
                            <bdi dir="ltr">{{ $mo->isCargo() ? number_format($mo->weight_kg) . ' kg' : $mo->vip_pax_count . ' VIP' }}</bdi>
                        </span>
                        <span class="font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr"><bdi dir="ltr">+${{ number_format($mo->base_reward) }}</bdi></span>
                    </div>
                </div>
            @empty
                <div class="text-center py-6 text-xs text-base-content/70 bg-base-200/40 rounded-xl">هنوز سفارشی از تابلو تصاحب نکرده‌اید.</div>
            @endforelse
        </div>

        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="سفارش‌های من">
            <table class="table table-xs w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>نوع تابلو</th>
                        <th>عنوان سفارش</th>
                        <th>مسیر</th>
                        <th>حجم / مسافر</th>
                        <th>پاداش</th>
                        <th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($myOrders as $mo)
                        <tr>
                            <td><span class="badge badge-xs font-bold {{ $mo->order_type->badgeClass() }}">{{ $mo->order_type->labelFa() }}</span></td>
                            <td class="font-bold text-base-content">{{ $mo->title_fa }}</td>
                            <td>
                                <span class="route-code-ltr font-bold">
                                    <span>{{ $mo->originAirport->airport->iata_code }}</span>
                                    <span>→</span>
                                    <span>{{ $mo->destinationAirport->airport->iata_code }}</span>
                                </span>
                            </td>
                            <td class="tabular-nums-ltr"><bdi dir="ltr">{{ $mo->isCargo() ? number_format($mo->weight_kg) . ' kg' : $mo->vip_pax_count . ' VIP' }}</bdi></td>
                            <td class="font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr"><bdi dir="ltr">+${{ number_format($mo->base_reward) }}</bdi></td>
                            <td><span class="badge badge-xs badge-info font-bold">{{ $mo->status->labelFa() }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center py-6 text-base-content/70">هنوز سفارشی از تابلو تصاحب نکرده‌اید.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
