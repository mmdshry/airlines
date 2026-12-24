<div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5">
    <!-- Top Academy Hero + Live Persian Search + 10-Mission Progress Bar -->
    <div class="rounded-2xl bg-gradient-to-l from-base-100 via-base-100 to-amber-500/10 dark:from-slate-900 dark:via-slate-900 dark:to-amber-950/40 border border-amber-500/35 p-5 sm:p-6 shadow-md space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="space-y-1.5">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="w-9 h-9 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shadow-sm shrink-0">
                        <x-icon name="academic-cap" class="w-5 h-5" />
                    </span>
                    <span class="badge badge-warning badge-sm text-slate-950 font-black">۱۲ فصل کامل • همگام با موتور واقعی بازی</span>
                    <h1 class="text-xl sm:text-2xl font-black text-base-content">آکادمی جامع آموزش پرواز (از مبتدی تا استاد بزرگ)</h1>
                </div>
                <p class="text-xs sm:text-sm text-base-content/75 leading-relaxed max-w-3xl">
                    مرجع کامل و مو به موی تمامی مکانیک‌ها، فرمول‌های واقعی ICAO/Eurocontrol، جدول‌های ناوگان، رادار ۶۰fps، اضطرارها و ضدتاکتیک‌های شکست هوش مصنوعی — همراه با ۴ ماشین‌حساب زنده متصل به تنظیمات اصلی بازی.
                </p>
            </div>

            <!-- Live Persian & ICAO Search Box -->
            <div class="w-full lg:w-96 shrink-0 space-y-1.5">
                <label for="academy-live-search" class="sr-only">جستجو در ۱۲ فصل، فرمول‌ها و اصطلاحات ICAO</label>
                <div class="relative">
                    <input
                        id="academy-live-search"
                        name="academy_search"
                        wire:model.live.debounce.200ms="search"
                        type="text"
                        autocomplete="off"
                        placeholder="جستجو در فصل‌ها (METAR، P2F، LRF، TCAS)..."
                        class="input input-bordered w-full bg-base-100 text-xs sm:text-sm min-h-[44px] pe-12"
                    />
                    @if($search !== '')
                        <button type="button" wire:click="$set('search', '')" aria-label="پاک کردن جستجو"
                                class="btn btn-xs btn-ghost btn-circle absolute end-1.5 top-1/2 -translate-y-1/2 min-h-[36px] min-w-[36px]">
                            <x-icon name="close" class="w-4 h-4" />
                        </button>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                    <span class="text-base-content/70">پیشنهاد سریع:</span>
                    @foreach(['ICAO', 'P2F', 'LRF', 'Softmax', 'MAYDAY', 'NOTAM'] as $tag)
                        <button type="button" wire:click="$set('search', '{{ $tag }}')"
                                class="badge badge-ghost border border-base-300 hover:badge-warning hover:text-slate-950 cursor-pointer font-bold tabular-nums-ltr min-h-[28px] px-2.5">
                            {{ $tag }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- 10-Mission Academy Checklist Summary Strip -->
        @if($missionStatus)
            <div x-data="{ openChecklist: false }" class="rounded-xl bg-base-200/75 border border-base-300 p-3.5 space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex-1 min-w-0 space-y-1.5">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <span class="font-black text-base-content flex items-center gap-1.5">
                                <x-icon name="sparkles" class="w-4 h-4 text-amber-700 dark:text-amber-400 shrink-0" />
                                <span>پیشرفت چک‌لیست ۱۰ مأموریت فرماندهی شما</span>
                            </span>
                            <span class="badge badge-sm {{ $missionStatus['is_complete'] ? 'badge-success' : 'badge-warning text-slate-950' }} font-black tabular-nums-ltr">
                                {{ $missionStatus['completed_count'] }} / {{ $missionStatus['total_count'] }} ({{ $missionStatus['percent'] }}%)
                            </span>
                        </div>
                        <progress class="progress {{ $missionStatus['is_complete'] ? 'progress-success' : 'progress-warning' }} w-full h-2"
                                  value="{{ $missionStatus['completed_count'] }}" max="{{ $missionStatus['total_count'] }}"></progress>
                    </div>

                    <div class="flex items-center gap-2 shrink-0 flex-wrap">
                        <button type="button" @click="openChecklist = !openChecklist"
                                class="btn btn-xs btn-outline border-base-300 min-h-[40px] px-3 font-bold">
                            <span x-text="openChecklist ? 'بستن لیست ۱۰ مأموریت ▲' : 'مشاهده ۱۰ مأموریت ▼'"></span>
                        </button>
                        <button type="button" wire:click="resetTour" wire:loading.attr="disabled"
                                class="btn btn-xs btn-warning text-slate-950 font-black min-h-[40px] px-3">
                            شروع مجدد تور آموزشی
                        </button>
                    </div>
                </div>

                <div x-show="openChecklist" x-cloak class="grid sm:grid-cols-2 lg:grid-cols-5 gap-2 pt-2 border-t border-base-300 text-xs">
                    @foreach($missionStatus['missions'] as $m)
                        <div class="p-2.5 rounded-xl border {{ $m['completed'] ? 'bg-emerald-500/10 border-emerald-500/40' : 'bg-base-100 border-base-300' }} flex flex-col justify-between gap-2">
                            <div class="space-y-1">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="badge badge-xs {{ $m['completed'] ? 'badge-success' : 'badge-ghost border border-base-300' }} font-black tabular-nums-ltr">
                                        {{ $m['completed'] ? '✓' : $m['step'] }}
                                    </span>
                                    <button type="button" wire:click="selectChapter('{{ $m['academy_chapter'] }}')"
                                            class="text-[10px] font-bold text-amber-700 dark:text-amber-400 hover:underline">
                                        فصل مرتبط
                                    </button>
                                </div>
                                <div class="font-bold text-[11.5px] leading-snug {{ $m['completed'] ? 'text-emerald-800 dark:text-emerald-300' : 'text-base-content' }}">
                                    {{ $m['title_fa'] }}
                                </div>
                            </div>
                            <p class="text-[10.5px] text-base-content/65 leading-relaxed line-clamp-2">{{ $m['short_fa'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <!-- Live Search Results Across All 12 Chapters -->
    @if(trim($search) !== '')
        <div class="bg-base-100 rounded-2xl border border-sky-500/45 p-4 sm:p-5 shadow-sm space-y-3">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <h2 class="font-black text-sm text-sky-700 dark:text-cyan-400">
                    نتایج جستجو برای «{{ $search }}» ({{ count($searchResults) }} فصل منطبق)
                </h2>
                <button type="button" wire:click="$set('search', '')" class="btn btn-xs btn-ghost border border-base-300">بازگشت به مطالعه فصل</button>
            </div>

            @if(empty($searchResults))
                <div class="py-8 text-center text-xs text-base-content/65 bg-base-200/40 rounded-xl">
                    موردی با این عبارت پیدا نشد. کلیدواژه‌های کوتاه‌تر فارسی یا اصطلاحات ICAO مثل <code dir="ltr" class="font-mono">METAR</code>، <code dir="ltr" class="font-mono">ILS</code>، <code dir="ltr" class="font-mono">LRF</code>، <code dir="ltr" class="font-mono">TCAS</code> یا <code dir="ltr" class="font-mono">P2F</code> را امتحان کنید.
                </div>
            @else
                <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-3 text-xs">
                    @foreach($searchResults as $res)
                        <button type="button" wire:click="selectChapter('{{ $res['slug'] }}')"
                                class="text-start p-3.5 rounded-xl bg-base-200/65 hover:bg-amber-500/10 border border-base-300 hover:border-amber-500/50 transition space-y-2 cursor-pointer">
                            <div class="flex items-center justify-between gap-2">
                                <span class="badge badge-sm badge-warning text-slate-950 font-black">فصل {{ $res['number'] }}</span>
                                <span class="badge badge-xs {{ $res['level_badge'] }} font-bold">{{ $res['level'] }}</span>
                            </div>
                            <div class="font-black text-sm text-base-content leading-snug">{{ $res['title'] }}</div>
                            <p class="text-[11px] text-base-content/75 leading-relaxed">{{ $res['summary'] }}</p>
                            @if(! empty($res['matched_sections']))
                                <div class="flex flex-wrap gap-1 pt-1">
                                    @foreach($res['matched_sections'] as $ms)
                                        <span class="badge badge-xs badge-ghost border border-base-300 text-[10px]">{{ $ms }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    <!-- Mobile Chapter Selector -->
    <div class="lg:hidden bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm">
        <label for="academy-mobile-chapter" class="form-label">انتخاب فصل آموزشی (۱۲ فصل)</label>
        <select id="academy-mobile-chapter" wire:change="selectChapter($event.target.value)"
                class="select select-bordered select-sm w-full bg-base-100 min-h-[44px] font-bold">
            @foreach($chapters as $ch)
                <option value="{{ $ch['slug'] }}" @selected($ch['slug'] === $activeChapter['slug'])>
                    فصل {{ $ch['number'] }} ({{ $ch['level'] }}) — {{ $ch['short_title'] }}
                </option>
            @endforeach
        </select>
    </div>

    <!-- Main 2-Column Layout: Sticky RTL Sidebar TOC + Chapter Content & Interactive Calculators -->
    <div class="grid lg:grid-cols-12 gap-5 items-start">
        <!-- Desktop Sticky RTL Table of Contents -->
        <aside class="hidden lg:block lg:col-span-3 sticky top-20 bg-base-100 rounded-2xl border border-base-300 p-3.5 shadow-sm space-y-2" aria-label="فهرست ۱۲ فصل آکادمی">
            <div class="flex items-center justify-between px-2 pb-2 border-b border-base-300">
                <span class="font-black text-xs text-base-content flex items-center gap-1.5">
                    <x-icon name="book-open" class="w-4 h-4 text-amber-700 dark:text-amber-400" />
                    <span>فهرست ۱۲ فصل آموزشی</span>
                </span>
                <span class="badge badge-xs badge-ghost tabular-nums-ltr">{{ $activeChapter['number'] }}/12</span>
            </div>

            <div class="space-y-1 max-h-[calc(100vh-14rem)] overflow-y-auto pe-0.5">
                @foreach($chapters as $ch)
                    @php $isCurrent = $ch['slug'] === $activeChapter['slug']; @endphp
                    <button type="button"
                            wire:click="selectChapter('{{ $ch['slug'] }}')"
                            class="w-full text-start px-3 py-2.5 rounded-xl border transition flex items-center justify-between gap-2 text-xs cursor-pointer {{ $isCurrent ? 'bg-amber-500/15 border-amber-500/60 font-black text-base-content' : 'bg-transparent border-transparent hover:bg-base-200/75 text-base-content/80' }}">
                        <div class="flex items-center gap-2 min-w-0">
                            <span class="w-6 h-6 rounded-lg flex items-center justify-center text-[11px] font-black shrink-0 tabular-nums-ltr {{ $isCurrent ? 'bg-amber-400 text-slate-950' : 'bg-base-200 text-base-content/75' }}">
                                {{ $ch['number'] }}
                            </span>
                            <span class="truncate">{{ $ch['short_title'] }}</span>
                        </div>
                        <span class="badge badge-xs {{ $ch['level_badge'] }} shrink-0">{{ $ch['level'] }}</span>
                    </button>
                @endforeach
            </div>

            <div class="pt-2 border-t border-base-300">
                <a href="#academy-calculators-lab" class="btn btn-xs btn-outline border-amber-500/50 text-amber-700 dark:text-amber-400 btn-block min-h-[40px] font-black gap-1.5">
                    <x-icon name="sparkles" class="w-4 h-4 shrink-0" />
                    <span>آزمایشگاه ۴ ماشین‌حساب زنده</span>
                </a>
            </div>
        </aside>

        <!-- Chapter Content Column -->
        <div class="lg:col-span-9 space-y-5 min-w-0">
            <!-- Active Chapter Card -->
            <article class="bg-base-100 rounded-2xl border border-base-300 p-5 sm:p-7 shadow-sm space-y-6">
                <header class="space-y-2.5 border-b border-base-300 pb-4">
                    <div class="flex items-center justify-between gap-2 flex-wrap">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="badge badge-warning text-slate-950 font-black">فصل {{ $activeChapter['number'] }} از ۱۲</span>
                            <span class="badge {{ $activeChapter['level_badge'] }} font-bold">{{ $activeChapter['level'] }}</span>
                        </div>
                        <a href="#academy-calculators-lab" class="btn btn-xs btn-ghost border border-base-300 font-bold">
                            رفتن به ماشین‌حساب‌های زنده ↓
                        </a>
                    </div>
                    <h2 class="text-xl sm:text-2xl font-black text-base-content leading-snug flex items-center gap-2.5">
                        <x-icon :name="$activeChapter['icon']" class="w-6 h-6 text-amber-700 dark:text-amber-400 shrink-0" />
                        <span>{{ $activeChapter['title'] }}</span>
                    </h2>
                    <p class="text-xs sm:text-sm text-base-content/75 leading-relaxed">{{ $activeChapter['summary'] }}</p>
                </header>

                <!-- Chapter Sections -->
                <div class="space-y-6">
                    @foreach($activeChapter['sections'] as $secIdx => $sec)
                        <section class="space-y-3 {{ $secIdx > 0 ? 'pt-5 border-t border-base-300/70' : '' }}">
                            <h3 class="text-base sm:text-lg font-black text-base-content flex items-center gap-2">
                                <span class="w-6 h-6 rounded-full bg-amber-500/15 text-amber-700 dark:text-amber-400 text-xs font-black flex items-center justify-center shrink-0 tabular-nums-ltr">{{ $secIdx + 1 }}</span>
                                <span>{{ $sec['title'] }}</span>
                            </h3>

                            <p class="text-xs sm:text-sm text-base-content/85 leading-7">{{ $sec['body'] }}</p>

                            @if(! empty($sec['formula']))
                                <div dir="ltr" class="rounded-xl bg-slate-950 text-amber-300 border border-slate-800 px-4 py-3 font-mono text-xs sm:text-sm overflow-x-auto text-left">
                                    {{ $sec['formula'] }}
                                </div>
                            @endif

                            @if(! empty($sec['bullets']))
                                <ul class="space-y-2 text-xs sm:text-sm text-base-content/85 leading-relaxed">
                                    @foreach($sec['bullets'] as $bullet)
                                        <li class="flex items-start gap-2 bg-base-200/50 rounded-xl px-3.5 py-2.5 border border-base-300/60">
                                            <span class="text-amber-600 dark:text-amber-400 font-black mt-0.5 shrink-0">•</span>
                                            <span>{{ $bullet }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            @if(! empty($sec['table']))
                                <div class="table-wrapper rounded-xl border border-base-300" tabindex="0" role="region" aria-label="{{ $sec['title'] }}">
                                    <table class="table table-sm w-full text-xs">
                                        <thead class="bg-base-200">
                                            <tr>
                                                @foreach($sec['table']['headers'] as $th)
                                                    <th class="font-black text-base-content whitespace-nowrap">{{ $th }}</th>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($sec['table']['rows'] as $row)
                                                <tr class="hover:bg-base-200/45">
                                                    @foreach($row as $cIdx => $cell)
                                                        <td class="{{ $cIdx === 0 ? 'font-bold text-base-content whitespace-nowrap' : 'text-base-content/85' }}">{{ $cell }}</td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif

                            @if(! empty($sec['tip']))
                                <div class="rounded-xl bg-amber-500/12 border border-amber-500/40 p-3.5 text-xs sm:text-sm text-base-content leading-relaxed flex items-start gap-2.5">
                                    <x-icon name="sparkles" class="w-4 h-4 text-amber-700 dark:text-amber-400 mt-0.5 shrink-0" />
                                    <div>
                                        <strong class="text-amber-800 dark:text-amber-300">نکته استاد بزرگ: </strong>
                                        <span>{{ $sec['tip'] }}</span>
                                    </div>
                                </div>
                            @endif
                        </section>
                    @endforeach
                </div>

                <!-- Previous / Next Chapter Navigation -->
                <footer class="pt-5 border-t border-base-300 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
                    @if($prevChapter)
                        <button type="button" wire:click="selectChapter('{{ $prevChapter['slug'] }}')"
                                class="btn btn-outline border-base-300 btn-sm min-h-[42px] justify-start font-bold">
                            → فصل {{ $prevChapter['number'] }}: {{ $prevChapter['short_title'] }}
                        </button>
                    @else
                        <div></div>
                    @endif

                    @if($nextChapter)
                        <button type="button" wire:click="selectChapter('{{ $nextChapter['slug'] }}')"
                                class="btn btn-warning btn-sm text-slate-950 font-black min-h-[42px] justify-end">
                            فصل {{ $nextChapter['number'] }}: {{ $nextChapter['short_title'] }} ←
                        </button>
                    @else
                        <a href="{{ route('matches.index') }}" wire:navigate class="btn btn-success btn-sm font-black min-h-[42px]">
                            آماده فرماندهی هستم — ورود به لابی ←
                        </a>
                    @endif
                </footer>
            </article>

            <!-- 4 Interactive Alpine Mini-Calculators Wired Directly to config('game') -->
            <section id="academy-calculators-lab"
                     data-chapter-slug="{{ $activeChapter['slug'] }}"
                     data-chapter-calc="{{ $activeChapter['calculator'] ?? '' }}"
                     x-data="academyCalculatorsLab(@js($calcConfig), @js($activeChapter['calculator'] ?? 'fuel_payload'))"
                     class="bg-base-100 rounded-2xl border border-amber-500/45 p-5 sm:p-6 shadow-sm space-y-4">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 border-b border-base-300 pb-3.5">
                    <div>
                        <h2 class="text-lg font-black text-base-content flex items-center gap-2">
                            <x-icon name="sparkles" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                            <span>آزمایشگاه ۴ ماشین‌حساب تعاملی هوانوردی (متصل به اعداد واقعی بازی)</span>
                        </h2>
                        <p class="text-xs text-base-content/75 mt-0.5">پیش از تصمیم‌گیری در مسابقه، سوخت ICAO، طول باند، اجاره LRF و عوارض Eurocontrol را دقیق محاسبه کنید.</p>
                    </div>

                    <div role="tablist" aria-label="انتخاب ماشین‌حساب" class="flex items-center gap-1.5 overflow-x-auto bg-base-200 p-1 rounded-xl border border-base-300">
                        <button type="button" id="calc-tab-fuel_payload" role="tab" aria-controls="calc-panel-fuel_payload" :aria-selected="(tab === 'fuel_payload').toString()" @click="tab = 'fuel_payload'" :class="tab === 'fuel_payload' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost'" class="btn btn-xs min-h-[40px] whitespace-nowrap">۱. سوخت و Payload-Range</button>
                        <button type="button" id="calc-tab-runway" role="tab" aria-controls="calc-panel-runway" :aria-selected="(tab === 'runway').toString()" @click="tab = 'runway'" :class="tab === 'runway' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost'" class="btn btn-xs min-h-[40px] whitespace-nowrap">۲. طول باند و هیدرولیک</button>
                        <button type="button" id="calc-tab-lrf" role="tab" aria-controls="calc-panel-lrf" :aria-selected="(tab === 'lrf').toString()" @click="tab = 'lrf'" :class="tab === 'lrf' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost'" class="btn btn-xs min-h-[40px] whitespace-nowrap">۳. اجاره LRF (Dry/Wet)</button>
                        <button type="button" id="calc-tab-fees" role="tab" aria-controls="calc-panel-fees" :aria-selected="(tab === 'fees').toString()" @click="tab = 'fees'" :class="tab === 'fees' ? 'btn-warning text-slate-950 font-black' : 'btn-ghost'" class="btn btn-xs min-h-[40px] whitespace-nowrap">۴. عوارض و Eurocontrol</button>
                    </div>
                </div>

                <!-- CALCULATOR 1: Fuel & Payload-Range -->
                <div id="calc-panel-fuel_payload" role="tabpanel" aria-labelledby="calc-tab-fuel_payload" x-show="tab === 'fuel_payload'" class="grid lg:grid-cols-12 gap-4 text-xs">
                    <div class="lg:col-span-7 grid sm:grid-cols-2 gap-3">
                        <div class="sm:col-span-2">
                            <label for="calc_fuel_preset" class="form-label">پروفیل هواپیمای نمونه</label>
                            <select id="calc_fuel_preset" name="calc_fuel_preset" x-model="fuel.preset" @change="applyFuelPreset()" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                                <option value="b737">Boeing 737-800 (MTOW 79t • OEW 41.4t • MaxFuel 20.9t • Burn 3.1 kg/km)</option>
                                <option value="a350">Airbus A350-900 (MTOW 280t • OEW 142t • MaxFuel 110t • Burn 6.2 kg/km)</option>
                                <option value="b777f">Boeing 777F Cargo (MTOW 347.8t • OEW 144.4t • MaxFuel 145t • Burn 7.6 kg/km)</option>
                                <option value="atr72">ATR 72-600 Prop (MTOW 23t • OEW 13.5t • MaxFuel 5t • Burn 1.35 kg/km)</option>
                            </select>
                        </div>
                        <div>
                            <label for="calc_fuel_distance" class="form-label">مسافت مسیر (km): <strong class="tabular-nums-ltr" x-text="fuel.distanceKm.toLocaleString() + ' km'"></strong></label>
                            <input id="calc_fuel_distance" name="calc_fuel_distance" type="range" dir="ltr" min="300" max="14000" step="100" x-model.number="fuel.distanceKm" class="range range-warning range-xs w-full" />
                        </div>
                        <div>
                            <label for="calc_fuel_reserve" class="form-label">ذخیره سوخت احتیاطی ICAO (%)</label>
                            <select id="calc_fuel_reserve" name="calc_fuel_reserve" x-model.number="fuel.reservePct" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                                <option value="10">۱۰٪ (اقتصادی)</option>
                                <option value="15">۱۵٪ (استاندارد ICAO)</option>
                                <option value="25">۲۵٪ (ایمنی بالا / طوفانی)</option>
                            </select>
                        </div>
                        <div>
                            <label for="calc_fuel_wind" class="form-label">باد موافق/مخالف (kts): <strong class="tabular-nums-ltr" x-text="(fuel.windKts >= 0 ? '+' : '') + fuel.windKts + ' kt'"></strong></label>
                            <input id="calc_fuel_wind" name="calc_fuel_wind" type="range" dir="ltr" min="-100" max="100" step="5" x-model.number="fuel.windKts" class="range range-info range-xs w-full" />
                        </div>
                        <div>
                            <label for="calc_fuel_index" class="form-label">شاخص جهانی سوخت: <strong class="tabular-nums-ltr" x-text="Number(fuel.fuelIndex).toFixed(2) + 'x'"></strong></label>
                            <input id="calc_fuel_index" name="calc_fuel_index" type="range" dir="ltr" :min="cfg.fuel.fuel_index_min" :max="cfg.fuel.fuel_index_max" step="0.05" x-model.number="fuel.fuelIndex" class="range range-accent range-xs w-full" />
                        </div>
                    </div>

                    <div class="lg:col-span-5 rounded-xl bg-base-200/80 border border-base-300 p-4 space-y-2">
                        <div class="font-black text-sm text-amber-700 dark:text-amber-400">خروجی لحظه‌ای ICAO Fuel & Payload-Range</div>
                        <div class="flex justify-between"><span>سوخت سفر (با اثر باد):</span><strong class="tabular-nums-ltr" x-text="fuelResult().tripKg.toLocaleString() + ' kg'"></strong></div>
                        <div class="flex justify-between"><span>Contingency (۵٪) + Alternate (350km):</span><strong class="tabular-nums-ltr" x-text="(fuelResult().contingencyKg + fuelResult().alternateKg).toLocaleString() + ' kg'"></strong></div>
                        <div class="flex justify-between"><span>Final Reserve (<span x-text="fuel.isProp ? '45m Prop' : '30m Jet'"></span>) + احتیاطی:</span><strong class="tabular-nums-ltr" x-text="(fuelResult().finalReserveKg + fuelResult().extraReserveKg).toLocaleString() + ' kg'"></strong></div>
                        <div class="flex justify-between pt-2 border-t border-base-300 font-black">
                            <span>کل سوخت بارگیری ICAO:</span>
                            <span class="tabular-nums-ltr" :class="fuelResult().exceedsTank ? 'text-red-700 dark:text-rose-400' : 'text-sky-700 dark:text-cyan-400'" x-text="fuelResult().totalFuelKg.toLocaleString() + ' / ' + fuel.maxFuelKg.toLocaleString() + ' kg'"></span>
                        </div>
                        <div class="flex justify-between font-black">
                            <span>ظرفیت Payload مجاز (MTOW-OEW-Fuel):</span>
                            <span class="tabular-nums-ltr text-emerald-700 dark:text-emerald-400" x-text="fuelResult().availablePayloadKg.toLocaleString() + ' kg (~' + fuelResult().estPaxCap + ' مسافر)'"></span>
                        </div>
                        <div class="flex justify-between font-black">
                            <span>هزینه تخمینی سوخت سفر:</span>
                            <span class="tabular-nums-ltr text-amber-700 dark:text-amber-400" x-text="'$' + fuelResult().tripFuelCost.toLocaleString()"></span>
                        </div>
                        <template x-if="fuelResult().exceedsTank">
                            <div class="p-2 rounded-lg bg-error/15 border border-error/40 text-red-700 dark:text-rose-300 font-bold flex items-center gap-1.5">
                                <x-icon name="alert" class="w-4 h-4 shrink-0" />
                                <span>سوخت موردنیاز از ظرفیت باک هواپیما بیشتر است — این مسیر خارج از بُرد عملیاتی است!</span>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- CALCULATOR 2: Runway Length (Elevation + Wet/Contaminated + Hydraulic) -->
                <div id="calc-panel-runway" role="tabpanel" aria-labelledby="calc-tab-runway" x-show="tab === 'runway'" x-cloak class="grid lg:grid-cols-12 gap-4 text-xs">
                    <div class="lg:col-span-7 grid sm:grid-cols-2 gap-3">
                        <div>
                            <label for="calc_rwy_base" class="form-label">طول باند پایه هواپیما (متر)</label>
                            <input id="calc_rwy_base" name="calc_rwy_base" type="number" min="800" max="4200" step="50" x-model.number="rwy.baseReqM" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div>
                            <label for="calc_rwy_avail" class="form-label">طول باند موجود فرودگاه (متر)</label>
                            <input id="calc_rwy_avail" name="calc_rwy_avail" type="number" min="1000" max="5000" step="50" x-model.number="rwy.availM" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div>
                            <label for="calc_rwy_elev" class="form-label">ارتفاع فرودگاه از دریا (ft): <strong class="tabular-nums-ltr" x-text="rwy.elevFt.toLocaleString() + ' ft'"></strong></label>
                            <input id="calc_rwy_elev" name="calc_rwy_elev" type="range" dir="ltr" min="0" max="8000" step="250" x-model.number="rwy.elevFt" class="range range-warning range-xs w-full" />
                        </div>
                        <div>
                            <label for="calc_rwy_surface" class="form-label">وضعیت سطح باند (METAR)</label>
                            <select id="calc_rwy_surface" name="calc_rwy_surface" x-model="rwy.surface" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                                <option value="dry">خشک (DRY — 1.00x)</option>
                                <option value="wet">خیس / بارانی (WET — 1.15x)</option>
                                <option value="contaminated">برفی / یخ‌زده (CONTAMINATED — 1.35x)</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label for="calc_rwy_emergency" class="form-label">وضعیت اضطراری (در صورت وجود)</label>
                            <select id="calc_rwy_emergency" name="calc_rwy_emergency" x-model="rwy.emergency" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                                <option value="none">عادی (1.00x)</option>
                                <option value="engine">از کار افتادن موتور — Engine Failure (1.15x)</option>
                                <option value="hydraulic">نقص سیستم هیدرولیک و ترمز — Hydraulic Fault (1.30x)</option>
                            </select>
                        </div>
                    </div>

                    <div class="lg:col-span-5 rounded-xl bg-base-200/80 border border-base-300 p-4 space-y-2.5">
                        <div class="font-black text-sm text-amber-700 dark:text-amber-400">نتیجه محاسبه طول باند مؤثر</div>
                        <div class="flex justify-between"><span>ضریب ارتفاع (Density Altitude):</span><strong class="tabular-nums-ltr" x-text="rwyResult().elevFactor.toFixed(3) + 'x'"></strong></div>
                        <div class="flex justify-between"><span>ضریب سطح باند × اضطرار:</span><strong class="tabular-nums-ltr" x-text="(rwyResult().surfFactor * rwyResult().emgFactor).toFixed(2) + 'x'"></strong></div>
                        <div class="flex justify-between pt-2 border-t border-base-300 font-black text-sm">
                            <span>حداقل طول باند مؤثر:</span>
                            <span class="tabular-nums-ltr" x-text="rwyResult().requiredM.toLocaleString() + ' m'"></span>
                        </div>
                        <div class="flex justify-between font-bold">
                            <span>حاشیه ایمنی نسبت به باند موجود:</span>
                            <span class="tabular-nums-ltr" :class="rwyResult().safe ? 'text-emerald-700 dark:text-emerald-400' : (rwyResult().marginal ? 'text-amber-700 dark:text-amber-400' : 'text-red-700 dark:text-rose-400')" x-text="(rwyResult().marginM >= 0 ? '+' : '') + rwyResult().marginM.toLocaleString() + ' m'"></span>
                        </div>
                        <div class="p-2.5 rounded-lg font-black text-center"
                             :class="rwyResult().safe ? 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300 border border-emerald-500/40' : (rwyResult().marginal ? 'bg-warning/15 text-amber-900 dark:text-amber-200 border border-warning/40' : 'bg-error/15 text-red-800 dark:text-rose-200 border border-error/40')"
                             x-text="rwyResult().verdict"></div>
                    </div>
                </div>

                <!-- CALCULATOR 3: LRF Dry vs Wet Lease & Deposit -->
                <div id="calc-panel-lrf" role="tabpanel" aria-labelledby="calc-tab-lrf" x-show="tab === 'lrf'" x-cloak class="grid lg:grid-cols-12 gap-4 text-xs">
                    <div class="lg:col-span-7 grid sm:grid-cols-2 gap-3">
                        <div class="sm:col-span-2">
                            <label for="calc_lrf_market_value" class="form-label">قیمت بازار هواپیما (USD): <strong class="tabular-nums-ltr" x-text="'$' + lrf.marketValue.toLocaleString()"></strong></label>
                            <input id="calc_lrf_market_value" name="calc_lrf_market_value" type="range" dir="ltr" min="15000000" max="400000000" step="5000000" x-model.number="lrf.marketValue" class="range range-warning range-xs w-full" />
                        </div>
                        <div>
                            <label for="calc_lrf_days" class="form-label">مدت قرارداد اجاره (روز بازی)</label>
                            <input id="calc_lrf_days" name="calc_lrf_days" type="number" min="15" max="360" step="15" x-model.number="lrf.days" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div>
                            <div class="form-label">ضریب LRF مقایسه زنده</div>
                            <div class="p-2.5 rounded-lg bg-base-200 border border-base-300 tabular-nums-ltr font-bold min-h-[44px] flex items-center">
                                Dry: <span x-text="(cfg.lease.monthly_lrf_dry * 100).toFixed(2) + '%'"></span> • Wet: <span x-text="(cfg.lease.monthly_lrf_wet * 100).toFixed(2) + '%'"></span>
                            </div>
                        </div>
                    </div>

                    <div class="lg:col-span-5 grid grid-cols-2 gap-2.5">
                        <div class="rounded-xl bg-sky-500/10 border border-sky-500/35 p-3.5 space-y-1.5">
                            <div class="font-black text-sky-700 dark:text-cyan-400">Dry Lease (خشک)</div>
                            <div>ماهانه: <strong class="tabular-nums-ltr block" x-text="'$' + lrfResult().dryMonthly.toLocaleString()"></strong></div>
                            <div>ساعتی: <strong class="tabular-nums-ltr block" x-text="'$' + lrfResult().dryHourly.toLocaleString() + '/h'"></strong></div>
                            <div>ودیعه (۲ ماه): <strong class="tabular-nums-ltr block text-amber-700 dark:text-amber-400" x-text="'$' + lrfResult().dryDeposit.toLocaleString()"></strong></div>
                            <div class="pt-1 border-t border-sky-500/25 text-[10.5px]">کل دوره: <strong class="tabular-nums-ltr" x-text="'$' + lrfResult().dryTotal.toLocaleString()"></strong></div>
                        </div>
                        <div class="rounded-xl bg-purple-500/10 border border-purple-500/35 p-3.5 space-y-1.5">
                            <div class="font-black text-purple-700 dark:text-purple-400">Wet / ACMI (مرطوب)</div>
                            <div>ماهانه: <strong class="tabular-nums-ltr block" x-text="'$' + lrfResult().wetMonthly.toLocaleString()"></strong></div>
                            <div>ساعتی: <strong class="tabular-nums-ltr block" x-text="'$' + lrfResult().wetHourly.toLocaleString() + '/h'"></strong></div>
                            <div>ودیعه (۲ ماه): <strong class="tabular-nums-ltr block text-amber-700 dark:text-amber-400" x-text="'$' + lrfResult().wetDeposit.toLocaleString()"></strong></div>
                            <div class="pt-1 border-t border-purple-500/25 text-[10.5px]">شامل کرو + MRO + بیمه</div>
                        </div>
                    </div>
                </div>

                <!-- CALCULATOR 4: Real Airport Fees + Eurocontrol Overflight -->
                <div id="calc-panel-fees" role="tabpanel" aria-labelledby="calc-tab-fees" x-show="tab === 'fees'" x-cloak class="grid lg:grid-cols-12 gap-4 text-xs">
                    <div class="lg:col-span-7 grid sm:grid-cols-3 gap-2.5">
                        <div>
                            <label for="calc_fee_mtow" class="form-label">MTOW هواپیما (تن)</label>
                            <input id="calc_fee_mtow" name="calc_fee_mtow" type="number" min="15" max="575" step="5" x-model.number="fee.mtowTons" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div>
                            <label for="calc_fee_distance" class="form-label">مسافت مسیر (km)</label>
                            <input id="calc_fee_distance" name="calc_fee_distance" type="number" min="200" max="15000" step="100" x-model.number="fee.distanceKm" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div>
                            <label for="calc_fee_mode" class="form-label">حالت پرواز</label>
                            <select id="calc_fee_mode" name="calc_fee_mode" x-model="fee.mode" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                                <option value="passenger">مسافری / VIP</option>
                                <option value="cargo">باری خالص (CARGO)</option>
                            </select>
                        </div>
                        <template x-if="fee.mode === 'passenger'">
                            <div>
                                <label for="calc_fee_eco" class="form-label">مسافر اکونومی</label>
                                <input id="calc_fee_eco" name="calc_fee_eco" type="number" min="0" max="800" x-model.number="fee.eco" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                            </div>
                        </template>
                        <template x-if="fee.mode === 'passenger'">
                            <div>
                                <label for="calc_fee_biz" class="form-label">مسافر بیزنس</label>
                                <input id="calc_fee_biz" name="calc_fee_biz" type="number" min="0" max="200" x-model.number="fee.biz" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                            </div>
                        </template>
                        <template x-if="fee.mode === 'passenger'">
                            <div>
                                <label for="calc_fee_vip" class="form-label">مسافر VIP</label>
                                <input id="calc_fee_vip" name="calc_fee_vip" type="number" min="0" max="100" x-model.number="fee.vip" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                            </div>
                        </template>
                        <template x-if="fee.mode === 'cargo'">
                            <div>
                                <label for="calc_fee_gen_cargo" class="form-label">بار عمومی (تن)</label>
                                <input id="calc_fee_gen_cargo" name="calc_fee_gen_cargo" type="number" min="0" max="140" step="1" x-model.number="fee.genCargoTons" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                            </div>
                        </template>
                        <template x-if="fee.mode === 'cargo'">
                            <div>
                                <label for="calc_fee_exp_cargo" class="form-label">بار فوری اکسپرس (تن)</label>
                                <input id="calc_fee_exp_cargo" name="calc_fee_exp_cargo" type="number" min="0" max="100" step="1" x-model.number="fee.expCargoTons" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                            </div>
                        </template>
                        <div>
                            <label for="calc_fee_landing_rate" class="form-label">تعرفه فرود ($/t)</label>
                            <input id="calc_fee_landing_rate" name="calc_fee_landing_rate" type="number" min="8" max="32" x-model.number="fee.landingRate" dir="ltr" class="input input-bordered input-sm w-full bg-base-100 min-h-[44px]" />
                        </div>
                        <div class="sm:col-span-3 flex flex-wrap gap-4 pt-1">
                            <label for="calc_fee_home_hub" class="flex items-center gap-2 cursor-pointer min-h-[40px]">
                                <input id="calc_fee_home_hub" name="calc_fee_home_hub" type="checkbox" x-model="fee.isHomeHub" class="checkbox checkbox-warning checkbox-sm" />
                                <span class="font-bold">تخفیف هاب خانگی (۵۰٪ عوارض فرودگاه)</span>
                            </label>
                            <label for="calc_fee_alliance" class="flex items-center gap-2 cursor-pointer min-h-[40px]">
                                <input id="calc_fee_alliance" name="calc_fee_alliance" type="checkbox" x-model="fee.isAlliance" class="checkbox checkbox-info checkbox-sm" />
                                <span class="font-bold">تخفیف عضویت اتحاد (۲۰٪)</span>
                            </label>
                        </div>
                    </div>

                    <div class="lg:col-span-5 rounded-xl bg-base-200/80 border border-base-300 p-4 space-y-2">
                        <div class="font-black text-sm text-amber-700 dark:text-amber-400">جمع ریز عوارض واقعی هر لگ</div>
                        <div class="flex justify-between"><span>عوارض فرود (Landing Fee):</span><strong class="tabular-nums-ltr" x-text="'$' + feeResult().landing.toLocaleString()"></strong></div>
                        <div class="flex justify-between"><span x-text="fee.mode === 'cargo' ? 'هندلینگ پایانه بار:' : 'عوارض ترمینال مسافر:'"></span><strong class="tabular-nums-ltr" x-text="'$' + feeResult().terminal.toLocaleString()"></strong></div>
                        <template x-if="fee.mode === 'passenger'">
                            <div class="flex justify-between"><span>کترینگ و خدمات کابین:</span><strong class="tabular-nums-ltr" x-text="'$' + feeResult().catering.toLocaleString()"></strong></div>
                        </template>
                        <div class="flex justify-between"><span>ناوبری عبوری Eurocontrol FIR:</span><strong class="tabular-nums-ltr text-sky-700 dark:text-cyan-400" x-text="'$' + feeResult().overflight.toLocaleString()"></strong></div>
                        <div class="flex justify-between"><span>پارکینگ گیت (~۱ ساعت):</span><strong class="tabular-nums-ltr" x-text="'$' + feeResult().gate.toLocaleString()"></strong></div>
                        <div class="flex justify-between pt-2 border-t border-base-300 text-sm font-black">
                            <span>مجموع عوارض این لگ:</span>
                            <span class="tabular-nums-ltr text-amber-700 dark:text-amber-400" x-text="'$' + feeResult().total.toLocaleString()"></span>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
function academyCalculatorsLab(cfg, defaultCalc) {
    const resolveTab = (calc) => calc === 'economy_lrf'
        ? 'lrf'
        : (['fuel_payload', 'runway', 'lrf', 'fees'].includes(calc) ? calc : null);
    const initialTab = resolveTab(defaultCalc) || 'fuel_payload';
    return {
        cfg,
        tab: initialTab,
        _chapterObserver: null,
        _lastChapterSlug: null,
        init() {
            this._lastChapterSlug = this.$el?.dataset?.chapterSlug || null;
            if (this.$el && typeof MutationObserver !== 'undefined') {
                this._chapterObserver = new MutationObserver(() => {
                    const slug = this.$el?.dataset?.chapterSlug || null;
                    if (slug && slug !== this._lastChapterSlug) {
                        this._lastChapterSlug = slug;
                        const mapped = resolveTab(this.$el?.dataset?.chapterCalc || '');
                        if (mapped) {
                            this.tab = mapped;
                        }
                    }
                });
                this._chapterObserver.observe(this.$el, {
                    attributes: true,
                    attributeFilter: ['data-chapter-slug', 'data-chapter-calc'],
                });
            }
        },
        destroy() {
            if (this._chapterObserver) {
                this._chapterObserver.disconnect();
                this._chapterObserver = null;
            }
        },
        fuel: {
            preset: 'b737',
            mtowKg: 79000,
            oewKg: 41413,
            maxPayloadKg: 21300,
            maxFuelKg: 20894,
            burnPerKm: 3.1,
            cruiseKts: 450,
            isProp: false,
            distanceKm: 2800,
            reservePct: 15,
            windKts: 0,
            fuelIndex: 1.0,
        },
        rwy: {
            baseReqM: 2250,
            availM: 3200,
            elevFt: 1500,
            surface: 'wet',
            emergency: 'none',
        },
        lrf: {
            marketValue: 110000000,
            days: 60,
        },
        fee: {
            mtowTons: 79,
            distanceKm: 2400,
            mode: 'passenger',
            eco: 132,
            biz: 18,
            vip: 4,
            genCargoTons: 50,
            expCargoTons: 12,
            landingRate: cfg.fees?.landing_default || 14,
            isHomeHub: false,
            isAlliance: false,
        },
        applyFuelPreset() {
            const map = {
                b737: { mtowKg: 79000, oewKg: 41413, maxPayloadKg: 21300, maxFuelKg: 20894, burnPerKm: 3.1, cruiseKts: 450, isProp: false },
                a350: { mtowKg: 280000, oewKg: 142400, maxPayloadKg: 53300, maxFuelKg: 110000, burnPerKm: 6.2, cruiseKts: 490, isProp: false },
                b777f: { mtowKg: 347800, oewKg: 144400, maxPayloadKg: 103000, maxFuelKg: 145500, burnPerKm: 7.6, cruiseKts: 485, isProp: false },
                atr72: { mtowKg: 23000, oewKg: 13500, maxPayloadKg: 7500, maxFuelKg: 5000, burnPerKm: 1.35, cruiseKts: 275, isProp: true },
            };
            Object.assign(this.fuel, map[this.fuel.preset] || map.b737);
        },
        fuelResult() {
            const gsKts = Math.max(120, this.fuel.cruiseKts + this.fuel.windKts);
            const windFactor = this.fuel.cruiseKts / gsKts;
            const tripKg = Math.round(this.fuel.distanceKm * this.fuel.burnPerKm * windFactor);
            const contingencyKg = Math.round(tripKg * ((this.cfg.fuel?.contingency_pct || 5) / 100));
            const alternateKg = Math.round((this.cfg.fuel?.alternate_default_km || 350) * this.fuel.burnPerKm);
            const finalMin = this.fuel.isProp ? (this.cfg.fuel?.final_reserve_minutes_prop || 45) : (this.cfg.fuel?.final_reserve_minutes_jet || 30);
            const kmPerMin = (this.fuel.cruiseKts * 1.852) / 60;
            const finalReserveKg = Math.round(finalMin * kmPerMin * this.fuel.burnPerKm * 0.72);
            const extraReserveKg = Math.round(tripKg * ((this.fuel.reservePct || 15) / 100));
            const totalFuelKg = tripKg + contingencyKg + alternateKg + finalReserveKg + extraReserveKg;
            const exceedsTank = totalFuelKg > this.fuel.maxFuelKg;
            const weightLeft = Math.max(0, this.fuel.mtowKg - this.fuel.oewKg - totalFuelKg);
            const availablePayloadKg = Math.min(this.fuel.maxPayloadKg, Math.round(weightLeft));
            const estPaxCap = Math.floor(availablePayloadKg / 95);
            const tripFuelCost = Math.round(tripKg * (this.cfg.fuel?.base_fuel_price_per_kg || 0.85) * (this.fuel.fuelIndex || 1.0));
            return { tripKg, contingencyKg, alternateKg, finalReserveKg, extraReserveKg, totalFuelKg, exceedsTank, availablePayloadKg, estPaxCap, tripFuelCost };
        },
        rwyResult() {
            const elevFactor = 1 + (0.07 * (Math.max(0, this.rwy.elevFt) / 1000));
            const surfFactor = this.rwy.surface === 'contaminated' ? (this.cfg.runway?.contaminated_factor || 1.35) : (this.rwy.surface === 'wet' ? (this.cfg.runway?.wet_factor || 1.15) : 1.0);
            const emgFactor = this.rwy.emergency === 'hydraulic' ? (this.cfg.runway?.hydraulic_factor || 1.30) : (this.rwy.emergency === 'engine' ? (this.cfg.runway?.engine_failure_factor || 1.15) : 1.0);
            const requiredM = Math.round((this.rwy.baseReqM || 2000) * elevFactor * surfFactor * emgFactor);
            const marginM = (this.rwy.availM || 3000) - requiredM;
            const ratio = requiredM > 0 ? (this.rwy.availM / requiredM) : 1;
            const safe = marginM >= 0;
            const marginal = !safe && ratio >= (this.cfg.runway?.excursion_margin_ratio || 0.88);
            const verdict = safe ? '✓ باند کاملاً ایمن و مجاز برای عملیات' : (marginal ? '⚠ باند لب‌مرز! ریسک خروج از باند (Runway Excursion) بالا است' : '⛔ باند غیرمجاز و ناکافی — نیاز به فرودگاه با باند بلندتر');
            return { elevFactor, surfFactor, emgFactor, requiredM, marginM, safe, marginal, verdict };
        },
        lrfResult() {
            const val = Math.max(0, Number(this.lrf.marketValue) || 0);
            const months = Math.max(0.5, (Number(this.lrf.days) || 30) / 30);
            const dryMonthly = Math.round(val * (this.cfg.lease?.monthly_lrf_dry || 0.0085));
            const wetMonthly = Math.round(val * (this.cfg.lease?.monthly_lrf_wet || 0.0135));
            const hrs = this.cfg.lease?.hours_per_month || 720;
            const depM = this.cfg.lease?.deposit_months || 2;
            return {
                dryMonthly,
                wetMonthly,
                dryHourly: Math.round(dryMonthly / hrs),
                wetHourly: Math.round(wetMonthly / hrs),
                dryDeposit: dryMonthly * depM,
                wetDeposit: wetMonthly * depM,
                dryTotal: Math.round(dryMonthly * months),
                wetTotal: Math.round(wetMonthly * months),
            };
        },
        feeResult() {
            const disc = (this.fee.isHomeHub ? (1 - (this.cfg.fees?.home_hub_discount_ratio || 0.5)) : 1) * (this.fee.isAlliance ? (1 - ((this.cfg.fees?.alliance_discount_pct || 20) / 100)) : 1);
            const landing = Math.round((this.fee.mtowTons || 70) * (this.fee.landingRate || 14) * disc);
            let terminal = 0;
            let catering = 0;
            if (this.fee.mode === 'cargo') {
                const cRate = this.cfg.fees?.cargo_default || 95;
                const expM = this.cfg.fees?.cargo_express_mult || 1.35;
                terminal = Math.round(((this.fee.genCargoTons || 0) * cRate + (this.fee.expCargoTons || 0) * cRate * expM) * disc);
            } else {
                const pRate = this.cfg.fees?.pax_default || 28;
                const vipM = this.cfg.fees?.pax_vip_mult || 2.0;
                terminal = Math.round((((this.fee.eco || 0) + (this.fee.biz || 0)) * pRate + (this.fee.vip || 0) * pRate * vipM) * disc);
                const cat = this.cfg.fees?.catering || { economy: 14, business: 48, vip: 125 };
                catering = Math.round((this.fee.eco || 0) * cat.economy + (this.fee.biz || 0) * cat.business + (this.fee.vip || 0) * cat.vip);
            }
            const unitRate = this.cfg.fees?.overflight_unit_rate || 65;
            const overflight = Math.round(Math.sqrt(Math.max(1, this.fee.mtowTons || 50) / 50) * ((this.fee.distanceKm || 0) / 100) * unitRate);
            const gate = this.fee.mode === 'cargo'
                ? (this.cfg.fees?.gate_parking?.cargo || 620)
                : ((this.fee.mtowTons || 70) >= 160 ? (this.cfg.fees?.gate_parking?.widebody || 750) : (this.cfg.fees?.gate_parking?.narrowbody || 380));
            return { landing, terminal, catering, overflight, gate, total: landing + terminal + catering + overflight + gate };
        },
    };
}
</script>
