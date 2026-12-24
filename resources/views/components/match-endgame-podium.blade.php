@props(['match', 'airline', 'summary'])

@php
    $podium = $summary['podium'];
    $standings = $summary['standings'];
    $awards = $summary['awards'];
    $champion = $podium->first();
@endphp

<div class="space-y-5">
    <!-- Victory Hero Banner -->
    <div class="rounded-3xl bg-gradient-to-l from-amber-500/20 via-base-100 to-base-100 dark:from-amber-500/20 dark:via-slate-900 dark:to-slate-900 border border-amber-500/45 p-6 sm:p-8 shadow-xl">
        <div class="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-5">
            <div class="space-y-2">
                <span class="badge badge-warning text-slate-950 font-black py-3 px-3 gap-1.5">
                    <x-icon name="trophy" class="w-4 h-4" />
                    <span>پایان رسمی مسابقه و تالار قهرمانان</span>
                </span>
                <h1 class="text-2xl sm:text-3xl font-black text-base-content">{{ $match->name }}</h1>
                @if($champion)
                    <p class="text-sm text-base-content/75 leading-relaxed">
                        قهرمان مسابقه: <strong class="text-amber-700 dark:text-amber-400">{{ $champion->name }}</strong>
                        ({{ $champion->user->name }}) با ارزش خالص نهایی
                        <strong class="tabular-nums-ltr text-emerald-700 dark:text-emerald-400">${{ number_format($champion->net_worth_cached) }}</strong>
                    </p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2.5 w-full lg:w-auto">
                <a href="{{ route('match.finance', $match) }}" wire:navigate class="btn btn-outline border-base-300 min-h-[44px] flex-1 lg:flex-none">
                    آمار و دفتر کل مالی
                </a>
                <a href="{{ route('matches.index') }}" wire:navigate class="btn btn-warning text-slate-950 font-black min-h-[44px] flex-1 lg:flex-none">
                    بازگشت به لابی و مسابقه جدید
                </a>
            </div>
        </div>
    </div>

    <!-- Top-3 Podium Cards -->
    <div class="grid md:grid-cols-3 gap-4">
        @foreach($podium as $idx => $row)
            @php
                $medalColors = [
                    0 => 'border-amber-500 bg-amber-500/10',
                    1 => 'border-slate-400/60 bg-base-100',
                    2 => 'border-orange-500/50 bg-base-100',
                ];
                $rankBadge = [
                    0 => 'bg-amber-400 text-slate-950',
                    1 => 'bg-slate-300 text-slate-950',
                    2 => 'bg-orange-400 text-slate-950',
                ];
                $delta = $row->elo_delta;
            @endphp
            <div class="rounded-2xl border-2 p-5 shadow-md space-y-3 {{ $medalColors[$idx] ?? 'border-base-300 bg-base-100' }}">
                <div class="flex items-center justify-between gap-2">
                    <span class="px-3 py-1 rounded-full text-xs font-black {{ $rankBadge[$idx] ?? 'bg-base-300' }}">
                        مقام {{ $idx + 1 }}
                    </span>
                    @if($delta !== null)
                        <span class="badge badge-sm font-black tabular-nums-ltr {{ $delta >= 0 ? 'badge-success' : 'badge-error' }}">
                            ELO {{ $delta >= 0 ? '+' : '' }}{{ $delta }}
                        </span>
                    @endif
                </div>

                <div class="flex items-center gap-3">
                    <img src="{{ $row->logo_url }}" alt="{{ $row->name }}" class="w-12 h-12 object-contain bg-white rounded-xl p-1 border border-base-300 shrink-0" />
                    <div class="min-w-0">
                        <div class="font-black text-base text-base-content truncate flex items-center gap-1.5 flex-wrap">
                            <span>{{ $row->name }}</span>
                            <x-ai-badge :airline="$row" compact />
                        </div>
                        <div class="text-xs text-base-content/70 truncate">{{ $row->user->name }} • {{ $row->homeAirport?->airport?->country_fa }}</div>
                    </div>
                </div>

                <div class="pt-2 border-t border-base-300 flex items-center justify-between text-xs">
                    <span class="text-base-content/70">ارزش خالص نهایی</span>
                    <strong class="text-lg font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($row->net_worth_cached) }}</bdi></strong>
                </div>
            </div>
        @endforeach
    </div>

    <!-- 4 Strategic Awards -->
    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
        @foreach($awards as $award)
            <div class="bg-base-100 rounded-2xl border border-base-300 p-4 shadow-sm space-y-2.5 text-xs">
                <div class="flex items-center gap-2 text-amber-700 dark:text-amber-400 font-black">
                    <span class="w-8 h-8 rounded-xl bg-amber-500/15 flex items-center justify-center shrink-0">
                        <x-icon :name="$award['icon']" class="w-4 h-4" />
                    </span>
                    <span>{{ $award['title_fa'] }}</span>
                </div>
                @if($award['airline'])
                    <div class="flex items-center gap-2.5">
                        <img src="{{ $award['airline']->logo_url }}" alt="{{ $award['airline']->name }}" class="w-8 h-8 object-contain bg-white rounded-lg p-0.5 border border-base-300 shrink-0" />
                        <div class="min-w-0">
                            <div class="font-black text-sm text-base-content truncate">{{ $award['airline']->name }}</div>
                            <div class="text-[11px] text-base-content/70 truncate">{{ $award['metric_fa'] }}</div>
                        </div>
                    </div>
                @else
                    <div class="text-base-content/70">—</div>
                @endif
            </div>
        @endforeach
    </div>

    <!-- Complete Final Standings & ELO Delta Report -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <div class="flex items-center justify-between flex-wrap gap-2">
            <h2 class="font-black text-base text-base-content">
                {{ $match->isSingleplayer() ? 'جدول نهایی رتبه‌بندی مسابقه تک‌نفره' : 'جدول نهایی رتبه‌بندی و تغییرات ELO' }}
            </h2>
            @if($match->isSingleplayer())
                <span class="badge badge-info badge-sm font-bold">ثبت‌شده در آمار اختصاصی تک‌نفره (بدون تغییر در ELO آنلاین)</span>
            @endif
        </div>

        <!-- Mobile Bento Cards -->
        <div class="md:hidden space-y-2.5">
            @foreach($standings as $row)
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
                                <div class="text-[11px] text-base-content/70 truncate">{{ $row->user->name }}</div>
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
                            <div class="font-bold truncate">
                                <bdi dir="ltr" class="tabular-nums-ltr">{{ $row->homeAirport?->airport?->iata_code }}</bdi>
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">ناوگان</div>
                            <div class="font-bold tabular-nums-ltr">{{ $row->operated_airplanes_count }} فروند</div>
                        </div>
                        <div>
                            <div class="text-[10px] text-base-content/70">ELO</div>
                            <div class="font-black tabular-nums-ltr">
                                @if($row->elo_delta !== null)
                                    <bdi dir="ltr" class="{{ $row->elo_delta >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                        {{ $row->elo_after ?? $row->user->elo_rating }} ({{ $row->elo_delta >= 0 ? '+' : '' }}{{ $row->elo_delta }})
                                    </bdi>
                                @else
                                    <bdi dir="ltr">{{ $row->user->elo_rating }}</bdi>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <!-- Desktop Table -->
        <div class="hidden md:block table-wrapper" tabindex="0" role="region" aria-label="نتایج نهایی مسابقه">
            <table class="table table-sm w-full text-xs">
                <thead class="bg-base-200">
                    <tr>
                        <th>رتبه</th>
                        <th>ایرلاین و فرمانده</th>
                        <th>فرودگاه</th>
                        <th>ناوگان</th>
                        <th>ارزش خالص نهایی</th>
                        <th>ELO قبلی → جدید</th>
                        <th>تغییر ELO</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($standings as $row)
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
                                        <div class="text-[10px] text-base-content/70">{{ $row->user->name }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>{{ $row->homeAirport?->airport?->city_fa }} (<bdi dir="ltr" class="tabular-nums-ltr">{{ $row->homeAirport?->airport?->iata_code }}</bdi>)</td>
                            <td class="tabular-nums-ltr">{{ $row->operated_airplanes_count }} فروند</td>
                            <td class="font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr"><bdi dir="ltr">${{ number_format($row->net_worth_cached) }}</bdi></td>
                            <td class="tabular-nums-ltr">
                                @if($row->elo_before !== null && $row->elo_after !== null)
                                    <bdi dir="ltr">{{ $row->elo_before }} → <strong>{{ $row->elo_after }}</strong></bdi>
                                @else
                                    <bdi dir="ltr">{{ $row->user->elo_rating }}</bdi>
                                @endif
                            </td>
                            <td>
                                @if($row->elo_delta !== null)
                                    <span class="font-black tabular-nums-ltr {{ $row->elo_delta >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-rose-400' }}">
                                        <bdi dir="ltr">{{ $row->elo_delta >= 0 ? '+' : '' }}{{ $row->elo_delta }}</bdi>
                                    </span>
                                @else
                                    <span class="text-base-content/70">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
