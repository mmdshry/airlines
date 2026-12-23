@props(['analytics'])

<div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-4">
    <div class="flex items-center justify-between flex-wrap gap-2">
        <h2 class="font-black text-base text-base-content flex items-center gap-2">
            <x-icon name="chart" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
            <span>آنالیز سودآوری مسیرها، تفکیک درآمد و سهم بازار مجزای مسافر/بار</span>
        </h2>
        <div class="flex items-center gap-1.5 flex-wrap text-xs">
            <span class="badge badge-info badge-sm tabular-nums-ltr font-bold">{{ $analytics['pax_flights_count'] ?? 0 }} پرواز مسافری</span>
            <span class="badge badge-warning text-slate-950 badge-sm tabular-nums-ltr font-bold">{{ $analytics['cargo_flights_count'] ?? 0 }} پرواز باری</span>
            <span class="badge badge-ghost badge-sm tabular-nums-ltr">{{ $analytics['total_landed_flights'] }} کل</span>
        </div>
    </div>

    @if($analytics['total_landed_flights'] === 0)
        <div class="text-center py-8 text-xs text-base-content/65 bg-base-200/40 rounded-xl">
            با فرود آمدن اولین پروازهای ایرلاین شما، آمار دقیق سودآوری، درآمد تفکیک‌شده (مسافری، VIP و باری) و سهم بازار مجزای مسافر و بار هر مسیر نمایش داده می‌شود.
        </div>
    @else
        <!-- Summary Analytics KPI Strip + Split Revenues -->
        <div class="grid grid-cols-2 lg:grid-cols-6 gap-3 text-xs">
            <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/70">
                <div class="text-[11px] text-base-content/65">اشغال مسافری</div>
                <div class="text-lg font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr mt-0.5">{{ $analytics['avg_pax_load_pct'] }}%</div>
                <progress class="progress progress-info w-full h-1.5 mt-1" value="{{ $analytics['avg_pax_load_pct'] }}" max="100"></progress>
            </div>
            <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/70">
                <div class="text-[11px] text-base-content/65">اشغال باری (CARGO)</div>
                <div class="text-lg font-black text-orange-700 dark:text-orange-400 tabular-nums-ltr mt-0.5">{{ $analytics['avg_cargo_load_pct'] }}%</div>
                <progress class="progress progress-warning w-full h-1.5 mt-1" value="{{ $analytics['avg_cargo_load_pct'] }}" max="100"></progress>
            </div>
            <div class="p-3 rounded-xl bg-sky-500/10 border border-sky-500/30">
                <div class="text-[11px] text-sky-700 dark:text-cyan-400 font-bold">درآمد مسافری / VIP</div>
                <div class="text-base font-black text-base-content tabular-nums-ltr mt-0.5">${{ number_format(($analytics['total_passenger_revenue'] ?? 0) + ($analytics['total_vip_revenue'] ?? 0)) }}</div>
                <div class="text-[10px] text-base-content/65 tabular-nums-ltr">VIP: ${{ number_format($analytics['total_vip_revenue'] ?? 0) }}</div>
            </div>
            <div class="p-3 rounded-xl bg-orange-500/10 border border-orange-500/30">
                <div class="text-[11px] text-orange-700 dark:text-orange-400 font-bold">درآمد باری (CARGO)</div>
                <div class="text-base font-black text-base-content tabular-nums-ltr mt-0.5">${{ number_format($analytics['total_cargo_revenue'] ?? 0) }}</div>
                <div class="text-[10px] text-base-content/65">ناوگان باری و P2F</div>
            </div>
            <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/70">
                <div class="text-[11px] text-base-content/65">سود خالص کل پروازها</div>
                <div class="text-base font-black tabular-nums-ltr mt-0.5 {{ $analytics['total_net_profit'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                    {{ $analytics['total_net_profit'] >= 0 ? '+' : '-' }}${{ number_format(abs($analytics['total_net_profit'])) }}
                </div>
                <div class="text-[10px] text-base-content/60">ناخالص: <span class="tabular-nums-ltr">${{ number_format($analytics['total_gross_revenue']) }}</span></div>
            </div>
            <div class="p-3 rounded-xl bg-base-200/70 border border-base-300/70">
                <div class="text-[11px] text-base-content/65">سودده‌ترین کریدور</div>
                @if($analytics['best_route'])
                    <div class="route-code-ltr text-base font-black text-amber-700 dark:text-amber-400 mt-0.5">
                        <span>{{ $analytics['best_route']['iata_a'] }}</span>
                        <span>↔</span>
                        <span>{{ $analytics['best_route']['iata_b'] }}</span>
                    </div>
                    <div class="text-[10px] text-base-content/65">ROI: <strong class="tabular-nums-ltr">{{ $analytics['best_route']['roi_pct'] }}%</strong></div>
                @else
                    <div class="text-base font-black text-base-content/50 mt-0.5">—</div>
                @endif
            </div>
        </div>

        <!-- Mobile Bento Cards -->
        <div class="md:hidden space-y-2.5 text-xs">
            @foreach($analytics['routes'] as $r)
                @php
                    $rMode = $r['route_mode'] ?? 'passenger';
                @endphp
                <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="route-code-ltr font-black text-sm text-base-content">
                                    <span>{{ $r['iata_a'] }}</span>
                                    <span>↔</span>
                                    <span>{{ $r['iata_b'] }}</span>
                                </span>
                                <span class="badge badge-xs font-bold {{ $rMode === 'cargo' ? 'badge-warning text-slate-950' : ($rMode === 'dual' ? 'badge-secondary' : 'badge-info') }}">
                                    {{ $rMode === 'cargo' ? 'باری' : ($rMode === 'dual' ? 'مسافری+باری' : 'مسافری') }}
                                </span>
                            </div>
                            <div class="text-[11px] text-base-content/65">{{ $r['city_a'] }} ↔ {{ $r['city_b'] }} • {{ $r['flights_count'] }} پرواز</div>
                        </div>
                        <div class="text-end shrink-0">
                            <div class="font-black text-sm tabular-nums-ltr {{ $r['total_net_profit'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                {{ $r['total_net_profit'] >= 0 ? '+' : '-' }}${{ number_format(abs($r['total_net_profit'])) }}
                            </div>
                            <div class="text-[10px] font-bold text-amber-700 dark:text-amber-400 tabular-nums-ltr">ROI {{ $r['roi_pct'] }}%</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-1.5 bg-base-100 rounded-lg p-2 border border-base-300/60 text-center text-[11px]">
                        <div>
                            <div class="text-[10px] text-base-content/60">سهم بازار مسافر / اشغال</div>
                            <div class="font-bold text-sky-700 dark:text-cyan-400 tabular-nums-ltr">{{ $r['pax_market_share_pct'] ?? 0 }}% • {{ $r['pax_load_pct'] }}%</div>
                            <div class="text-[10px] text-base-content/70 tabular-nums-ltr">${{ number_format(($r['passenger_revenue'] ?? 0) + ($r['vip_revenue'] ?? 0)) }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/60">سهم بازار بار / اشغال</div>
                            <div class="font-bold text-orange-700 dark:text-orange-400 tabular-nums-ltr">{{ $r['cargo_market_share_pct'] ?? 0 }}% • {{ $r['cargo_load_pct'] }}%</div>
                            <div class="text-[10px] text-base-content/70 tabular-nums-ltr">${{ number_format($r['cargo_revenue'] ?? 0) }}</div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <!-- Desktop Table -->
        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="آنالیز سودآوری مسیرها">
            <table class="table table-xs w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>کریدور مسیر</th>
                        <th>پرواز (مسافر/بار)</th>
                        <th>اشغال و سهم بازار مسافر</th>
                        <th>اشغال و سهم بازار بار</th>
                        <th>درآمد مسافر/VIP</th>
                        <th>درآمد باری</th>
                        <th>بازدهی (ROI)</th>
                        <th>سود خالص کل</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($analytics['routes'] as $r)
                        @php
                            $rMode = $r['route_mode'] ?? 'passenger';
                        @endphp
                        <tr>
                            <td>
                                <div class="flex items-center gap-1.5">
                                    <span class="route-code-ltr font-black text-base-content">
                                        <span>{{ $r['iata_a'] }}</span>
                                        <span>↔</span>
                                        <span>{{ $r['iata_b'] }}</span>
                                    </span>
                                    <span class="badge badge-xs {{ $rMode === 'cargo' ? 'badge-warning text-slate-950' : ($rMode === 'dual' ? 'badge-secondary' : 'badge-info') }}">
                                        {{ $rMode === 'cargo' ? 'CARGO' : ($rMode === 'dual' ? 'دوگانه' : 'مسافری') }}
                                    </span>
                                </div>
                                <span class="block text-[10px] text-base-content/65">{{ $r['city_a'] }} ↔ {{ $r['city_b'] }}</span>
                            </td>
                            <td class="tabular-nums-ltr font-bold">
                                {{ $r['flights_count'] }}
                                <span class="block text-[10px] font-normal text-base-content/60">{{ $r['pax_flights_count'] ?? 0 }}P / {{ $r['cargo_flights_count'] ?? 0 }}C</span>
                            </td>
                            <td>
                                @if(($r['pax_flights_count'] ?? 0) > 0)
                                    <div class="flex items-center gap-1.5">
                                        <progress class="progress progress-info w-12 h-1.5" value="{{ $r['pax_load_pct'] }}" max="100"></progress>
                                        <span class="tabular-nums-ltr font-bold">{{ $r['pax_load_pct'] }}%</span>
                                    </div>
                                    <div class="text-[10px] text-sky-700 dark:text-cyan-400 font-bold tabular-nums-ltr">سهم بازار مسافر: {{ $r['pax_market_share_pct'] ?? 0 }}%</div>
                                @else
                                    <span class="text-base-content/40">—</span>
                                @endif
                            </td>
                            <td>
                                @if(($r['cargo_flights_count'] ?? 0) > 0)
                                    <div class="flex items-center gap-1.5">
                                        <progress class="progress progress-warning w-12 h-1.5" value="{{ $r['cargo_load_pct'] }}" max="100"></progress>
                                        <span class="tabular-nums-ltr font-bold">{{ $r['cargo_load_pct'] }}%</span>
                                    </div>
                                    <div class="text-[10px] text-orange-700 dark:text-orange-400 font-bold tabular-nums-ltr">سهم بازار بار: {{ $r['cargo_market_share_pct'] ?? 0 }}%</div>
                                @else
                                    <span class="text-base-content/40">—</span>
                                @endif
                            </td>
                            <td class="tabular-nums-ltr">
                                <strong class="text-sky-700 dark:text-cyan-400">${{ number_format(($r['passenger_revenue'] ?? 0) + ($r['vip_revenue'] ?? 0)) }}</strong>
                                @if(($r['vip_revenue'] ?? 0) > 0)
                                    <span class="block text-[10px] text-purple-700 dark:text-purple-400">VIP: ${{ number_format($r['vip_revenue']) }}</span>
                                @endif
                            </td>
                            <td class="tabular-nums-ltr font-bold text-orange-700 dark:text-orange-400">
                                ${{ number_format($r['cargo_revenue'] ?? 0) }}
                            </td>
                            <td>
                                <span class="badge badge-xs font-black tabular-nums-ltr {{ $r['roi_pct'] >= 20 ? 'badge-success' : ($r['roi_pct'] >= 0 ? 'badge-warning text-slate-950' : 'badge-error') }}">
                                    {{ $r['roi_pct'] }}%
                                </span>
                            </td>
                            <td class="font-black tabular-nums-ltr {{ $r['total_net_profit'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                {{ $r['total_net_profit'] >= 0 ? '+' : '-' }}${{ number_format(abs($r['total_net_profit'])) }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
