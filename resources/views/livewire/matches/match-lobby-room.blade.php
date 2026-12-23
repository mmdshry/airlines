<div class="max-w-[1400px] mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6" wire:poll.8s>
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="space-y-1.5 min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
                <h1 class="text-lg sm:text-xl font-black text-base-content">{{ $match->name }}</h1>
                <span class="badge {{ $match->status->badgeClass() }}">{{ $match->status->labelFa() }}</span>
                <button type="button"
                        x-data
                        @click="navigator.clipboard?.writeText(@js($match->invite_code)); window.dispatchEvent(new CustomEvent('game-toast', { detail: { type: 'success', message: 'کد دعوت اتاق در حافظه کپی شد.' } }));"
                        class="badge badge-outline gap-1.5 py-3 px-2.5 cursor-pointer hover:border-amber-500 transition"
                        title="کپی کد دعوت">
                    <span>کد دعوت:</span>
                    <strong class="text-amber-700 dark:text-amber-400 tabular-nums-ltr font-mono">{{ $match->invite_code }}</strong>
                    <x-icon name="copy" class="w-3.5 h-3.5 opacity-70" />
                </button>
            </div>
            <p class="text-xs text-base-content/70 leading-relaxed">
                طول مسابقه: {{ $match->duration_days }} روز واقعی • سرعت ۶۰x • سرمایه اولیه:
                <strong class="tabular-nums-ltr text-emerald-700 dark:text-emerald-400">${{ number_format($match->starting_cash) }}</strong>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if($match->status->value !== 'lobby' && $myAirline)
                <a href="{{ route('match.dashboard', $match) }}" wire:navigate class="btn btn-warning text-slate-950 font-black min-h-[44px] flex-1 sm:flex-none">
                    ورود به رادار زنده مسابقه
                </a>
            @elseif($canStart)
                <button type="button" wire:click="startNow"
                        wire:confirm="مسابقه به صورت رسمی شروع شود؟ پس از شروع امکان تغییر کشور وجود نخواهد داشت."
                        wire:loading.attr="disabled" wire:target="startNow"
                        class="btn btn-success font-black min-h-[44px] flex-1 sm:flex-none">
                    <span wire:loading.remove wire:target="startNow">شروع رسمی مسابقه</span>
                    <span wire:loading wire:target="startNow" class="loading loading-spinner loading-xs"></span>
                </button>
            @endif
            <a href="{{ route('matches.index') }}" wire:navigate class="btn btn-ghost border border-base-300 min-h-[44px]">
                بازگشت به لابی
            </a>
        </div>
    </div>

    @if(! $myAirline && $match->status->value === 'lobby')
        <div class="bg-base-100 rounded-2xl border border-amber-500/40 p-4 sm:p-5 shadow-sm space-y-4">
            <div class="space-y-1">
                <h2 class="font-black text-base text-base-content">انتخاب کشور، فرودگاه و ایرلاین شما (شروع ۱۰۰٪ متقارن)</h2>
                <p class="text-xs text-base-content/70">روی یکی از کشورهای آزاد کلیک کنید، سپس نام دلخواه ایرلاین خود را بنویسید و به مسابقه بپیوندید.</p>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-2.5 sm:gap-3">
                @foreach($matchAirports as $ma)
                    @php $taken = $ma->owner_airline_id !== null; @endphp
                    <button
                        type="button"
                        @disabled($taken)
                        wire:click="selectCountry({{ $ma->airport_id }})"
                        class="text-start p-3 sm:p-3.5 rounded-xl border transition min-w-0 {{ $taken ? 'opacity-55 bg-base-200 border-base-300 cursor-not-allowed' : ($selectedAirportId === $ma->airport_id ? 'bg-amber-500/15 border-amber-500 ring-2 ring-amber-500/40' : 'bg-base-200/60 border-base-300 hover:border-amber-500/60 cursor-pointer') }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <img src="{{ asset($ma->airport->default_airline_logo) }}" alt="{{ $ma->airport->default_airline_name }}" class="w-8 h-8 sm:w-9 sm:h-9 object-contain bg-white rounded-lg p-1 border border-base-300 shrink-0" />
                            <span class="badge badge-sm font-black tabular-nums-ltr {{ $taken ? 'badge-neutral' : 'badge-warning text-slate-950' }}">{{ $ma->airport->iata_code }}</span>
                        </div>
                        <div class="font-black text-xs sm:text-sm text-base-content mt-2 truncate">{{ $ma->airport->country_fa }}</div>
                        <div class="text-[11px] text-base-content/70 truncate">{{ $ma->airport->city_fa }} • {{ $ma->airport->default_airline_name }}</div>
                        @if($taken)
                            <div class="text-[10px] font-semibold text-red-700 dark:text-rose-400 mt-1 truncate">توسط {{ $ma->ownerAirline->user->name }}</div>
                        @else
                            <div class="text-[10px] font-semibold text-emerald-700 dark:text-emerald-400 mt-1">آزاد برای انتخاب</div>
                        @endif
                    </button>
                @endforeach
            </div>

            <x-input-error :messages="$errors->get('selectedAirportId')" />

            <div class="flex flex-col sm:flex-row items-stretch sm:items-end gap-3 pt-3 border-t border-base-300">
                <div class="flex-1 min-w-0">
                    <label for="custom_airline_name" class="form-label">
                        نام دلخواه ایرلاین (اختیاری — در صورت خالی ماندن، نام رسمی کشور ثبت می‌شود)
                    </label>
                    <input wire:model="customAirlineName" id="custom_airline_name" type="text" maxlength="80"
                           placeholder="مثلاً: پرشیا اسکای ایرلاینز"
                           class="input input-bordered w-full bg-base-100 min-h-[44px]" />
                    <x-input-error :messages="$errors->get('customAirlineName')" />
                </div>
                <button type="button" wire:click="join" wire:loading.attr="disabled" wire:target="join"
                        class="btn btn-warning text-slate-950 font-black min-h-[44px] sm:px-6 shrink-0">
                    <span wire:loading.remove wire:target="join">تأیید و پیوستن به مسابقه</span>
                    <span wire:loading wire:target="join" class="inline-flex items-center gap-2">
                        <span class="loading loading-spinner loading-xs"></span>
                        در حال ثبت...
                    </span>
                </button>
            </div>
        </div>
    @endif

    <!-- Joined Players List -->
    <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-3">
        <h2 class="font-black text-base text-base-content">
            فرماندهان حاضر در این اتاق ({{ $matchAirports->whereNotNull('owner_airline_id')->count() }} / {{ $match->max_players }})
        </h2>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
            @forelse($matchAirports->whereNotNull('owner_airline_id') as $ma)
                <div class="p-3.5 rounded-xl bg-base-200/70 border border-base-300 flex items-center gap-3 min-w-0">
                    <img src="{{ $ma->ownerAirline->logo_url }}" alt="{{ $ma->ownerAirline->name }}" class="w-10 h-10 object-contain bg-white rounded-lg p-1 border border-base-300 shrink-0" />
                    <div class="min-w-0">
                        <div class="font-bold text-sm text-base-content truncate">{{ $ma->ownerAirline->name }}</div>
                        <div class="text-xs text-base-content/70 truncate">
                            {{ $ma->airport->country_fa }} (<span class="tabular-nums-ltr">{{ $ma->airport->iata_code }}</span>) • {{ $ma->ownerAirline->user->name }}
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-span-full text-xs text-base-content/65 py-6 text-center bg-base-200/40 rounded-xl">
                    هنوز فرمانده‌ای وارد این اتاق نشده است. اولین نفر باشید!
                </div>
            @endforelse
        </div>
    </div>
</div>
