<x-app-layout title="تنظیمات پروفایل">
    <x-slot name="header">
        <div class="flex items-center gap-2.5">
            <x-icon name="trophy" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
            <h2 class="font-black text-lg sm:text-xl text-base-content">تنظیمات پروفایل و آمار جهانی</h2>
        </div>
    </x-slot>

    <div class="max-w-4xl mx-auto py-6 sm:py-8 px-4 space-y-6">
        <div class="grid grid-cols-3 gap-3 sm:gap-4">
            <div class="bg-base-100 rounded-2xl border border-base-300 shadow-sm p-3.5 sm:p-5 text-center sm:text-start">
                <div class="text-[11px] sm:text-xs font-medium text-base-content/70">امتیاز جهانی ELO (آنلاین)</div>
                <div class="text-xl sm:text-3xl font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr mt-1">{{ auth()->user()->elo_rating }}</div>
            </div>
            <div class="bg-base-100 rounded-2xl border border-base-300 shadow-sm p-3.5 sm:p-5 text-center sm:text-start">
                <div class="text-[11px] sm:text-xs font-medium text-base-content/70">مسابقات آنلاین</div>
                <div class="text-xl sm:text-3xl font-black text-base-content tabular-nums-ltr mt-1">{{ auth()->user()->matches_played }}</div>
            </div>
            <div class="bg-base-100 rounded-2xl border border-base-300 shadow-sm p-3.5 sm:p-5 text-center sm:text-start">
                <div class="text-[11px] sm:text-xs font-medium text-base-content/70">قهرمانی آنلاین</div>
                <div class="text-xl sm:text-3xl font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr mt-1">{{ auth()->user()->matches_won }}</div>
            </div>
        </div>

        <!-- Dedicated Singleplayer Record & Difficulty Medals (Isolated from Online ELO) -->
        @php
            $spWins = is_array(auth()->user()->sp_wins_by_difficulty) ? auth()->user()->sp_wins_by_difficulty : [];
        @endphp
        <div class="p-5 sm:p-6 bg-base-100 rounded-2xl border border-sky-500/35 shadow-sm space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-base sm:text-lg font-black text-base-content">آمار اختصاصی بخش تک‌نفره (مقابل هوش مصنوعی)</h3>
                    <p class="text-xs text-base-content/65">این آمار کاملاً جدا از رنکینگ آنلاین ثبت می‌شود.</p>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="badge badge-info font-bold py-3">{{ auth()->user()->sp_matches_played }} بازی</span>
                    <span class="badge badge-success font-bold py-3">{{ auth()->user()->sp_matches_won }} قهرمانی</span>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 text-center text-xs">
                <div class="p-3 rounded-xl bg-base-200/70 border border-base-300">
                    <div class="text-base-content/65">برد مبتدی</div>
                    <div class="text-lg font-black tabular-nums-ltr mt-0.5">{{ (int) ($spWins['amateur'] ?? 0) }}</div>
                </div>
                <div class="p-3 rounded-xl bg-base-200/70 border border-base-300">
                    <div class="text-base-content/65">برد حرفه‌ای</div>
                    <div class="text-lg font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr mt-0.5">{{ (int) ($spWins['professional'] ?? 0) }}</div>
                </div>
                <div class="p-3 rounded-xl bg-base-200/70 border border-base-300">
                    <div class="text-base-content/65">برد نخبه</div>
                    <div class="text-lg font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr mt-0.5">{{ (int) ($spWins['elite'] ?? 0) }}</div>
                </div>
                <div class="p-3 rounded-xl bg-base-200/70 border border-base-300">
                    <div class="text-base-content/65">برد استاد بزرگ</div>
                    <div class="text-lg font-black text-red-700 dark:text-rose-400 tabular-nums-ltr mt-0.5">{{ (int) ($spWins['grandmaster'] ?? 0) }}</div>
                </div>
                <div class="col-span-2 sm:col-span-1 p-3 rounded-xl bg-base-200/70 border border-base-300">
                    <div class="text-base-content/65">برد ترکیبی</div>
                    <div class="text-lg font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr mt-0.5">{{ (int) ($spWins['mixed'] ?? 0) }}</div>
                </div>
            </div>
        </div>

        <div class="p-5 sm:p-6 bg-base-100 rounded-2xl border border-base-300 shadow-sm">
            <livewire:profile.update-profile-information-form />
        </div>

        <div class="p-5 sm:p-6 bg-base-100 rounded-2xl border border-base-300 shadow-sm">
            <livewire:profile.update-password-form />
        </div>

        <div class="p-5 sm:p-6 bg-base-100 rounded-2xl border border-error/30 shadow-sm">
            <livewire:profile.delete-user-form />
        </div>
    </div>
</x-app-layout>
