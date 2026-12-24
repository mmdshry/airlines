<div class="max-w-[1400px] mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
    <!-- Top Dual-Theme Command Banner -->
    <div class="rounded-2xl bg-gradient-to-l from-base-100 via-base-100 to-amber-500/10 dark:from-slate-900 dark:via-slate-900 dark:to-amber-950/40 border border-base-300 dark:border-amber-400/25 p-5 sm:p-6 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4 shadow-md">
        <div class="space-y-1">
            <h1 class="text-xl sm:text-2xl font-black text-base-content">لابی مسابقات بین‌المللی هوانوردی</h1>
            <p class="text-xs sm:text-sm text-base-content/75 leading-relaxed">
                وارد مسابقات فعال خود شوید، به یک اتاق عمومی بپیوندید یا اتاق خصوصی بسازید و با دوستانتان رقابت کنید.
            </p>
        </div>

        <form wire:submit="joinByCode" novalidate class="w-full lg:w-auto space-y-1.5">
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                <label for="invite_code_input" class="sr-only">کد دعوت اتاق</label>
                <input wire:model="inviteCode" id="invite_code_input" type="text" placeholder="کد دعوت (مثلاً AB12CD)" maxlength="12"
                       class="input input-bordered bg-base-100 text-base-content uppercase w-full sm:w-52 min-h-[44px]" dir="ltr" />
                <button type="submit" wire:loading.attr="disabled" wire:target="joinByCode"
                        class="btn btn-warning text-slate-950 font-black min-h-[44px] shrink-0">
                    <span wire:loading.remove wire:target="joinByCode">ورود با کد</span>
                    <span wire:loading wire:target="joinByCode" class="loading loading-spinner loading-xs"></span>
                </button>
            </div>
            <x-input-error :messages="$errors->get('inviteCode')" />
        </form>
    </div>

    <!-- Quick Singleplayer Highlight Banner -->
    <div class="rounded-2xl bg-gradient-to-l from-sky-500/15 via-base-100 to-base-100 dark:from-sky-950/60 dark:via-slate-900 dark:to-slate-900 border border-sky-500/40 p-4 sm:p-5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 shadow-sm">
        <div class="space-y-1">
            <div class="flex items-center gap-2">
                <span class="badge badge-info badge-sm font-black">جدید</span>
                <h2 class="font-black text-base text-base-content">بازی تک‌نفره مقابل هوش مصنوعی انسان‌نما (Singleplayer)</h2>
            </div>
            <p class="text-xs text-base-content/75 leading-relaxed">
                بدون انتظار برای بازیکن دیگر! ۱ تا ۱۹ رقیب AI با ۵ تیپ شخصیتی و ۴ سطح سختی، مدت دقیقه‌ای، توقف/سرعت <bdi dir="ltr">1x–240x</bdi> و چت و مذاکره زنده انتخاب کنید.
            </p>
        </div>
        <a href="{{ route('singleplayer.setup') }}" wire:navigate class="btn btn-info font-black min-h-[44px] w-full sm:w-auto shrink-0">
            شروع بازی تک‌نفره با AI
        </a>
    </div>

    <!-- Dismissible Flight Academy & New Commander Missions Banner -->
    @php
        $academyProgress = auth()->check()
            ? app(\App\Services\OnboardingMissionService::class)->evaluate(auth()->user())
            : null;
        $lobbyAcademyUrl = \Illuminate\Support\Facades\Route::has('academy.index')
            ? route('academy.index')
            : url('/academy');
    @endphp
    <div
        x-data="{
            hidden: false,
            init() {
                try { this.hidden = localStorage.getItem('airlines_lobby_academy_banner_hidden') === '1'; } catch (_) {}
            },
            hide() {
                this.hidden = true;
                try { localStorage.setItem('airlines_lobby_academy_banner_hidden', '1'); } catch (_) {}
            }
        }"
        x-show="!hidden"
        class="rounded-2xl bg-gradient-to-l from-amber-500/12 via-base-100 to-base-100 dark:from-amber-950/35 dark:via-slate-900 dark:to-slate-900 border border-amber-500/40 p-4 sm:p-5 shadow-sm flex flex-col lg:flex-row lg:items-center justify-between gap-4"
    >
        <div class="space-y-2 flex-1 min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
                <span class="w-8 h-8 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shrink-0">
                    <x-icon name="academic-cap" class="w-4 h-4" />
                </span>
                <h2 class="font-black text-sm sm:text-base text-base-content">راهنمای جامع فرماندهان تازه‌کار تا استاد بزرگ</h2>
                <span class="badge badge-warning badge-sm text-slate-950 font-black">آکادمی ۱۲ فصلی + تور ۱۰ مأموریتی</span>
                @if($academyProgress)
                    <span class="badge badge-sm {{ $academyProgress['is_complete'] ? 'badge-success' : 'badge-ghost border border-amber-500/45 text-amber-700 dark:text-amber-400' }} font-black tabular-nums-ltr">
                        {{ $academyProgress['completed_count'] }}/{{ $academyProgress['total_count'] }} مأموریت
                    </span>
                @endif
            </div>
            <p class="text-xs text-base-content/75 leading-relaxed">
                از قوانین شطرنج، تفکیک مسافری/باری و محاسبه سوخت <bdi dir="ltr">ICAO</bdi> تا رادار <bdi dir="ltr">60fps</bdi>، ۱۳ فرمان <bdi dir="ltr">ATC</bdi>، اضطرارهای ۸گانه <bdi dir="ltr">MAYDAY</bdi> و شکست هوش مصنوعی <bdi dir="ltr">Grandmaster</bdi> را همراه با ۴ ماشین‌حساب زنده یاد بگیرید.
            </p>
            @if($academyProgress)
                <progress class="progress {{ $academyProgress['is_complete'] ? 'progress-success' : 'progress-warning' }} w-full max-w-md h-2 block"
                          value="{{ $academyProgress['completed_count'] }}" max="{{ $academyProgress['total_count'] }}"></progress>
            @endif
        </div>
        <div class="flex items-center gap-2 shrink-0 flex-wrap">
            <a href="{{ $lobbyAcademyUrl }}" wire:navigate class="btn btn-warning btn-sm text-slate-950 font-black min-h-[44px] gap-1.5 px-4">
                <x-icon name="book-open" class="w-4 h-4 shrink-0" />
                <span>ورود به آکادمی پرواز</span>
            </a>
            <button type="button" @click="hide()" aria-label="بستن بنر آکادمی"
                    class="btn btn-ghost btn-sm btn-circle min-h-[44px] min-w-[44px] text-base-content/70">
                <x-icon name="close" class="w-4 h-4" />
            </button>
        </div>
    </div>

    <div class="grid lg:grid-cols-12 gap-6">
        <!-- Main Column: My Matches + Public Matches + Create Room -->
        <div class="lg:col-span-8 space-y-6">
            <!-- My Active / Joined Matches -->
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
                <h2 class="font-black text-base flex items-center gap-2 text-base-content">
                    <x-icon name="plane" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                    <span>مسابقات من</span>
                </h2>

                @forelse($myAirlines as $my)
                    <div class="p-4 rounded-xl bg-base-200/70 border border-base-300 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-center gap-3 min-w-0">
                            <img src="{{ $my->logo_url }}" alt="{{ $my->name }}" class="w-11 h-11 object-contain bg-white rounded-xl p-1 border border-base-300 shrink-0" />
                            <div class="min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-black text-sm text-base-content">{{ $my->gameMatch->name }}</span>
                                    <span class="badge badge-sm {{ $my->gameMatch->status->badgeClass() }}">{{ $my->gameMatch->status->labelFa() }}</span>
                                </div>
                                <div class="text-xs text-base-content/75 mt-1 leading-relaxed">
                                    ایرلاین: <strong class="text-base-content">{{ $my->name }}</strong>
                                    ({{ $my->homeAirport?->airport?->city_fa }} — <span class="tabular-nums-ltr">{{ $my->homeAirport?->airport?->iata_code }}</span>)
                                    • رتبه <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr">#{{ $my->rank_cached }}</strong>
                                    • <bdi dir="ltr">Net Worth</bdi>: <strong class="tabular-nums-ltr text-amber-700 dark:text-amber-400">${{ number_format($my->net_worth_cached) }}</strong>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0 w-full sm:w-auto">
                            @if($my->gameMatch->status->value === 'lobby')
                                <a href="{{ route('matches.lobby', $my->gameMatch) }}" wire:navigate class="btn btn-sm btn-outline btn-warning w-full sm:w-auto min-h-[42px]">ورود به لابی اتاق</a>
                            @else
                                <a href="{{ route('match.dashboard', $my->gameMatch) }}" wire:navigate class="btn btn-sm btn-warning text-slate-950 font-black w-full sm:w-auto min-h-[42px]">ورود به رادار زنده</a>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="text-sm text-base-content/65 py-6 text-center bg-base-200/50 rounded-xl">
                        شما هنوز در هیچ مسابقه‌ای عضو نیستید. از اتاق‌های زیر وارد شوید یا اتاق جدید بسازید!
                    </div>
                @endforelse
            </div>

            <!-- Open Public Scheduled Rooms -->
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
                <h2 class="font-black text-base flex items-center gap-2 text-base-content">
                    <x-icon name="globe" class="w-5 h-5 text-sky-700 dark:text-cyan-400" />
                    <span>مسابقات عمومی در حال ثبت‌نام</span>
                </h2>
                <div class="grid sm:grid-cols-2 gap-3">
                    @forelse($openMatches as $open)
                        <div class="p-4 rounded-xl bg-base-200/70 border border-base-300 flex flex-col justify-between gap-3">
                            <div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-bold text-sm text-base-content">{{ $open->name }}</span>
                                    <span class="badge badge-warning badge-xs text-slate-950 font-bold">{{ $open->duration_days }} روزه</span>
                                </div>
                                <div class="text-xs text-base-content/70 mt-1.5">
                                    بازیکنان: <strong class="tabular-nums-ltr text-base-content">{{ $open->airlines_count }} / {{ $open->max_players }}</strong>
                                    • سرمایه شروع: <strong class="tabular-nums-ltr text-emerald-700 dark:text-emerald-400">${{ number_format($open->starting_cash) }}</strong>
                                </div>
                                <div class="text-[11px] text-base-content/65 mt-1">کد اتاق: <code class="px-1.5 py-0.5 rounded bg-base-300/70 text-amber-700 dark:text-amber-400 font-mono" dir="ltr">{{ $open->invite_code }}</code></div>
                            </div>
                            <a href="{{ route('matches.lobby', $open) }}" wire:navigate class="btn btn-sm btn-primary btn-block min-h-[42px]">انتخاب کشور و ورود به لابی</a>
                        </div>
                    @empty
                        <div class="col-span-full text-xs text-base-content/65 py-6 text-center bg-base-200/40 rounded-xl">
                            در حال حاضر مسابقه عمومی در انتظار شروع وجود ندارد.
                        </div>
                    @endforelse
                </div>
            </div>

            <!-- Create New Room Form -->
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-4">
                <h2 class="font-black text-base flex items-center gap-2 text-base-content">
                    <x-icon name="building" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                    <span>ساخت اتاق مسابقه جدید</span>
                </h2>
                <form wire:submit="createRoom" novalidate class="grid sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <label for="new_match_name" class="form-label">نام مسابقه / لیگ</label>
                        <input wire:model="newName" id="new_match_name" type="text" required placeholder="مثلاً: لیگ قهرمانان آسمان — جام زمستان"
                               class="input input-bordered w-full bg-base-100 min-h-[44px]" />
                        <x-input-error :messages="$errors->get('newName')" />
                    </div>

                    <div>
                        <label for="new_match_type" class="form-label">نوع اتاق</label>
                        <select wire:model="newType" id="new_match_type" class="select select-bordered w-full bg-base-100 min-h-[44px]">
                            <option value="private">اتاق خصوصی (با کد دعوت)</option>
                            <option value="public_scheduled">مسابقه عمومی (قابل مشاهده در لابی)</option>
                        </select>
                        <x-input-error :messages="$errors->get('newType')" />
                    </div>

                    <div>
                        <label for="new_match_duration" class="form-label">طول مسابقه (سرعت ۶۰x — هر ۴ فصل)</label>
                        <select wire:model="newDurationDays" id="new_match_duration" class="select select-bordered w-full bg-base-100 min-h-[44px]">
                            <option value="2">۲ روز واقعی (۱۲۰ روز بازی — سریع)</option>
                            <option value="4">۴ روز واقعی (۲۴۰ روز بازی — استاندارد)</option>
                            <option value="7">۷ روز واقعی (۴۲۰ روز بازی — کامل فصلی)</option>
                        </select>
                        <x-input-error :messages="$errors->get('newDurationDays')" />
                    </div>

                    <div>
                        <label for="new_match_max_players" class="form-label">حداکثر تعداد بازیکن (۲ تا ۲۰)</label>
                        <input wire:model="newMaxPlayers" id="new_match_max_players" type="number" min="2" max="20"
                               class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('newMaxPlayers')" />
                    </div>

                    <div class="flex items-end">
                        <button type="submit" wire:loading.attr="disabled" wire:target="createRoom"
                                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
                            <span wire:loading.remove wire:target="createRoom">ساخت اتاق و انتخاب کشور</span>
                            <span wire:loading wire:target="createRoom" class="inline-flex items-center gap-2">
                                <span class="loading loading-spinner loading-xs"></span>
                                در حال ساخت اتاق...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Side Column: Global ELO Leaderboard -->
        <div class="lg:col-span-4 space-y-4">
            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-black text-base flex items-center gap-2 text-base-content">
                        <x-icon name="trophy" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                        <span>برترین فرماندهان جهانی</span>
                    </h2>
                    <span class="badge badge-warning badge-sm text-slate-950 font-black">ELO</span>
                </div>

                <div class="space-y-2">
                    @forelse($topPlayers as $idx => $player)
                        <div class="flex items-center justify-between gap-2 p-2.5 rounded-xl {{ $player->id === auth()->id() ? 'bg-amber-500/15 border border-amber-500/40' : 'bg-base-200/60' }}">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-black shrink-0 {{ $idx === 0 ? 'bg-amber-400 text-slate-950' : 'bg-base-300 text-base-content' }}">{{ $idx + 1 }}</span>
                                <div class="min-w-0">
                                    <div class="font-bold text-xs text-base-content truncate">{{ $player->name }}</div>
                                    <div class="text-[10px] text-base-content/60">{{ $player->matches_won }} قهرمانی از {{ $player->matches_played }} مسابقه</div>
                                </div>
                            </div>
                            <div class="font-black text-xs text-amber-700 dark:text-amber-400 tabular-nums-ltr shrink-0">ELO {{ $player->elo_rating }}</div>
                        </div>
                    @empty
                        <div class="text-xs text-base-content/60 py-6 text-center">هنوز بازیکنی ثبت نشده است.</div>
                    @endforelse
                </div>
            </div>

            <div class="bg-base-100 rounded-2xl border border-base-300 p-5 shadow-sm text-xs space-y-2 text-base-content/80 leading-relaxed">
                <div class="font-black text-sm text-base-content flex items-center gap-1.5">
                    <x-icon name="scale" class="w-4 h-4 text-amber-700 dark:text-amber-400" />
                    <span>بسته شروع ۱۰۰٪ متقارن (قانون شطرنج)</span>
                </div>
                <p>• تمام کشورها با اقتصاد پایه ۱۰۰٪ برابر شروع می‌کنند.</p>
                <p>• سرمایه اولیه: <strong class="text-emerald-700 dark:text-emerald-400 tabular-nums-ltr">${{ number_format((int) config('game.starting_cash', 50_000_000)) }}</strong></p>
                <p>• ناوگان پایه: <strong>۱ فروند <bdi dir="ltr">Boeing 737-700</bdi></strong> (بُرد ۶٬۵۰۰ کیلومتر)</p>
                <p>• فرودگاه سطح ۱ در تمام ۴ ماژول (۶ اسلات آزاد)</p>
                <p>• فرودگاه‌های بدون بازیکن با تعرفه دولتی بی‌طرف فعال می‌مانند.</p>
            </div>
        </div>
    </div>
</div>
