<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5">
    <!-- Airport Header + Physical Runway Specs + Live METAR -->
    <div class="bg-base-100 rounded-2xl border border-sky-500/40 p-4 sm:p-5 shadow-sm space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="space-y-1">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="badge badge-warning text-slate-950 font-black tabular-nums-ltr">{{ $home->airport->iata_code }}</span>
                    <span class="badge badge-ghost border border-base-300 font-bold tabular-nums-ltr">{{ $home->airport->icao_code }}</span>
                    <h1 class="text-lg sm:text-xl font-black text-base-content">{{ $home->airport->name_fa }} ({{ $home->airport->country_fa }})</h1>
                </div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-base-content/75">
                    <span>طول فیزیکی باند: <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">{{ number_format($home->runwayLengthM()) }}</bdi> متر</strong></span>
                    <span>• باند فعال: <strong class="tabular-nums-ltr"><bdi dir="ltr">RWY {{ $home->active_runway_id ?: ($metar['active_runway_id'] ?? '—') }}</bdi></strong></span>
                    <span>• سیستم ناوبری: <strong class="text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr">ILS {{ str_replace('_', ' ', $home->ilsCategory()) }}</bdi></strong> (حداقل دید <bdi dir="ltr" class="tabular-nums-ltr">{{ number_format($home->minVisibilityMeters()) }}m</bdi>)</span>
                    <span>• ارتفاع از دریا: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format((int) $home->airport->elevation_ft) }} ft</bdi></strong></span>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs shrink-0">
                <div class="text-center bg-base-200 px-3 py-2 rounded-xl border border-base-300/60">
                    <div class="text-[10.5px] text-base-content/70">موجودی نقد</div>
                    <div class="font-black text-sm tabular-nums-ltr {{ $cashBalance < 0 ? 'text-red-700 dark:text-rose-400' : 'text-amber-700 dark:text-amber-400' }}"><bdi dir="ltr">{{ $cashBalance < 0 ? '-$' . number_format(abs($cashBalance)) : '$' . number_format($cashBalance) }}</bdi></div>
                </div>
                <div class="text-center bg-base-200 px-3 py-2 rounded-xl border border-base-300/60">
                    <div class="text-[10.5px] text-base-content/70">اسلات مسافری</div>
                    <div class="font-black text-sm text-sky-700 dark:text-cyan-400 tabular-nums-ltr"><bdi dir="ltr">{{ $home->used_pax_slots }} / {{ $home->pax_slots }}</bdi></div>
                </div>
                <div class="text-center bg-base-200 px-3 py-2 rounded-xl border border-base-300/60">
                    <div class="text-[10.5px] text-base-content/70">اسلات باری</div>
                    <div class="font-black text-sm text-orange-700 dark:text-orange-400 tabular-nums-ltr"><bdi dir="ltr">{{ $home->used_cargo_slots }} / {{ $home->cargo_slots }}</bdi></div>
                </div>
                <div class="text-center bg-base-200 px-3 py-2 rounded-xl border border-base-300/60">
                    <div class="text-[10.5px] text-base-content/70">درآمد فرودگاهی</div>
                    <div class="font-black text-sm text-emerald-700 dark:text-emerald-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($totalHubRevenue) }}</bdi></div>
                </div>
            </div>
        </div>

        <!-- Live Airport METAR Telemetry Strip (Harmonized for Light & Dark Themes) -->
        @if(! empty($metar))
            <div class="rounded-xl bg-slate-100/95 text-slate-800 border border-slate-300 dark:bg-slate-900/95 dark:text-slate-100 dark:border-slate-700 p-3 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 text-xs">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="badge badge-sm font-black {{ ! empty($metar['is_storm']) ? 'badge-error animate-pulse' : (($metar['surface'] ?? 'DRY') === 'DRY' ? 'badge-success' : 'badge-warning text-slate-950') }}">
                        <bdi dir="ltr">METAR • {{ $metar['phenomenon'] ?? 'CAVOK' }}</bdi>
                    </span>
                    <span>باد: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ str_pad((string) ($metar['wind_dir_deg'] ?? 0), 3, '0', STR_PAD_LEFT) }}° / {{ $metar['wind_kts'] ?? 0 }}kt{{ ! empty($metar['gust_kts']) ? ' G' . $metar['gust_kts'] . 'kt' : '' }}</bdi></strong></span>
                    <span>• سطح باند: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ $metar['surface'] ?? 'DRY' }}</bdi></strong></span>
                    <span>• دید: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ number_format((int) ($metar['visibility_m'] ?? 10000)) }}m</bdi></strong></span>
                    <span>• فشار: <strong class="tabular-nums-ltr"><bdi dir="ltr">QNH {{ $metar['qnh_hpa'] ?? 1013 }} hPa</bdi></strong></span>
                    <span>• دما: <strong class="tabular-nums-ltr"><bdi dir="ltr">{{ $metar['temp_c'] ?? 18 }}°C</bdi></strong></span>
                </div>
                @if(! empty($metar['raw_metar']))
                    <code dir="ltr" class="font-mono text-[11px] text-emerald-800 bg-white px-2.5 py-1 rounded border border-slate-300 dark:text-emerald-300 dark:bg-slate-950/80 dark:border-slate-800 shrink-0">{{ $metar['raw_metar'] }}</code>
                @endif
            </div>
        @endif
    </div>

    <!-- 4 Real-World Aviation Upgrade Modules -->
    @php
        $cards = [
            [
                'key' => 'runway_atc',
                'lvl' => (int) $home->runway_level,
                'title' => '۱. باند موازی و ناوبری ILS/ATC',
                'icon' => 'runway',
                'tint' => 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
                'desc' => 'ساخت باند موازی، افزایش اسلات‌های مجزای مسافری/باری و ارتقای سیستم فرود خودکار از ILS CAT I تا CAT IIIc برای نشستن در مه و طوفان.',
                'stat' => 'ILS ' . str_replace('_', ' ', $home->ilsCategory()) . " • {$home->pax_slots} مسافر / {$home->cargo_slots} بار",
            ],
            [
                'key' => 'passenger_terminal',
                'lvl' => (int) $home->passenger_terminal_level,
                'title' => '۲. ترمینال مسافری و لانژ VIP',
                'icon' => 'building',
                'tint' => 'bg-sky-500/15 text-sky-700 dark:text-cyan-400',
                'desc' => 'افزایش اختصاصی تقاضا و امتیاز جذابیت پروازهای مسافری و VIP (گیت‌های مسافری P01..P24 و سالن اختصاصی بیزنس/VIP — بدون تداخل با بار).',
                'stat' => 'ضریب مسافر ' . ($modulesConfig['passenger_terminal'][$home->passenger_terminal_level]['pax_multiplier'] ?? 1) . 'x • VIP ' . ($modulesConfig['passenger_terminal'][$home->passenger_terminal_level]['vip_multiplier'] ?? 1) . 'x',
            ],
            [
                'key' => 'cargo_terminal',
                'lvl' => (int) $home->cargo_terminal_level,
                'title' => '۳. پایانه بار و زنجیره سرد (Cargo)',
                'icon' => 'box',
                'tint' => 'bg-orange-500/15 text-orange-700 dark:text-orange-400',
                'desc' => 'توسعه اختصاصی گیت‌های باری، سیستم بارگیری مکانیزه و زنجیره سرد دارو/اکسپرس برای پروازهای خالص CARGO و P2F.',
                'stat' => 'ضریب بار ' . ($modulesConfig['cargo_terminal'][$home->cargo_terminal_level]['cargo_multiplier'] ?? 1) . 'x • زنجیره سرد ' . round(((float) ($modulesConfig['cargo_terminal'][$home->cargo_terminal_level]['cold_score'] ?? 0.25)) * 100) . '%',
            ],
            [
                'key' => 'mro_hangar',
                'lvl' => $home->effectiveMroLevel(),
                'title' => '۴. آشیانه MRO و خط تبدیل P2F',
                'icon' => 'globe',
                'tint' => 'bg-purple-500/15 text-purple-700 dark:text-purple-400',
                'desc' => 'تخفیف و افزایش سرعت تعمیرات Check A/C/D و باز کردن مجوز تبدیل ساختاری هواپیماهای مسافری به باری (P2F) از سطح ۲ به بالا.',
                'stat' => 'تخفیف MRO ' . round(((float) ($modulesConfig['mro_hangar'][$home->effectiveMroLevel()]['maintenance_cost_discount'] ?? 0)) * 100) . '% • ' . ($home->supportsP2fConversion() ? 'P2F فعال' : 'P2F قفل (L2+)'),
            ],
        ];
    @endphp

    <div data-tour="airport-modules" class="grid md:grid-cols-2 xl:grid-cols-4 gap-4">
        @foreach($cards as $card)
            @php
                $lvl = $card['lvl'];
                $nextLvl = $lvl + 1;
                $curCfg = $modulesConfig[$card['key']][$lvl] ?? null;
                $nextCfg = $modulesConfig[$card['key']][$nextLvl] ?? null;
                $canAfford = $nextCfg ? $cashBalance >= (int) $nextCfg['cost'] : false;
            @endphp
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm flex flex-col justify-between gap-4 text-xs">
                <div class="space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="w-10 h-10 rounded-xl flex items-center justify-center {{ $card['tint'] }}">
                            <x-icon :name="$card['icon']" class="w-5 h-5" />
                        </span>
                        <span class="badge badge-warning text-slate-950 font-black tabular-nums-ltr">سطح <bdi dir="ltr" class="ms-1">{{ $lvl }} / 4</bdi></span>
                    </div>
                    <h2 class="font-black text-sm text-base-content">{{ $card['title'] }}</h2>
                    <p class="text-base-content/70 leading-relaxed">{{ $card['desc'] }}</p>
                    @if($curCfg && ! empty($curCfg['label_fa']))
                        <div class="text-[11px] font-bold text-base-content/85 bg-base-200/70 rounded-lg px-2.5 py-1.5 border border-base-300/60">
                            <div>فعلی: {{ $curCfg['label_fa'] }}</div>
                            <div class="text-[10px] text-amber-700 dark:text-amber-400 mt-0.5 tabular-nums-ltr">{{ $card['stat'] }}</div>
                        </div>
                    @endif
                    <progress class="progress progress-warning w-full h-2" value="{{ $lvl }}" max="4"></progress>
                </div>

                @if($nextCfg)
                    <div class="pt-3 border-t border-base-300 space-y-2">
                        <div class="text-[10.5px] text-base-content/75">
                            ارتقا به: <strong>{{ $nextCfg['label_fa'] ?? "سطح {$nextLvl}" }}</strong>
                        </div>
                        <div class="flex justify-between items-center gap-2">
                            <span class="text-base-content/70">هزینه ارتقا:</span>
                            <strong class="tabular-nums-ltr {{ $canAfford ? 'text-amber-700 dark:text-amber-400' : 'text-red-700 dark:text-rose-400' }}">
                                ${{ number_format($nextCfg['cost']) }}
                            </strong>
                        </div>
                        <button type="button" wire:click="upgrade('{{ $card['key'] }}')" wire:loading.attr="disabled" wire:target="upgrade('{{ $card['key'] }}')"
                                class="btn btn-sm btn-block font-black min-h-[42px] {{ $canAfford ? 'btn-warning text-slate-950' : 'btn-outline border-error/50 text-red-700 dark:text-rose-400' }}">
                            <span wire:loading.remove wire:target="upgrade('{{ $card['key'] }}')">
                                {{ $canAfford ? "ارتقا به سطح {$nextLvl}" : "ارتقا به سطح {$nextLvl} (نقدینگی ناکافی)" }}
                            </span>
                            <span wire:loading wire:target="upgrade('{{ $card['key'] }}')" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </div>
                @else
                    <div class="badge badge-success badge-lg w-full font-black py-4">حداکثر سطح (تکمیل‌شده)</div>
                @endif
            </div>
        @endforeach
    </div>

    <!-- NOTAM Airspace Control Center -->
    @php
        $activeNotam = $notamQuote['active_notam'] ?? null;
        $cooldownMins = (int) ($notamQuote['cooldown_remaining_minutes'] ?? 0);
        $canAffordNotam = $cashBalance >= (int) ($notamQuote['total_cost'] ?? 0);
    @endphp
    <div class="bg-base-100 rounded-2xl border {{ $activeNotam ? 'border-amber-500 ring-1 ring-amber-500/30' : 'border-amber-500/40' }} p-5 shadow-sm space-y-4 text-xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div class="space-y-1">
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="font-black text-base text-amber-700 dark:text-amber-400">مرکز کنترل حریم هوایی و صدور نوتام (NOTAM)</h2>
                    @if($activeNotam)
                        <span class="badge badge-warning text-slate-950 font-black gap-1">
                            <x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />
                            <span>حریم هوایی بسته است (<bdi dir="ltr" class="tabular-nums-ltr">{{ $activeNotam->notam_code }}</bdi>)</span>
                        </span>
                    @elseif($cooldownMins > 0)
                        <span class="badge badge-ghost border border-base-300 font-bold">کولداون فعال: <bdi dir="ltr" class="tabular-nums-ltr ms-1">{{ $cooldownMins }}</bdi> دقیقه</span>
                    @else
                        <span class="badge badge-success font-bold">حریم هوایی باز و عملیاتی</span>
                    @endif
                </div>
                <p class="text-base-content/70 leading-relaxed">
                    صدور نوتام کل حریم هوایی کشور <strong>{{ $home->airport->country_fa }}</strong> را برای ۱۰۰٪ پروازهای عادی می‌بندد (به جز پروازهای اضطراری MAYDAY طبق قوانین بشردوستانه ICAO؛ مگر نوتام خطر فیزیکی آتشفشانی باشد).
                </p>
            </div>
            <a href="{{ route('match.dashboard', $match) }}" wire:navigate class="btn btn-sm btn-outline border-amber-500/50 text-amber-700 dark:text-amber-400 font-bold shrink-0 min-h-[40px]">
                مشاهده روی رادار زنده
            </a>
        </div>

        @if($activeNotam)
            <div class="p-4 rounded-xl bg-amber-500/15 border border-amber-500/40 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                <div class="space-y-1.5">
                    <div class="font-black text-sm text-amber-900 dark:text-amber-200">
                        نوتام فعال: <span class="tabular-nums-ltr">{{ $activeNotam->notam_code }}</span> — {{ $activeNotam->reason_fa }}
                    </div>
                    <div class="text-base-content/80 flex flex-wrap gap-x-4 gap-y-1">
                        <span>پایان نوتام: <strong class="tabular-nums-ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($activeNotam->ends_at)->format('H:i:s') }}</strong></span>
                        <span>پروازهای تغییرمسیر داده: <strong class="tabular-nums-ltr">{{ $activeNotam->affected_flights_count }}</strong></span>
                        <span>هزینه پرداخت‌شده: <strong class="tabular-nums-ltr">${{ number_format($activeNotam->cost_paid) }}</strong></span>
                    </div>
                </div>
                @if($cancelQuote && $cancelQuote['can_cancel'])
                    <button type="button" wire:click="cancelNotam({{ $activeNotam->id }})"
                            wire:confirm="حریم هوایی کشور بازگشایی شود؟ کارمزد بازگشایی ATC: ${{ number_format($cancelQuote['cancel_fee']) }}"
                            class="btn btn-sm btn-error font-black min-h-[42px] shrink-0">
                        لغو زودهنگام و بازگشایی (${{ number_format($cancelQuote['cancel_fee']) }})
                    </button>
                @endif
            </div>
        @else
            <form wire:submit="issueNotam" novalidate class="grid lg:grid-cols-12 gap-4 items-start">
                <div class="lg:col-span-7 space-y-3">
                    <div class="grid grid-cols-3 gap-2">
                        @foreach([15 => '۱۵ دقیقه', 30 => '۳۰ دقیقه', 60 => '۶۰ دقیقه'] as $dur => $label)
                            <button type="button" wire:click="$set('notamDuration', {{ $dur }})"
                                    class="btn btn-sm min-h-[42px] font-bold {{ (int) $notamDuration === $dur ? 'btn-warning text-slate-950 font-black' : 'btn-outline border-base-300' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div>
                            <label for="airport_notam_reason" class="form-label">دلیل رسمی (ICAO)</label>
                            <select wire:model="notamReasonCode" id="airport_notam_reason" class="select select-bordered select-sm w-full bg-base-100 min-h-[42px]">
                                @foreach($notamReasons as $code => $preset)
                                    <option value="{{ $code }}">{{ $preset['label_fa'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="airport_notam_notes" class="form-label">متن اختیاری</label>
                            <input wire:model="notamNotes" id="airport_notam_notes" type="text" maxlength="280" placeholder="مثلاً: بسته شدن کامل FIR تا اطلاع ثانوی"
                                   class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" />
                        </div>
                    </div>
                    @if(! $notamQuote['can_issue'] && $notamQuote['block_reason'])
                        <div class="p-3 rounded-xl bg-error/10 border border-error/30 text-red-700 dark:text-rose-400 font-bold">{{ $notamQuote['block_reason'] }}</div>
                    @endif
                    <button type="submit" @disabled(! $notamQuote['can_issue']) wire:loading.attr="disabled" wire:target="issueNotam"
                            wire:confirm="با اعلام نوتام، کل حریم هوایی {{ $home->airport->country_fa }} بسته شده و مبلغ ${{ number_format($notamQuote['total_cost']) }} کسر می‌شود. ادامه؟"
                            class="btn btn-warning w-full text-slate-950 font-black min-h-[44px] gap-1.5">
                        <x-icon name="alert" class="w-4 h-4 shrink-0" />
                        <span>اعلام نوتام و بستن حریم هوایی (<bdi dir="ltr" class="tabular-nums-ltr">${{ number_format($notamQuote['total_cost']) }}</bdi>)</span>
                    </button>
                </div>
                <div class="lg:col-span-5 bg-base-200/70 rounded-xl border border-base-300 p-4 space-y-1.5">
                    <div class="font-black text-base-content mb-1">تفکیک هزینه نوتام (<bdi dir="ltr" class="tabular-nums-ltr">{{ $notamQuote['duration_minutes'] }}</bdi> دقیقه)</div>
                    <div class="flex justify-between gap-2"><span>هزینه پایه</span><span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($notamQuote['base_cost'] ?? 0) }}</bdi></span></div>
                    <div class="flex justify-between gap-2"><span>ضریب سطح هاب</span><span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($notamQuote['hub_level_fee'] ?? 0) }}</bdi></span></div>
                    <div class="flex justify-between gap-2"><span>اختلال پروازها (<bdi dir="ltr" class="tabular-nums-ltr">{{ $notamQuote['disrupted_flights_count'] ?? 0 }}</bdi>)</span><span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($notamQuote['disrupted_flights_fee'] ?? 0) }}</bdi></span></div>
                    <div class="flex justify-between gap-2"><span>قراردادهای فعال (<bdi dir="ltr" class="tabular-nums-ltr">{{ $notamQuote['active_contracts_count'] ?? 0 }}</bdi>)</span><span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($notamQuote['disrupted_contracts_fee'] ?? 0) }}</bdi></span></div>
                    <div class="flex justify-between gap-2"><span>ضریب ارزش خالص (Net Worth)</span><span class="tabular-nums-ltr font-bold"><bdi dir="ltr">${{ number_format($notamQuote['net_worth_fee'] ?? 0) }}</bdi></span></div>
                    <div class="flex justify-between pt-2 border-t border-base-300 text-sm font-black">
                        <span>مجموع هزینه</span>
                        <span class="tabular-nums-ltr {{ $canAffordNotam ? 'text-amber-700 dark:text-amber-400' : 'text-red-700 dark:text-rose-400' }}"><bdi dir="ltr">${{ number_format($notamQuote['total_cost']) }}</bdi></span>
                    </div>
                </div>
            </form>
        @endif
    </div>

    <!-- Real-World Airport Tariff Controls (ZERO Revenue Share!) & Airport Revenue Log -->
    <div class="grid lg:grid-cols-12 gap-5">
        <div class="lg:col-span-5 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4 text-xs">
            <div>
                <h2 class="font-black text-base text-base-content">تعرفه‌های واقعی فرودگاهی (استاندارد ICAO — بدون Revenue Share)</h2>
                <p class="text-base-content/70 leading-relaxed mt-1">
                    درآمد فرودگاه شما منحصراً از عوارض واقعی هوانوردی (فرود MTOW، ترمینال مسافر، هندلینگ پایانه بار و کارمزد ترانزیت) محاسبه می‌شود.
                </p>
            </div>

            <form wire:submit="saveTariffs" novalidate class="space-y-3">
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label for="tariff_landing" class="form-label">عوارض فرود MTOW (<bdi dir="ltr" class="tabular-nums-ltr">${{ $guardrails['landing_fee_min_per_ton'] ?? 8 }}–${{ $guardrails['landing_fee_max_per_ton'] ?? 32 }}/ton</bdi>)</label>
                        <input wire:model="landingFeePerTon" id="tariff_landing" type="number" min="{{ $guardrails['landing_fee_min_per_ton'] ?? 8 }}" max="{{ $guardrails['landing_fee_max_per_ton'] ?? 32 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('landingFeePerTon')" />
                    </div>
                    <div>
                        <label for="tariff_pax_terminal" class="form-label">عوارض ترمینال مسافر (<bdi dir="ltr" class="tabular-nums-ltr">${{ $guardrails['pax_terminal_fee_min'] ?? 12 }}–${{ $guardrails['pax_terminal_fee_max'] ?? 65 }}/pax</bdi>)</label>
                        <input wire:model="paxTerminalFee" id="tariff_pax_terminal" type="number" min="{{ $guardrails['pax_terminal_fee_min'] ?? 12 }}" max="{{ $guardrails['pax_terminal_fee_max'] ?? 65 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('paxTerminalFee')" />
                    </div>
                    <div>
                        <label for="tariff_cargo_handling" class="form-label">هندلینگ پایانه بار (<bdi dir="ltr" class="tabular-nums-ltr">${{ $guardrails['cargo_handling_fee_min'] ?? 50 }}–${{ $guardrails['cargo_handling_fee_max'] ?? 190 }}/ton</bdi>)</label>
                        <input wire:model="cargoHandlingFee" id="tariff_cargo_handling" type="number" min="{{ $guardrails['cargo_handling_fee_min'] ?? 50 }}" max="{{ $guardrails['cargo_handling_fee_max'] ?? 190 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('cargoHandlingFee')" />
                    </div>
                    <div>
                        <label for="tariff_transit" class="form-label">کارمزد ترانزیت مسافر (<bdi dir="ltr" class="tabular-nums-ltr">${{ $guardrails['transit_fee_min_per_pax'] ?? 12 }}–${{ $guardrails['transit_fee_max_per_pax'] ?? 65 }}/pax</bdi>)</label>
                        <input wire:model="transitFeePerPax" id="tariff_transit" type="number" min="{{ $guardrails['transit_fee_min_per_pax'] ?? 12 }}" max="{{ $guardrails['transit_fee_max_per_pax'] ?? 65 }}" class="input input-bordered input-sm w-full bg-base-100 min-h-[42px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('transitFeePerPax')" />
                    </div>
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveTariffs"
                        class="btn btn-primary w-full font-black min-h-[44px]">
                    <span wire:loading.remove wire:target="saveTariffs">ذخیره تعرفه‌های فرودگاه</span>
                    <span wire:loading wire:target="saveTariffs" class="loading loading-spinner loading-xs"></span>
                </button>
            </form>
        </div>

        <div class="lg:col-span-7 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-3 text-xs">
            <h2 class="font-black text-base text-base-content">آخرین درآمدهای فرودگاهی، ترمینال و ترانزیت</h2>
            <div class="space-y-2 max-h-72 overflow-y-auto pe-1">
                @forelse($recentAirportTx as $tx)
                    <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/60 flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <div class="font-bold text-base-content truncate">{{ $tx->meta['description_fa'] ?? 'درآمد فرودگاهی' }}</div>
                            <div class="text-[10px] text-base-content/70 tabular-nums-ltr mt-0.5"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($tx->created_at)->format('Y/m/d H:i') }}</bdi></div>
                        </div>
                        <span class="font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr shrink-0"><bdi dir="ltr">+${{ number_format((int) $tx->amount) }}</bdi></span>
                    </div>
                @empty
                    <div class="text-center py-8 text-base-content/70 bg-base-200/40 rounded-xl leading-relaxed px-4">
                        هنوز درآمد فرودگاهی ثبت نشده است. با عقد قراردادهای مسافری/باری و ارتقای ماژول‌های هاب، عوارض فرود و ترمینال دریافت کنید!
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</div>
