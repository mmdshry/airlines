<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5" wire:poll.15s>
    <div class="grid lg:grid-cols-12 gap-5">
        <!-- Propose New Route Contract (Traffic Rights + Real Tariff Discounts, ZERO Revenue Share!) -->
        <div data-tour="contract-propose-form" class="lg:col-span-5 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
            <div>
                <h1 class="text-lg font-black text-base-content flex items-center gap-2">
                    <x-icon name="handshake" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                    <span>قرارداد حقوق پروازی دوجانبه و بی‌طرف (بدون Revenue Share)</span>
                </h1>
                <p class="text-xs text-base-content/70 mt-1 leading-relaxed">
                    مبدأ شما: <strong class="text-base-content">{{ $home?->airport?->city_fa }} (<span class="tabular-nums-ltr">{{ $home?->airport?->iata_code }}</span>)</strong>
                    • حقوق <strong>مسافری/VIP</strong> و <strong>باری (CARGO)</strong> مستقل هستند و مذاکره بر سر اسلات و تخفیف تعرفه‌های فرود/ترمینال انجام می‌شود.
                </p>
            </div>

            <form wire:submit="submitProposal" novalidate class="space-y-3 text-xs">
                <div>
                    <label for="contract_target_airport" class="form-label">فرودگاه مقصد (فاصله، مالک و اسلات‌های آزاد مسافری/باری)</label>
                    <select wire:model.live="targetAirportId" id="contract_target_airport" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]" required>
                        <option value="">-- انتخاب فرودگاه مقصد --</option>
                        @foreach($otherAirports as $ap)
                            <option value="{{ $ap->id }}">
                                {{ $ap->airport->city_fa }} ({{ $ap->airport->iata_code }}) — {{ number_format($ap->distance_from_home) }} km —
                                {{ $ap->isNeutral() ? 'بی‌طرف دولتی (تأیید فوری)' : 'مالک: ' . $ap->ownerAirline->name }}
                                — اسلات آزاد [مسافری: {{ $ap->availablePaxSlots() }} | باری: {{ $ap->availableCargoSlots() }}]
                            </option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('targetAirportId')" />
                </div>

                <!-- Strict 2-Mode Traffic Rights Selector -->
                <div class="p-3 rounded-xl bg-base-200/70 border border-base-300 space-y-2">
                    <div class="font-black text-base-content">حقوق ترافیکی قرارداد (Traffic Rights)</div>
                    <div class="grid sm:grid-cols-2 gap-2">
                        <label for="contract_pax_rights" class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer min-h-[42px] {{ $passengerRights ? 'bg-sky-500/15 border-sky-500/50' : 'bg-base-100 border-base-300' }}">
                            <input wire:model.live="passengerRights" id="contract_pax_rights" type="checkbox" class="checkbox checkbox-info checkbox-sm" />
                            <x-icon name="plane" class="w-4 h-4 text-sky-700 dark:text-cyan-400 shrink-0" />
                            <span class="font-bold">حق پرواز مسافری و VIP</span>
                        </label>
                        <label for="contract_cargo_rights" class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer min-h-[42px] {{ $cargoRights ? 'bg-orange-500/15 border-orange-500/50' : 'bg-base-100 border-base-300' }}">
                            <input wire:model.live="cargoRights" id="contract_cargo_rights" type="checkbox" class="checkbox checkbox-warning checkbox-sm" />
                            <x-icon name="box" class="w-4 h-4 text-orange-700 dark:text-orange-400 shrink-0" />
                            <span class="font-bold">حق پرواز باری (CARGO)</span>
                        </label>
                    </div>
                    <x-input-error :messages="$errors->get('passengerRights')" />
                </div>

                @if($selectedDestAirport && $selectedDestAirport->isNeutral())
                    <div class="p-2.5 rounded-xl bg-sky-500/10 border border-sky-500/35 text-[11px] text-base-content/85">
                        فرودگاه <strong>{{ $selectedDestAirport->airport->city_fa }}</strong> بی‌طرف دولتی است: قرارداد با تعرفه رسمی استاندارد (<bdi dir="ltr" class="tabular-nums-ltr">${{ config('game.neutral_airport.landing_fee_per_ton', 14) }}/t</bdi> فرود، <bdi dir="ltr" class="tabular-nums-ltr">${{ config('game.neutral_airport.pax_terminal_fee_per_pax', 28) }}</bdi> ترمینال مسافر و <bdi dir="ltr" class="tabular-nums-ltr">${{ config('game.neutral_airport.cargo_handling_fee_per_ton', 95) }}/t</bdi> هندلینگ بار) بلافاصله تأیید می‌شود.
                    </div>
                @endif

                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                    <div>
                        <label for="contract_price" class="form-label">حق‌امتیاز اولیه ($)</label>
                        <input wire:model="contractPrice" id="contract_price" type="number" min="{{ $guardrails['contract_price_min'] ?? 0 }}" max="{{ $guardrails['contract_price_max'] ?? 5000000 }}" step="25000" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('contractPrice')" />
                    </div>
                    <div>
                        <label for="contract_slots" class="form-label">اسلات تخصیصی (۱–۸)</label>
                        <input wire:model="allocatedSlots" id="contract_slots" type="number" min="1" max="8" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('allocatedSlots')" />
                    </div>
                    <div>
                        <label for="contract_duration" class="form-label">مدت (۱۵–۱۸۰ روز)</label>
                        <input wire:model="durationGameDays" id="contract_duration" type="number" min="{{ $guardrails['contract_min_game_days'] ?? 15 }}" max="{{ $guardrails['contract_max_game_days'] ?? 180 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('durationGameDays')" />
                    </div>
                    <div>
                        <label for="contract_landing_fee" class="form-label">عوارض فرود (<bdi dir="ltr" class="tabular-nums-ltr">${{ $guardrails['landing_fee_min_per_ton'] ?? 8 }}–${{ $guardrails['landing_fee_max_per_ton'] ?? 32 }}/t</bdi>)</label>
                        <input wire:model="landingFeePerTon" id="contract_landing_fee" type="number" min="{{ $guardrails['landing_fee_min_per_ton'] ?? 8 }}" max="{{ $guardrails['landing_fee_max_per_ton'] ?? 32 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('landingFeePerTon')" />
                    </div>
                    <div>
                        <label for="contract_land_disc" class="form-label">تخفیف فرود (<bdi dir="ltr" class="tabular-nums-ltr">0–50%</bdi>)</label>
                        <input wire:model="landingFeeDiscountPct" id="contract_land_disc" type="number" min="0" max="50" step="1" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('landingFeeDiscountPct')" />
                    </div>
                    <div>
                        <label for="contract_pax_disc" class="form-label">تخفیف ترمینال مسافر (%)</label>
                        <input wire:model="paxFeeDiscountPct" id="contract_pax_disc" type="number" min="0" max="50" step="1" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('paxFeeDiscountPct')" />
                    </div>
                    <div class="col-span-2 sm:col-span-3">
                        <label for="contract_cargo_disc" class="form-label">تخفیف هندلینگ پایانه بار (<bdi dir="ltr" class="tabular-nums-ltr">0–50%</bdi>)</label>
                        <input wire:model="cargoFeeDiscountPct" id="contract_cargo_disc" type="number" min="0" max="50" step="1" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <x-input-error :messages="$errors->get('cargoFeeDiscountPct')" />
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row sm:flex-wrap gap-3 pt-1">
                    <label for="contract_reciprocal" class="flex items-center gap-2 cursor-pointer text-base-content/85">
                        <input wire:model="isReciprocal" id="contract_reciprocal" type="checkbox" class="checkbox checkbox-warning checkbox-sm" />
                        <span>قرارداد دوطرفه (هر دو ایرلاین پرواز کنند)</span>
                    </label>
                    <label for="contract_exclusive" class="flex items-center gap-2 cursor-pointer text-base-content/85">
                        <input wire:model="isExclusive" id="contract_exclusive" type="checkbox" class="checkbox checkbox-secondary checkbox-sm" />
                        <span>انحصار مسیر در حالت انتخابی</span>
                    </label>
                </div>

                <div>
                    <label for="contract_notes" class="form-label">یادداشت مذاکره (اختیاری)</label>
                    <input wire:model="notes" id="contract_notes" type="text" maxlength="300"
                           placeholder="مثلاً: تخفیف ۱۵٪ فرود در ازای ۲ اسلات باری منظم"
                           class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                    <x-input-error :messages="$errors->get('notes')" />
                </div>

                <button type="submit" wire:loading.attr="disabled" wire:target="submitProposal"
                        class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
                    <span wire:loading.remove wire:target="submitProposal">ارسال پیشنهاد قرارداد</span>
                    <span wire:loading wire:target="submitProposal" class="inline-flex items-center gap-2">
                        <span class="loading loading-spinner loading-xs"></span>
                        در حال ارسال...
                    </span>
                </button>
            </form>
        </div>

        <!-- Contracts Negotiation Desk -->
        <div class="lg:col-span-7 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
            <h2 class="text-lg font-black text-base-content">میز مذاکره و قراردادهای خط هوایی ({{ $contracts->count() }})</h2>
            <div class="space-y-3 max-h-[600px] overflow-y-auto pe-1">
                @forelse($contracts as $c)
                    @php $myTurn = $c->isPendingDecisionBy($airline); @endphp
                    <div class="p-4 rounded-xl border {{ $myTurn ? 'bg-amber-500/10 border-amber-500/50' : 'bg-base-200/60 border-base-300' }} text-xs space-y-2.5">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-black text-sm text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $c->code }}</bdi></span>
                                <span class="badge badge-sm {{ $c->status->badgeClass() }}">{{ $c->status->labelFa() }}</span>
                                @if($c->passenger_rights)
                                    <span class="badge badge-xs badge-info font-bold gap-1">
                                        <x-icon name="plane" class="w-3 h-3 shrink-0" />
                                        <span>مسافری/VIP</span>
                                    </span>
                                @endif
                                @if($c->cargo_rights)
                                    <span class="badge badge-xs badge-warning text-slate-950 font-bold gap-1">
                                        <x-icon name="box" class="w-3 h-3 shrink-0" />
                                        <span>باری CARGO</span>
                                    </span>
                                @endif
                                @if($c->is_exclusive)<span class="badge badge-xs badge-secondary">انحصاری</span>@endif
                                @if($c->is_reciprocal)<span class="badge badge-xs badge-outline">دوطرفه</span>@endif
                                <span class="text-[11px] text-base-content/70">دور <bdi dir="ltr" class="tabular-nums-ltr">{{ $c->negotiation_round }}</bdi></span>
                            </div>
                            <span class="text-[11px] text-base-content/75 flex items-center gap-1.5 flex-wrap">
                                <span>{{ $c->proposerAirline->name }}</span>
                                <x-ai-badge :airline="$c->proposerAirline" compact />
                                <span>↔</span>
                                <span>{{ $c->targetAirline?->name ?? 'دولت بی‌طرف' }}</span>
                                @if($c->targetAirline)
                                    <x-ai-badge :airline="$c->targetAirline" compact />
                                @endif
                            </span>
                        </div>

                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 bg-base-100/80 rounded-lg p-2.5 border border-base-300/60">
                            <div><span class="text-base-content/70">حق‌امتیاز:</span> <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($c->contract_price) }}</bdi></strong></div>
                            <div><span class="text-base-content/70">فرود MTOW:</span> <strong class="text-base-content tabular-nums-ltr"><bdi dir="ltr">${{ $c->landing_fee_per_ton }}/t</bdi></strong></div>
                            <div><span class="text-base-content/70">اسلات / مدت:</span> <strong class="text-base-content tabular-nums-ltr"><bdi dir="ltr">{{ $c->allocated_slots ?? 2 }} • {{ $c->duration_game_days }}d</bdi></strong></div>
                            <div><span class="text-base-content/70">تخفیف‌ها:</span> <strong class="text-emerald-700 dark:text-emerald-400 tabular-nums-ltr"><bdi dir="ltr">{{ (int) $c->landing_fee_discount_pct }}%/{{ (int) $c->pax_fee_discount_pct }}%/{{ (int) $c->cargo_fee_discount_pct }}%</bdi></strong></div>
                        </div>

                        @if($c->notes)
                            <div class="text-[11px] text-base-content/80 bg-base-100/70 px-3 py-2 rounded-lg border border-base-300/60 flex items-start gap-1.5">
                                <x-icon name="chat" class="w-3.5 h-3.5 shrink-0 mt-0.5 text-amber-700 dark:text-amber-400" />
                                <span>{{ $c->notes }}</span>
                            </div>
                        @endif

                        <div class="flex items-center justify-between gap-2 pt-1 flex-wrap">
                            <div class="text-[11px] text-base-content/70">
                                @if($myTurn)
                                    <span class="text-amber-700 dark:text-amber-400 font-black">نوبت تصمیم شماست!</span>
                                @elseif(in_array($c->status->value, ['pending', 'countered'], true))
                                    در انتظار پاسخ طرف مقابل...
                                @endif
                            </div>

                            <div class="flex flex-wrap gap-1.5">
                                @if($myTurn)
                                    <button type="button" wire:click="acceptContract({{ $c->id }})" wire:loading.attr="disabled"
                                            class="btn btn-xs btn-success font-bold min-h-[38px] gap-1">
                                        <x-icon name="check" class="w-3.5 h-3.5 shrink-0" />
                                        <span>قبول و امضا</span>
                                    </button>
                                    <button type="button" wire:click="openCounter({{ $c->id }})"
                                            class="btn btn-xs btn-info font-bold min-h-[38px] gap-1">
                                        <x-icon name="scale" class="w-3.5 h-3.5 shrink-0" />
                                        <span>پیشنهاد متقابل</span>
                                    </button>
                                    <button type="button" wire:click="rejectContract({{ $c->id }})" wire:loading.attr="disabled"
                                            class="btn btn-xs btn-error btn-outline min-h-[38px] gap-1">
                                        <x-icon name="close" class="w-3.5 h-3.5 shrink-0" />
                                        <span>رد</span>
                                    </button>
                                @elseif($c->status->value === 'active')
                                    <a href="{{ route('match.operations', $match) }}" wire:navigate class="btn btn-xs btn-warning text-slate-950 font-black min-h-[38px]">ثبت خط پروازی</a>
                                    <button type="button" wire:click="breach({{ $c->id }})"
                                            wire:confirm="لغو یک‌طرفه جریمه مالی (حداقل ${{ number_format($breachPenaltyMin) }}) و افت ۱۵ امتیازی دیپلماسی دارد. مطمئن هستید؟"
                                            class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400 min-h-[38px]">لغو یک‌طرفه</button>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="text-center text-xs text-base-content/70 py-10 bg-base-200/40 rounded-xl">
                        هنوز هیچ قراردادی ندارید. از فرم سمت راست اولین حقوق پروازی مسافری یا باری خود را ثبت کنید!
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Diplomacy Row: Alliances (Codeshare) + Sanctions -->
    <div class="grid lg:grid-cols-2 gap-5">
        <!-- Alliances & Codeshare -->
        <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4 text-xs">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <h2 class="text-base font-black text-sky-700 dark:text-cyan-400 flex items-center gap-2">
                    <x-icon name="globe" class="w-5 h-5" />
                    <span>اتحادها و کدشیر ترانزیت (Alliance)</span>
                </h2>
                <span class="badge badge-info badge-xs font-bold">تخفیف عوارض + ترانزیت مشترک</span>
            </div>

            @if($pendingInvites->isNotEmpty())
                <div class="space-y-2">
                    @foreach($pendingInvites as $inv)
                        <div class="p-3 rounded-xl bg-sky-500/10 border border-sky-500/35 flex flex-wrap items-center justify-between gap-2">
                            <span>دعوت به اتحاد <strong>[{{ $inv->alliance->tag }}] {{ $inv->alliance->name }}</strong> (تخفیف {{ $inv->alliance->codeshare_discount_pct }}%)</span>
                            <button type="button" wire:click="acceptInvite({{ $inv->alliance_id }})" wire:loading.attr="disabled"
                                    class="btn btn-xs btn-info font-black min-h-[36px]">عضویت</button>
                        </div>
                    @endforeach
                </div>
            @endif

            @if($myAlliance)
                <div class="p-4 rounded-xl bg-base-200/70 border border-sky-500/35 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <div class="font-black text-sm text-base-content">[{{ $myAlliance->tag }}] {{ $myAlliance->name }}</div>
                            <div class="text-[11px] text-base-content/70">تخفیف کدشیر فرودگاهی: {{ $myAlliance->codeshare_discount_pct }}%</div>
                        </div>
                        <button type="button" wire:click="leaveAlliance"
                                wire:confirm="از خروج از اتحاد مطمئن هستید؟ مزایای کدشیر و تخفیف فرودگاهی لغو می‌شود."
                                class="btn btn-xs btn-ghost text-red-700 dark:text-rose-400 min-h-[36px]">خروج از اتحاد</button>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @foreach($myAlliance->members as $m)
                            <span class="badge {{ $m->status === 'active' ? 'badge-info' : 'badge-ghost' }}">{{ $m->airline->name }} ({{ $m->status === 'active' ? 'عضو' : 'دعوت‌شده' }})</span>
                        @endforeach
                    </div>

                    @if($myAlliance->leader_airline_id === $airline->id)
                        <form wire:submit="inviteAirline" novalidate class="space-y-1.5 pt-2 border-t border-base-300">
                            <div class="flex flex-col sm:flex-row gap-2">
                                <label for="invite_airline_select" class="sr-only">انتخاب رقیب برای دعوت</label>
                                <select wire:model="inviteAirlineId" id="invite_airline_select" class="select select-bordered select-sm flex-1 min-w-0 bg-base-100 min-h-[40px]">
                                    <option value="">انتخاب رقیب برای دعوت به اتحاد...</option>
                                    @foreach($rivals->whereNull('alliance_id') as $rv)
                                        <option value="{{ $rv->id }}">{{ $rv->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" wire:loading.attr="disabled" wire:target="inviteAirline"
                                        class="btn btn-sm btn-info font-black min-h-[40px] shrink-0">ارسال دعوت</button>
                            </div>
                            <x-input-error :messages="$errors->get('inviteAirlineId')" />
                        </form>
                    @endif
                </div>
            @else
                <form wire:submit="createAlliance" novalidate class="space-y-2">
                    <div class="grid sm:grid-cols-3 gap-2">
                        <div>
                            <label for="alliance_name" class="sr-only">نام اتحاد</label>
                            <input wire:model="allianceName" id="alliance_name" type="text" placeholder="نام اتحاد" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                            <x-input-error :messages="$errors->get('allianceName')" />
                        </div>
                        <div>
                            <label for="alliance_tag" class="sr-only">تگ اتحاد</label>
                            <input wire:model="allianceTag" id="alliance_tag" type="text" placeholder="تگ (مثلاً STAR)" maxlength="6" class="input input-bordered input-sm w-full bg-base-100 uppercase min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('allianceTag')" />
                        </div>
                        <button type="submit" wire:loading.attr="disabled" wire:target="createAlliance"
                                class="btn btn-info btn-sm font-black min-h-[42px]">
                            <span wire:loading.remove wire:target="createAlliance">تأسیس اتحاد (<span class="tabular-nums-ltr">${{ number_format($allianceCreationCost) }}</span>)</span>
                            <span wire:loading wire:target="createAlliance" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </div>
                </form>
            @endif
        </div>

        <!-- Airspace Sanctions -->
        <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4 text-xs">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <h2 class="text-base font-black text-red-700 dark:text-rose-400 flex items-center gap-2">
                    <x-icon name="ban" class="w-5 h-5" />
                    <span>تحریم حریم هوایی و فرودگاهی (پویا)</span>
                </h2>
                <span class="text-[11px] text-base-content/70">هزینه پویا بر اساس Net Worth، قراردادها، هاب و اتحاد</span>
            </div>

            <form wire:submit="imposeSanction"
                  wire:confirm="اعمال تحریم تمام قراردادهای فعال بین شما و این رقیب را معلق و هزینه پویا را کسر می‌کند. ادامه می‌دهید؟"
                  novalidate class="space-y-3">
                <div class="grid sm:grid-cols-3 gap-2">
                    <div>
                        <label for="sanction_airline" class="sr-only">ایرلاین هدف تحریم</label>
                        <select wire:model.live="sanctionAirlineId" id="sanction_airline" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                            <option value="">انتخاب رقیب جهت تحریم...</option>
                            @foreach($rivals as $rv)
                                <option value="{{ $rv->id }}">{{ $rv->name }}{{ $rv->is_ai ? ' [' . $rv->aiBadgeLabel() . ']' : '' }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('sanctionAirlineId')" />
                    </div>
                    <div>
                        <label for="sanction_reason" class="sr-only">دلیل تحریم</label>
                        <input wire:model="sanctionReason" id="sanction_reason" type="text" placeholder="دلیل تحریم (اختیاری)..." class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                    </div>
                    <button type="submit" wire:loading.attr="disabled" wire:target="imposeSanction"
                            @disabled($sanctionQuote && ! $sanctionQuote['can_impose'])
                            class="btn btn-error btn-sm font-black min-h-[42px]">
                        <span wire:loading.remove wire:target="imposeSanction">
                            @if($sanctionQuote && $sanctionQuote['can_impose'])
                                اعمال تحریم (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($sanctionQuote['total_cost']) }}</bdi>)
                            @else
                                اعمال تحریم (۶ ساعت)
                            @endif
                        </span>
                        <span wire:loading wire:target="imposeSanction" class="loading loading-spinner loading-xs"></span>
                    </button>
                </div>

                @if($sanctionQuote)
                    @if(! $sanctionQuote['can_impose'])
                        <div role="alert" class="p-3 rounded-xl bg-error/10 border border-error/35 text-red-700 dark:text-rose-400 font-bold">{{ $sanctionQuote['block_reason'] }}</div>
                    @else
                        <div class="p-3 rounded-xl bg-base-200/80 border border-base-300 space-y-1 text-[11px]">
                            <div class="flex items-center justify-between font-black">
                                <span>مجموع هزینه پویا (و افت <bdi dir="ltr" class="tabular-nums-ltr">-{{ $sanctionQuote['diplomatic_hit'] }}</bdi> امتیاز دیپلماسی):</span>
                                <span class="text-red-700 dark:text-rose-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($sanctionQuote['total_cost']) }}</bdi></span>
                            </div>
                        </div>
                    @endif
                @endif
            </form>

            <div class="space-y-2">
                @forelse($activeSanctions as $s)
                    @php
                        $isMine = $s->imposer_airline_id === $airline->id;
                        $lq = $liftQuotes[$s->id] ?? null;
                    @endphp
                    <div class="p-3 rounded-xl bg-error/10 border border-error/30 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                        <div class="space-y-0.5 min-w-0">
                            <div class="text-base-content">
                                <strong>{{ $s->imposer->name }}</strong> ← تحریم علیه <strong>{{ $s->target->name }}</strong>
                            </div>
                            <div class="text-[10px] text-base-content/75 flex flex-wrap items-center gap-2">
                                <span class="text-red-700 dark:text-rose-400 font-bold tabular-nums-ltr">تا <bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($s->ends_at)->format('H:i') }}</bdi></span>
                                @if($s->reason)<span class="truncate">• {{ $s->reason }}</span>@endif
                            </div>
                        </div>
                        @if($isMine && $lq && $lq['can_lift'])
                            <button type="button" wire:click="liftSanction({{ $s->id }})"
                                    wire:confirm="لغو زودهنگام تحریم با هزینه ${{ number_format($lq['total_cost']) }}؟"
                                    class="btn btn-xs btn-outline btn-warning min-h-[38px] shrink-0 font-bold">
                                لغو تحریم (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($lq['total_cost']) }}</bdi>)
                            </button>
                        @endif
                    </div>
                @empty
                    <div class="text-base-content/70 text-center py-3 bg-base-200/40 rounded-xl">هیچ تحریم فعالی وجود ندارد.</div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Accessible Counter-Offer Modal (Strict Traffic Rights + Real Tariff Discounts, ZERO Revenue Share!) -->
    @if($counterContractId)
        <div class="fixed inset-0 z-[75] flex items-center justify-center bg-slate-950/75 backdrop-blur-xs p-4"
             role="dialog" aria-modal="true" aria-labelledby="counter-modal-title"
             x-data
             x-init="$nextTick(() => $refs.counterModalCard?.focus())"
             x-on:keydown.escape.window="$wire.closeCounter()"
             wire:click.self="closeCounter">
            <div x-ref="counterModalCard" tabindex="-1" class="bg-base-100 text-base-content border border-info/50 rounded-2xl w-full max-w-lg max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6 space-y-4 shadow-2xl text-xs focus:outline-none">
                <div class="flex items-center justify-between gap-2">
                    <h3 id="counter-modal-title" class="font-black text-base text-sky-700 dark:text-cyan-400 flex items-center gap-1.5">
                        <x-icon name="scale" class="w-4 h-4 shrink-0" />
                        <span>ارسال پیشنهاد متقابل (Counter-Offer)</span>
                    </h3>
                    <button type="button" wire:click="closeCounter" aria-label="بستن"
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

                <form wire:submit="submitCounter" novalidate class="space-y-3">
                    <div class="grid grid-cols-2 gap-2">
                        <label for="counter_pax_rights" class="flex items-center gap-2 p-2.5 rounded-lg border border-base-300 cursor-pointer min-h-[42px]">
                            <input wire:model="counterPassengerRights" id="counter_pax_rights" type="checkbox" class="checkbox checkbox-info checkbox-sm" />
                            <x-icon name="plane" class="w-4 h-4 text-sky-700 dark:text-cyan-400 shrink-0" />
                            <span class="font-bold">حق مسافری / VIP</span>
                        </label>
                        <label for="counter_cargo_rights" class="flex items-center gap-2 p-2.5 rounded-lg border border-base-300 cursor-pointer min-h-[42px]">
                            <input wire:model="counterCargoRights" id="counter_cargo_rights" type="checkbox" class="checkbox checkbox-warning checkbox-sm" />
                            <x-icon name="box" class="w-4 h-4 text-orange-700 dark:text-orange-400 shrink-0" />
                            <span class="font-bold">حق باری CARGO</span>
                        </label>
                    </div>

                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                        <div>
                            <label for="counter_price" class="form-label">حق‌امتیاز جدید ($)</label>
                            <input wire:model="counterPrice" id="counter_price" type="number" min="0" max="{{ $guardrails['contract_price_max'] ?? 5000000 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('counterPrice')" />
                        </div>
                        <div>
                            <label for="counter_slots" class="form-label">اسلات (۱–۸)</label>
                            <input wire:model="counterAllocatedSlots" id="counter_slots" type="number" min="1" max="8" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('counterAllocatedSlots')" />
                        </div>
                        <div>
                            <label for="counter_duration" class="form-label">مدت (روز بازی)</label>
                            <input wire:model="counterDurationDays" id="counter_duration" type="number" min="15" max="180" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('counterDurationDays')" />
                        </div>
                        <div>
                            <label for="counter_landing" class="form-label">عوارض فرود ($/t)</label>
                            <input wire:model="counterLandingFee" id="counter_landing" type="number" min="{{ $guardrails['landing_fee_min_per_ton'] ?? 8 }}" max="{{ $guardrails['landing_fee_max_per_ton'] ?? 32 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                            <x-input-error :messages="$errors->get('counterLandingFee')" />
                        </div>
                        <div>
                            <label for="counter_land_disc" class="form-label">تخفیف فرود (%)</label>
                            <input wire:model="counterLandingFeeDiscountPct" id="counter_land_disc" type="number" min="0" max="50" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        </div>
                        <div>
                            <label for="counter_pax_disc" class="form-label">تخفیف مسافر (%)</label>
                            <input wire:model="counterPaxFeeDiscountPct" id="counter_pax_disc" type="number" min="0" max="50" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        </div>
                        <div class="col-span-2 sm:col-span-3">
                            <label for="counter_cargo_disc" class="form-label">تخفیف هندلینگ بار (%)</label>
                            <input wire:model="counterCargoFeeDiscountPct" id="counter_cargo_disc" type="number" min="0" max="50" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-4">
                        <label for="counter_reciprocal" class="flex items-center gap-2 cursor-pointer">
                            <input wire:model="counterReciprocal" id="counter_reciprocal" type="checkbox" class="checkbox checkbox-warning checkbox-sm" />
                            <span>دوطرفه</span>
                        </label>
                        <label for="counter_exclusive" class="flex items-center gap-2 cursor-pointer">
                            <input wire:model="counterExclusive" id="counter_exclusive" type="checkbox" class="checkbox checkbox-secondary checkbox-sm" />
                            <span>انحصاری</span>
                        </label>
                    </div>
                    <div>
                        <label for="counter_notes" class="form-label">توضیح پیشنهاد متقابل</label>
                        <input wire:model="counterNotes" id="counter_notes" type="text" placeholder="توضیح پیشنهاد متقابل..." class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                    </div>
                    <button type="submit" wire:loading.attr="disabled" wire:target="submitCounter"
                            class="btn btn-info w-full font-black min-h-[44px]">
                        <span wire:loading.remove wire:target="submitCounter">ارسال پیشنهاد متقابل</span>
                        <span wire:loading wire:target="submitCounter" class="loading loading-spinner loading-xs"></span>
                    </button>
                </form>
            </div>
        </div>
    @endif
</div>
