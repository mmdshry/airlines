<div class="max-w-[1400px] mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
    <!-- Hero Header -->
    <div class="rounded-2xl bg-gradient-to-l from-base-100 via-base-100 to-sky-500/15 dark:from-slate-900 dark:via-slate-900 dark:to-sky-950/50 border border-base-300 dark:border-sky-400/30 p-5 sm:p-6 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4 shadow-md">
        <div class="space-y-1.5">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-sky-500/15 text-sky-700 dark:text-cyan-400 text-xs font-black">
                <x-icon name="radar" class="w-4 h-4" />
                <span>حالت تک‌نفره (Singleplayer) — هوش مصنوعی ۱۰۰٪ آفلاین، اقتصاد واقعی هوانوردی</span>
            </div>
            <h1 class="text-xl sm:text-2xl font-black text-base-content">رقابت با مدیرعامل‌های هوش مصنوعی (۱ تا {{ $maxAi }} رقیب)</h1>
            <p class="text-xs sm:text-sm text-base-content/75 leading-relaxed max-w-3xl">
                سرمایه واقعی هوانوردی ($30M–$150M)، تفکیک کامل مسافری/VIP از باری (CARGO)، فیزیک پرواز و رادار ۶۰fps، و انتخاب سرعت شبیه‌سازی از <strong>1x واقعی تا 240x</strong>.
            </p>
        </div>

        <a href="{{ route('matches.index') }}" wire:navigate class="btn btn-ghost border border-base-300 min-h-[44px] shrink-0">
            بازگشت به لابی چندنفره
        </a>
    </div>

    <form wire:submit="startSingleplayer" novalidate class="space-y-6">
        <!-- Step 1: Choose Player's Country & Airport -->
        <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                    <h2 class="font-black text-base text-base-content">۱. انتخاب کشور، فرودگاه و نام ایرلاین شما</h2>
                    <p class="text-xs text-base-content/65">کشور مبدأ خود را انتخاب کنید؛ سایر کشورها بین رقبای AI و بازارهای بی‌طرف توزیع می‌شوند.</p>
                </div>
                <span class="badge badge-warning text-slate-950 font-black">{{ $airports->count() }} هاب جهانی + ۷۷ فرودگاه جایگزین</span>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-2.5 sm:gap-3">
                @foreach($airports as $ap)
                    <button
                        type="button"
                        wire:click="selectCountry({{ $ap->id }})"
                        class="text-start p-3 rounded-xl border transition min-w-0 cursor-pointer {{ $selectedAirportId === $ap->id ? 'bg-amber-500/15 border-amber-500 ring-2 ring-amber-500/40' : 'bg-base-200/60 border-base-300 hover:border-amber-500/50' }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <img src="{{ asset($ap->default_airline_logo) }}" alt="{{ $ap->default_airline_name }}" class="w-8 h-8 object-contain bg-white rounded-lg p-1 border border-base-300 shrink-0" />
                            <span class="badge badge-sm font-black tabular-nums-ltr {{ $selectedAirportId === $ap->id ? 'badge-warning text-slate-950' : 'badge-ghost' }}">{{ $ap->iata_code }}</span>
                        </div>
                        <div class="font-black text-xs sm:text-sm text-base-content mt-2 truncate">{{ $ap->country_fa }}</div>
                        <div class="text-[11px] text-base-content/70 truncate">{{ $ap->city_fa }} • باند {{ number_format((int) $ap->runway_length_m) }}m</div>
                    </button>
                @endforeach
            </div>
            <x-input-error :messages="$errors->get('selectedAirportId')" />

            <div class="grid sm:grid-cols-2 gap-3 pt-2 border-t border-base-300">
                <div>
                    <label for="sp_airline_name" class="form-label">نام دلخواه ایرلاین (اختیاری)</label>
                    <input wire:model="customAirlineName" id="sp_airline_name" type="text" maxlength="80"
                           placeholder="خالی بگذارید تا نام رسمی کشور ثبت شود"
                           class="input input-bordered w-full bg-base-100 min-h-[44px]" />
                    <x-input-error :messages="$errors->get('customAirlineName')" />
                </div>
                <div>
                    <label for="sp_match_title" class="form-label">عنوان مسابقه (اختیاری)</label>
                    <input wire:model="matchTitle" id="sp_match_title" type="text" maxlength="80"
                           placeholder="مثلاً: نبرد آسمان خاورمیانه"
                           class="input input-bordered w-full bg-base-100 min-h-[44px]" />
                    <x-input-error :messages="$errors->get('matchTitle')" />
                </div>
            </div>
        </div>

        <!-- Step 2: AI Opponents Count, Intelligence Level, Duration & Initial Speed (1x..240x) -->
        <div class="grid lg:grid-cols-12 gap-5">
            <div class="lg:col-span-7 bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-4">
                <h2 class="font-black text-base text-base-content">۲. تعداد و سطح فهم هوش مصنوعی ۱۰۰٪ آفلاین</h2>

                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label for="sp_ai_count" class="form-label mb-0">تعداد رقبای هوش مصنوعی در نقشه</label>
                        <span class="badge badge-warning text-slate-950 font-black tabular-nums-ltr">{{ $aiCount }} رقیب AI</span>
                    </div>
                    <input wire:model.live="aiCount" id="sp_ai_count" type="range" min="1" max="{{ $maxAi }}" class="range range-warning range-sm w-full" />
                    <div class="flex justify-between text-[10px] text-base-content/60 px-1 mt-1 tabular-nums-ltr">
                        <span>1 (دوئل)</span>
                        <span>5 (متعادل)</span>
                        <span>10 (شلوغ)</span>
                        <span>{{ $maxAi }} (کل جهان)</span>
                    </div>
                    <x-input-error :messages="$errors->get('aiCount')" />
                </div>

                <div class="space-y-2">
                    <div class="form-label">سطح سختی و استراتژی رقبا (بدون تقلب مالی)</div>
                    <div class="grid sm:grid-cols-2 gap-2.5">
                        @foreach($difficulties as $diff)
                            <button
                                type="button"
                                wire:click="$set('difficultyMode', '{{ $diff->value }}')"
                                class="text-start p-3 rounded-xl border transition cursor-pointer {{ $difficultyMode === $diff->value ? 'bg-amber-500/15 border-amber-500 ring-1 ring-amber-500' : 'bg-base-200/60 border-base-300 hover:border-amber-500/50' }}"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-black text-xs text-base-content">{{ $diff->labelFa() }}</span>
                                    <span class="badge badge-xs {{ $diff->badgeClass() }} font-bold">ELO {{ $diff->eloRange()[0] }}–{{ $diff->eloRange()[1] }}</span>
                                </div>
                                <p class="text-[11px] text-base-content/70 mt-1 leading-relaxed">{{ $diff->descriptionFa() }}</p>
                            </button>
                        @endforeach

                        <button
                            type="button"
                            wire:click="$set('difficultyMode', 'mixed')"
                            class="sm:col-span-2 text-start p-3 rounded-xl border transition cursor-pointer {{ $difficultyMode === 'mixed' ? 'bg-sky-500/15 border-sky-500 ring-1 ring-sky-500' : 'bg-base-200/60 border-base-300 hover:border-sky-500/50' }}"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-black text-xs text-sky-700 dark:text-cyan-400">ترکیبی واقعی (شبیه لابی آنلاین!)</span>
                                <span class="badge badge-xs badge-info font-bold">پیشنهادی</span>
                            </div>
                            <p class="text-[11px] text-base-content/70 mt-1 leading-relaxed">
                                ترکیبی طبیعی از بازیکنان مبتدی، حرفه‌ای، نخبه و استاد بزرگ در کنار هم—همه با مدیریت واقعی برج مراقبت و اضطرارها.
                            </p>
                        </button>
                    </div>
                    <x-input-error :messages="$errors->get('difficultyMode')" />
                </div>
            </div>

            <!-- Match Duration & Simulation Speed (1x..240x) -->
            <div class="lg:col-span-5 bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm flex flex-col justify-between gap-4">
                <div class="space-y-4">
                    <h2 class="font-black text-base text-base-content">۳. مدت‌زمان مسابقه و سرعت شبیه‌سازی (1x تا 240x)</h2>
                    <p class="text-xs text-base-content/70 leading-relaxed">
                        زمان‌های هوانوردی واقعی است و می‌توانید در هر لحظه از بازی سرعت را بین <strong>1x واقعی تا 240x</strong> تغییر دهید یا بازی را متوقف (Pause) کنید.
                    </p>

                    <div class="space-y-1.5">
                        <span class="form-label">سرعت اولیه شبیه‌سازی زمان</span>
                        <div class="grid grid-cols-3 gap-2">
                            @foreach($speedOptions as $opt)
                                @php
                                    $optM = (float) $opt['multiplier'];
                                    $activeSpd = abs((float) $initialSpeedMultiplier - $optM) <= 0.002;
                                @endphp
                                <button
                                    type="button"
                                    wire:click="setInitialSpeed({{ $optM }})"
                                    class="btn btn-sm min-h-[38px] tabular-nums-ltr {{ $activeSpd ? 'btn-info font-black' : 'btn-outline border-base-300 font-bold' }}"
                                >
                                    {{ $opt['label'] }}
                                </button>
                            @endforeach
                        </div>
                        <x-input-error :messages="$errors->get('initialSpeedMultiplier')" />
                    </div>

                    <div class="space-y-1.5">
                        <span class="form-label">مدت‌زمان کل مسابقه (دقیقه واقعی)</span>
                        <div class="grid grid-cols-3 sm:grid-cols-5 lg:grid-cols-3 gap-2">
                            @foreach($durationPresets as $mins)
                                <button
                                    type="button"
                                    wire:click="setDuration({{ $mins }})"
                                    class="btn btn-sm min-h-[40px] font-bold {{ (int) $durationMinutes === $mins ? 'btn-warning text-slate-950 font-black' : 'btn-outline border-base-300' }}"
                                >
                                    {{ $mins }} دقیقه
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <label for="sp_duration_minutes" class="form-label">یا مدت دلخواه (۱۰ تا ۱۴۴۰ دقیقه)</label>
                        <input wire:model="durationMinutes" id="sp_duration_minutes" type="number" min="10" max="1440"
                               class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('durationMinutes')" />
                    </div>
                </div>

                <div class="p-3.5 rounded-xl bg-base-200/80 border border-base-300 text-xs space-y-1.5 text-base-content/75">
                    <div class="font-black text-base-content">۵ پرسونای تفکیک‌شده AI در بازی:</div>
                    <p>• <strong>کوسه LCC</strong> (مسافری ارزان)، <strong>برند VIP</strong> (لوکس و جت VIP)، <strong>سلطان بار</strong> (خالص CARGO و P2F)، <strong>استاد هاب</strong> (اتحاد و ترانزیت) و <strong>دیپلمات تاجر</strong> (تنظیم تعرفه و مذاکره).</p>
                </div>
            </div>
        </div>

        <!-- Step 4: Real-World Starting Capital Presets ($30M / $55M / $100M / $150M + Custom) -->
        <div class="bg-base-100 rounded-2xl border border-base-300 p-4 sm:p-5 shadow-sm space-y-4">
            <div class="flex items-center justify-between flex-wrap gap-2">
                <h2 class="font-black text-base text-base-content">۴. سرمایه و ناوگان شروع واقعی ($30M تا $150M — کاملاً متقارن)</h2>
                <button type="button" wire:click="$set('startPreset', 'custom')"
                        class="btn btn-xs {{ $startPreset === 'custom' ? 'btn-info font-black' : 'btn-outline border-base-300' }} min-h-[34px]">
                    تنظیم سفارشی کامل
                </button>
            </div>

            <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                @foreach($presets as $key => $p)
                    <button
                        type="button"
                        wire:click="selectPreset('{{ $key }}')"
                        class="text-start p-4 rounded-xl border transition cursor-pointer space-y-1.5 {{ $startPreset === $key ? 'bg-amber-500/15 border-amber-500 ring-2 ring-amber-500/35' : 'bg-base-200/60 border-base-300 hover:border-amber-500/50' }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-black text-sm text-base-content">{{ $p['label_fa'] }}</span>
                            <span class="font-black text-xs text-emerald-700 dark:text-emerald-400 tabular-nums-ltr">${{ number_format($p['starting_cash']) }}</span>
                        </div>
                        <p class="text-[11px] text-base-content/70 leading-relaxed">{{ $p['desc_fa'] }}</p>
                        <div class="text-[10px] font-bold text-amber-700 dark:text-amber-400 pt-1">
                            فرودگاه سطح {{ $p['airport_level'] }} • {{ $fleetProfiles[$p['fleet_profile']]['label_fa'] ?? '' }}
                        </div>
                    </button>
                @endforeach
            </div>

            @if($startPreset === 'custom')
                <div class="grid sm:grid-cols-3 gap-4 p-4 rounded-xl bg-base-200/70 border border-info/40">
                    <div>
                        <label for="sp_custom_cash" class="form-label">سرمایه اولیه (<span class="tabular-nums-ltr">$5,000,000</span> تا <span class="tabular-nums-ltr">$500,000,000</span>)</label>
                        <input wire:model="customCash" id="sp_custom_cash" type="number" min="5000000" max="500000000" step="5000000"
                               class="input input-bordered w-full bg-base-100 min-h-[44px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('customCash')" />
                    </div>
                    <div>
                        <label for="sp_custom_fleet" class="form-label">ناوگان شروع</label>
                        <select wire:model="customFleetProfile" id="sp_custom_fleet" class="select select-bordered w-full bg-base-100 min-h-[44px]">
                            @foreach($fleetProfiles as $fKey => $fp)
                                <option value="{{ $fKey }}">{{ $fp['label_fa'] }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('customFleetProfile')" />
                    </div>
                    <div>
                        <label for="sp_custom_airport" class="form-label">سطح اولیه ۴ ماژول فرودگاه</label>
                        <select wire:model="customAirportLevel" id="sp_custom_airport" class="select select-bordered w-full bg-base-100 min-h-[44px]">
                            <option value="1">سطح ۱ (ILS CAT I — ۶ اسلات)</option>
                            <option value="2">سطح ۲ (باند موازی + ILS CAT II + P2F)</option>
                            <option value="3">سطح ۳ (ILS CAT IIIa — ۲۰ اسلات)</option>
                            <option value="4">سطح ۴ (سوپرهاب CAT IIIc — ۳۲ اسلات)</option>
                        </select>
                        <x-input-error :messages="$errors->get('customAirportLevel')" />
                    </div>
                </div>
            @endif
        </div>

        <!-- Launch CTA -->
        <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-4 bg-base-100 rounded-2xl border border-amber-500/45 p-5 shadow-lg">
            <div class="text-xs text-base-content/75 space-y-0.5">
                <div class="font-black text-sm text-base-content">آماده پرواز هستید؟</div>
                <div>اتاق تک‌نفره با <strong>{{ $aiCount }} رقیب AI آفلاین</strong> به مدت <strong>{{ $durationMinutes }} دقیقه</strong> فوراً شروع می‌شود.</div>
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="startSingleplayer"
                    class="btn btn-warning btn-lg text-slate-950 font-black min-h-[52px] px-8 shadow-lg shadow-amber-500/20">
                <span wire:loading.remove wire:target="startSingleplayer" class="inline-flex items-center gap-2">
                    <x-icon name="plane" class="w-5 h-5" />
                    <span>شروع فوری بازی تک‌نفره</span>
                </span>
                <span wire:loading wire:target="startSingleplayer" class="inline-flex items-center gap-2">
                    <span class="loading loading-spinner loading-sm"></span>
                    در حال آماده‌سازی رقبای AI...
                </span>
            </button>
        </div>
    </form>
</div>
