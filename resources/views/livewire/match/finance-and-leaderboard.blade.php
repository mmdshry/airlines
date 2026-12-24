<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5" wire:poll.15s>
    <!-- Net Worth Breakdown Cards -->
    <div data-tour="finance-ledger" class="grid grid-cols-2 lg:grid-cols-5 gap-3">
        <div class="col-span-2 lg:col-span-1 bg-base-100 rounded-2xl border border-amber-500/45 p-4 shadow-sm">
            <div class="text-xs text-amber-700 dark:text-amber-400 font-bold">ارزش خالص کل (معیار برد)</div>
            <div class="text-2xl font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($equity['net_worth']) }}</bdi></div>
        </div>
        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 sm:p-4 shadow-sm">
            <div class="text-[11px] sm:text-xs text-base-content/70">موجودی نقد (محرمانه)</div>
            <div class="text-base sm:text-xl font-black tabular-nums-ltr mt-1 {{ $equity['cash'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}"><bdi dir="ltr">{{ $equity['cash'] < 0 ? '-$' . number_format(abs($equity['cash'])) : '$' . number_format($equity['cash']) }}</bdi></div>
        </div>
        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 sm:p-4 shadow-sm">
            <div class="text-[11px] sm:text-xs text-base-content/70">ارزش مستهلک‌شده ناوگان</div>
            <div class="text-base sm:text-xl font-black text-sky-700 dark:text-sky-400 tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($equity['fleet_value']) }}</bdi></div>
        </div>
        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 sm:p-4 shadow-sm">
            <div class="text-[11px] sm:text-xs text-base-content/70">ارزش ارتقاهای فرودگاه (۹۵٪)</div>
            <div class="text-base sm:text-xl font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($equity['airport_value']) }}</bdi></div>
        </div>
        <div class="bg-base-100 rounded-2xl border border-base-300 p-3.5 sm:p-4 shadow-sm">
            <div class="text-[11px] sm:text-xs text-base-content/70">بدهی وام بانکی (<bdi dir="ltr" class="tabular-nums-ltr">{{ $annualAprPct }}% APR</bdi>)</div>
            <div class="text-base sm:text-xl font-black tabular-nums-ltr mt-1 {{ $equity['loan_balance'] > 0 ? 'text-red-700 dark:text-rose-400' : 'text-base-content' }}"><bdi dir="ltr">{{ $equity['loan_balance'] > 0 ? '-$' . number_format($equity['loan_balance']) : '$0' }}</bdi></div>
        </div>
    </div>

    <!-- Split 2-Mode Revenues (Passenger / VIP / Cargo) + Real Itemized Operating Costs -->
    <div class="grid lg:grid-cols-12 gap-5">
        <div class="lg:col-span-5 bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3 text-xs">
            <h2 class="font-black text-base text-base-content">تفکیک درآمد عملیاتی (مسافری / VIP / باری)</h2>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                <div class="p-3 rounded-xl bg-sky-500/10 border border-sky-500/35">
                    <div class="text-[11px] text-sky-700 dark:text-cyan-400 font-bold flex items-center gap-1">
                        <x-icon name="plane" class="w-3.5 h-3.5 shrink-0" />
                        <span>درآمد مسافری</span>
                    </div>
                    <div class="text-base font-black text-base-content tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($revenueSplit['passenger_revenue']) }}</bdi></div>
                    <div class="text-[10px] text-base-content/70">اکونومی + بیزنس</div>
                </div>
                <div class="p-3 rounded-xl bg-purple-500/10 border border-purple-500/35">
                    <div class="text-[11px] text-purple-700 dark:text-purple-400 font-bold flex items-center gap-1">
                        <x-icon name="sparkles" class="w-3.5 h-3.5 shrink-0" />
                        <span>درآمد VIP</span>
                    </div>
                    <div class="text-base font-black text-base-content tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($revenueSplit['vip_revenue']) }}</bdi></div>
                    <div class="text-[10px] text-base-content/70">فرست + جت VIP</div>
                </div>
                <div class="p-3 rounded-xl bg-orange-500/10 border border-orange-500/35">
                    <div class="text-[11px] text-orange-700 dark:text-orange-400 font-bold flex items-center gap-1">
                        <x-icon name="box" class="w-3.5 h-3.5 shrink-0" />
                        <span>درآمد باری</span>
                    </div>
                    <div class="text-base font-black text-base-content tabular-nums-ltr mt-1"><bdi dir="ltr">${{ number_format($revenueSplit['cargo_revenue']) }}</bdi></div>
                    <div class="text-[10px] text-base-content/70">CARGO و P2F خالص</div>
                </div>
            </div>
            @php
                $totalSplitRev = max(1, $revenueSplit['passenger_revenue'] + $revenueSplit['vip_revenue'] + $revenueSplit['cargo_revenue']);
            @endphp
            <div class="space-y-1.5 pt-1 text-[11px]">
                <div class="flex justify-between"><span>سهم مسافری عادی:</span><strong class="tabular-nums-ltr"><bdi dir="ltr">{{ round(($revenueSplit['passenger_revenue'] / $totalSplitRev) * 100, 1) }}%</bdi></strong></div>
                <div class="flex justify-between"><span>سهم VIP اختصاصی:</span><strong class="tabular-nums-ltr"><bdi dir="ltr">{{ round(($revenueSplit['vip_revenue'] / $totalSplitRev) * 100, 1) }}%</bdi></strong></div>
                <div class="flex justify-between"><span>سهم باری خالص (CARGO):</span><strong class="tabular-nums-ltr"><bdi dir="ltr">{{ round(($revenueSplit['cargo_revenue'] / $totalSplitRev) * 100, 1) }}%</bdi></strong></div>
            </div>
        </div>

        <div class="lg:col-span-7 bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3 text-xs">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <h2 class="font-black text-base text-base-content">ریز هزینه‌های واقعی هوانوردی (پروازهای تسویه‌شده)</h2>
                <span class="badge badge-ghost badge-xs">بدون Revenue Share غیرواقعی</span>
            </div>
            <div class="grid sm:grid-cols-2 gap-2">
                @foreach($costBreakdown as $label => $val)
                    <div class="flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-base-200/70 border border-base-300/60">
                        <span class="text-base-content/80 truncate">{{ $label }}</span>
                        <strong class="tabular-nums-ltr shrink-0 {{ $val > 0 ? 'text-red-700 dark:text-rose-400' : 'text-base-content/70' }}"><bdi dir="ltr">${{ number_format($val) }}</bdi></strong>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <!-- Full Match Leaderboard -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <div class="flex items-center justify-between flex-wrap gap-2">
            <h1 class="text-lg font-black text-base-content flex items-center gap-2">
                <x-icon name="trophy" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                <span>جدول رتبه‌بندی مسابقه (شفافیت استراتژیک)</span>
            </h1>
            <span class="text-xs text-base-content/70">ارزش خالص، ناوگان و سطح فرودگاه رقبا عمومی و موجودی نقد آن‌ها محرمانه است.</span>
        </div>

        <!-- Mobile Bento Cards -->
        <div class="md:hidden space-y-2.5">
            @forelse($leaderboard as $row)
                <div class="p-3.5 rounded-xl border text-xs space-y-2.5 {{ $row->id === $airline->id ? 'bg-amber-500/10 border-amber-500/45' : 'bg-base-200/70 border-base-300' }}">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="badge badge-sm shrink-0 tabular-nums-ltr {{ $row->rank_cached === 1 ? 'badge-warning text-slate-950 font-black' : 'badge-neutral' }}"><bdi dir="ltr">#{{ $row->rank_cached }}</bdi></span>
                            <img src="{{ $row->logo_url }}" class="w-8 h-8 object-contain bg-white rounded-lg border border-base-300 p-0.5 shrink-0" alt="{{ $row->name }}" />
                            <div class="min-w-0">
                                <div class="font-black text-sm text-base-content truncate flex items-center gap-1.5 flex-wrap">
                                    <span>{{ $row->name }}</span>
                                    <x-ai-badge :airline="$row" compact />
                                </div>
                                <div class="text-[11px] text-base-content/70 truncate">{{ $row->user->name }} (<bdi dir="ltr" class="tabular-nums-ltr">ELO {{ $row->user->elo_rating }}</bdi>)</div>
                            </div>
                        </div>
                        <div class="text-end shrink-0">
                            <div class="font-black text-sm text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($row->net_worth_cached) }}</bdi></div>
                            <div class="text-[10px] text-base-content/70">Net Worth</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-1.5 bg-base-100 rounded-lg p-2 border border-base-300/60 text-center">
                        <div>
                            <div class="text-[10px] text-base-content/70">فرودگاه</div>
                            <div class="font-bold tabular-nums-ltr"><bdi dir="ltr">{{ $row->homeAirport?->airport?->iata_code }}</bdi></div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">ناوگان / هاب</div>
                            <div class="font-bold tabular-nums-ltr"><bdi dir="ltr">{{ $row->operated_airplanes_count }} • L{{ $row->homeAirport?->runway_level }}/{{ $row->homeAirport?->passenger_terminal_level }}/{{ $row->homeAirport?->cargo_terminal_level }}/{{ $row->homeAirport?->effectiveMroLevel() }}</bdi></div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">اعتبار / دیپلماسی</div>
                            <div class="font-bold tabular-nums-ltr"><bdi dir="ltr">{{ round($row->reputation) }}% / {{ round($row->diplomatic_score) }}%</bdi></div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="text-center py-6 text-xs text-base-content/70 bg-base-200/40 rounded-xl">هنوز ایرلاینی در مسابقه ثبت نشده است.</div>
            @endforelse
        </div>

        <!-- Desktop Table -->
        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="جدول رتبه‌بندی">
            <table class="table table-sm w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>رتبه</th>
                        <th>ایرلاین و فرمانده</th>
                        <th>کشور / فرودگاه</th>
                        <th>اتحاد</th>
                        <th>تعداد ناوگان</th>
                        <th>ماژول هاب (R/P/C/MRO)</th>
                        <th>اعتبار / دیپلماسی</th>
                        <th>ارزش خالص (Net Worth)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($leaderboard as $row)
                        <tr class="{{ $row->id === $airline->id ? 'bg-amber-500/10 font-bold' : '' }}">
                            <td><span class="badge badge-sm tabular-nums-ltr {{ $row->rank_cached === 1 ? 'badge-warning text-slate-950 font-black' : 'badge-ghost' }}"><bdi dir="ltr">#{{ $row->rank_cached }}</bdi></span></td>
                            <td>
                                <div class="flex items-center gap-2">
                                    <img src="{{ $row->logo_url }}" class="w-7 h-7 object-contain bg-white rounded border border-base-300 p-0.5 shrink-0" alt="{{ $row->name }}" />
                                    <div>
                                        <div class="font-bold text-base-content flex items-center gap-1.5 flex-wrap">
                                            <span>{{ $row->name }}</span>
                                            <x-ai-badge :airline="$row" />
                                        </div>
                                        <div class="text-[10px] text-base-content/70">{{ $row->user->name }} (<bdi dir="ltr" class="tabular-nums-ltr">ELO {{ $row->user->elo_rating }}</bdi>)</div>
                                    </div>
                                </div>
                            </td>
                            <td>{{ $row->homeAirport?->airport?->country_fa }} (<bdi dir="ltr" class="tabular-nums-ltr">{{ $row->homeAirport?->airport?->iata_code }}</bdi>)</td>
                            <td>
                                @if($row->alliance)
                                    <span class="badge badge-xs badge-info tabular-nums-ltr"><bdi dir="ltr">[{{ $row->alliance->tag }}]</bdi></span>
                                @else
                                    <span class="text-base-content/70">—</span>
                                @endif
                            </td>
                            <td class="tabular-nums-ltr">{{ $row->operated_airplanes_count }} فروند</td>
                            <td class="tabular-nums-ltr">
                                @if($row->homeAirport)
                                    <bdi dir="ltr">L{{ $row->homeAirport->runway_level }}/L{{ $row->homeAirport->passenger_terminal_level }}/L{{ $row->homeAirport->cargo_terminal_level }}/L{{ $row->homeAirport->effectiveMroLevel() }}</bdi>
                                @endif
                            </td>
                            <td class="tabular-nums-ltr"><bdi dir="ltr">{{ round($row->reputation) }}% / {{ round($row->diplomatic_score) }}%</bdi></td>
                            <td class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($row->net_worth_cached) }}</bdi></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center py-6 text-base-content/70">هنوز ایرلاینی ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Route Profitability & Separate Pax/Cargo Market Share Analytics -->
    <x-route-analytics-panel :analytics="$routeAnalytics" />

    <!-- Emergency Loan (7.5% APR) + Full Transaction Ledger -->
    <div class="grid lg:grid-cols-12 gap-5">
        <div class="lg:col-span-4 bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4 text-xs">
            <h2 class="font-black text-base text-base-content flex items-center gap-2">
                <x-icon name="bank" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                <span>بانک هوانوردی و وام <bdi dir="ltr" class="tabular-nums-ltr">{{ $annualAprPct }}% APR</bdi></span>
            </h2>
            <p class="text-base-content/75 leading-relaxed">
                می‌توانید تا ۴۰٪ ارزش ناوگان و فرودگاه خود وام بانکی با بهره واقعی <strong><bdi dir="ltr" class="tabular-nums-ltr">{{ $annualAprPct }}%</bdi> سالانه (<bdi dir="ltr" class="tabular-nums-ltr">{{ $monthlyAprPct }}%</bdi> ماهانه بازی)</strong> دریافت کنید.
            </p>

            <div class="p-3 rounded-xl bg-base-200 border border-base-300/60 flex justify-between items-center">
                <span class="text-base-content/80">اعتبار وام قابل برداشت:</span>
                <strong class="text-sky-700 dark:text-cyan-400 tabular-nums-ltr text-sm"><bdi dir="ltr">${{ number_format($availableLoan) }}</bdi></strong>
            </div>

            <form wire:submit="borrowLoan" novalidate class="space-y-2">
                <label for="loan_amount_input" class="form-label">مبلغ وام درخواستی ($)</label>
                <div class="flex gap-2">
                    <input wire:model="loanAmount" id="loan_amount_input" name="loan_amount" type="number" min="50000" max="{{ max(50000, $availableLoan) }}" step="50000"
                           class="input input-bordered input-sm flex-1 min-w-0 bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                    <button type="submit" wire:loading.attr="disabled" wire:target="borrowLoan"
                            class="btn btn-warning btn-sm text-slate-950 font-black min-h-[42px] shrink-0">
                        <span wire:loading.remove wire:target="borrowLoan">دریافت وام</span>
                        <span wire:loading wire:target="borrowLoan" class="loading loading-spinner loading-xs"></span>
                    </button>
                </div>
                @if($availableLoan >= 50000)
                    @php
                        $loanQuick25 = max(50000, (int) (floor(($availableLoan * 0.25) / 50000) * 50000));
                        $loanQuick50 = max(50000, (int) (floor(($availableLoan * 0.50) / 50000) * 50000));
                        $loanQuickMax = max(50000, (int) $availableLoan);
                    @endphp
                    <div class="grid grid-cols-3 gap-1.5 pt-0.5" role="group" aria-label="تکمیل سریع مبلغ وام">
                        <button type="button" wire:click="$set('loanAmount', {{ $loanQuick25 }})"
                                title="${{ number_format($loanQuick25) }}"
                                class="btn btn-xs btn-ghost border border-base-300 min-h-[36px] font-bold tabular-nums-ltr">
                            25%
                        </button>
                        <button type="button" wire:click="$set('loanAmount', {{ $loanQuick50 }})"
                                title="${{ number_format($loanQuick50) }}"
                                class="btn btn-xs btn-ghost border border-base-300 min-h-[36px] font-bold tabular-nums-ltr">
                            50%
                        </button>
                        <button type="button" wire:click="$set('loanAmount', {{ $loanQuickMax }})"
                                title="${{ number_format($loanQuickMax) }}"
                                class="btn btn-xs btn-ghost border border-amber-500/50 text-amber-700 dark:text-amber-400 min-h-[36px] font-black">
                            حداکثر
                        </button>
                    </div>
                @endif
                <x-input-error :messages="$errors->get('loanAmount')" />
            </form>

            @if($equity['loan_balance'] > 0)
                <form wire:submit="repayLoan" novalidate class="space-y-1.5 pt-3 border-t border-base-300">
                    <label for="repay_amount_input" class="form-label">مبلغ بازپرداخت وام ($)</label>
                    <div class="flex gap-2">
                        <input wire:model="repayAmount" id="repay_amount_input" name="repay_amount" type="number" min="10000" max="{{ max(10000, $equity['loan_balance']) }}" step="10000"
                               class="input input-bordered input-sm flex-1 min-w-0 bg-base-100 min-h-[42px] tabular-nums-ltr" dir="ltr" />
                        <button type="submit" wire:loading.attr="disabled" wire:target="repayLoan"
                                class="btn btn-success btn-sm font-black min-h-[42px] shrink-0">
                            <span wire:loading.remove wire:target="repayLoan">بازپرداخت</span>
                            <span wire:loading wire:target="repayLoan" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </div>
                    <x-input-error :messages="$errors->get('repayAmount')" />
                </form>
            @endif
        </div>

        <div class="lg:col-span-8 bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3 text-xs">
            <h2 class="font-black text-base text-base-content flex items-center gap-2">
                <x-icon name="ledger" class="w-5 h-5 text-sky-700 dark:text-cyan-400" />
                <span>دفتر کل تراکنش‌های کیف پول ایرلاین (۴۰ تراکنش اخیر)</span>
            </h2>

            <!-- Mobile Bento Cards -->
            <div class="md:hidden space-y-2 max-h-[460px] overflow-y-auto pe-1">
                @forelse($transactions as $tx)
                    @php
                        $amt = (int) $tx->amount;
                        $catRaw = $tx->meta['category'] ?? (is_object($tx->type) ? $tx->type->value : (string) $tx->type);
                        $catLabel = \App\Services\FinanceLedgerService::categoryLabelFa($catRaw);
                    @endphp
                    <div class="p-3 rounded-xl bg-base-200/70 border border-base-300 space-y-1.5">
                        <div class="flex items-start justify-between gap-2">
                            <span class="font-bold text-base-content leading-snug">{{ $tx->meta['description_fa'] ?? 'تراکنش مالی' }}</span>
                            <span class="font-black tabular-nums-ltr shrink-0 {{ $amt >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                <bdi dir="ltr">{{ $amt >= 0 ? '+' : '-' }}${{ number_format(abs($amt)) }}</bdi>
                            </span>
                        </div>
                        <div class="flex items-center justify-between gap-2 text-[10px] text-base-content/70">
                            <span class="badge badge-xs badge-ghost">{{ $catLabel }}</span>
                            <span class="tabular-nums-ltr"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($tx->created_at)->format('Y/m/d H:i') }}</bdi></span>
                        </div>
                    </div>
                @empty
                    <div class="text-center py-6 text-base-content/70 bg-base-200/40 rounded-xl">هنوز تراکنشی ثبت نشده است.</div>
                @endforelse
            </div>

            <!-- Desktop Table -->
            <div class="hidden md:block table-wrapper max-h-96" tabindex="0" role="region" aria-label="دفتر کل تراکنش‌ها">
                <table class="table table-xs w-full">
                    <thead class="bg-base-200">
                        <tr>
                            <th>زمان (جلالی)</th>
                            <th>شرح تراکنش</th>
                            <th>دسته واقعی</th>
                            <th>مبلغ ($)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transactions as $tx)
                            @php
                                $amt = (int) $tx->amount;
                                $catRaw = $tx->meta['category'] ?? (is_object($tx->type) ? $tx->type->value : (string) $tx->type);
                                $catLabel = \App\Services\FinanceLedgerService::categoryLabelFa($catRaw);
                            @endphp
                            <tr>
                                <td class="tabular-nums-ltr text-[11px] text-base-content/70"><bdi dir="ltr">{{ \Morilog\Jalali\Jalalian::fromCarbon($tx->created_at)->format('Y/m/d H:i') }}</bdi></td>
                                <td class="font-medium text-base-content">{{ $tx->meta['description_fa'] ?? 'تراکنش مالی' }}</td>
                                <td><span class="badge badge-xs badge-ghost whitespace-nowrap">{{ $catLabel }}</span></td>
                                <td class="font-black tabular-nums-ltr {{ $amt >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                    <bdi dir="ltr">{{ $amt >= 0 ? '+' : '-' }}${{ number_format(abs($amt)) }}</bdi>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center py-6 text-base-content/70">هنوز تراکنشی ثبت نشده است.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
