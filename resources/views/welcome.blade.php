<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="night">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('color-scheme');
                var scheme = (saved === 'light' || saved === 'dark') ? saved : 'dark';
                var meta = document.querySelector('meta[name="color-scheme"]');
                if (meta) meta.content = scheme;
                document.documentElement.dataset.theme = scheme === 'light' ? 'corporate' : 'night';
            } catch (e) {
                document.documentElement.dataset.theme = 'night';
            }
        })();
    </script>
    <title>ایرلاینز کامند | بازی استراتژیک آنلاین هوانوردی و مدیریت فرودگاه</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-base-200 text-base-content antialiased overflow-x-hidden">
    <div class="relative isolate min-h-screen flex flex-col">
        <div class="pointer-events-none absolute inset-0 -z-10 bg-[radial-gradient(circle_at_top_center,_rgba(245,158,11,0.14),_transparent_55%),radial-gradient(circle_at_bottom_right,_rgba(14,165,233,0.10),_transparent_50%)]"></div>

        <!-- Header with Working Light/Dark Toggle -->
        <header class="max-w-7xl w-full mx-auto px-4 sm:px-6 py-4 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="w-10 h-10 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shrink-0 shadow-lg shadow-amber-500/20">
                    <x-icon name="plane" class="w-5 h-5" />
                </span>
                <div class="min-w-0 leading-tight">
                    <div class="font-black text-base sm:text-lg text-base-content truncate">ایرلاینز کامند</div>
                    <div class="text-[10px] sm:text-xs text-amber-700 dark:text-amber-400 font-bold whitespace-nowrap">RADAR STRATEGY</div>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <button
                    type="button"
                    onclick="window.toggleAviationTheme()"
                    class="btn btn-ghost btn-sm btn-circle min-h-[44px] min-w-[44px]"
                    aria-label="تغییر تم تاریک و روشن"
                >
                    <span class="hidden dark:inline"><x-icon name="sun" class="w-5 h-5 text-amber-400" /></span>
                    <span class="inline dark:hidden"><x-icon name="moon" class="w-5 h-5 text-slate-700" /></span>
                </button>

                @auth
                    <a href="{{ route('matches.index') }}" class="btn btn-warning btn-sm sm:btn-md min-h-[44px] px-4 text-slate-950 font-black">ورود به لابی</a>
                @else
                    <a href="{{ route('login') }}" class="btn btn-ghost btn-sm sm:btn-md min-h-[44px] px-3.5 font-bold">ورود</a>
                    <a href="{{ route('register') }}" class="btn btn-warning btn-sm sm:btn-md min-h-[44px] px-4 text-slate-950 font-black">ثبت‌نام رایگان</a>
                @endauth
            </div>
        </header>

        <!-- Hero -->
        <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 py-8 lg:py-16">
            <div class="grid lg:grid-cols-12 gap-8 lg:gap-10 items-center">
                <div class="lg:col-span-7 space-y-5">
                    <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-800 dark:text-amber-300 text-xs font-bold leading-relaxed">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-500 fr24-pulse-dot shrink-0"></span>
                        <span>رادار زنده ۶۰ فریم • ۱۳۶ هواپیمای واقعی • رقابت چندنفره شطرنج‌گونه</span>
                    </div>

                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-black leading-tight text-base-content">
                        فرماندهی آسمان،
                        <span class="text-amber-700 dark:text-amber-400">اقتصاد فرودگاه</span>
                        و امپراتوری خطوط هوایی
                    </h1>

                    <p class="text-sm sm:text-lg text-base-content/80 leading-relaxed max-w-2xl">
                        با سرمایه و شرایط ۱۰۰٪ برابر مثل شطرنج وارد مسابقه شوید. کشور و فرودگاه خود را توسعه دهید،
                        با بازیکنان دیگر بر سر خطوط هوایی مذاکره کنید، بر سر مسافر ۳ کلاس و بار تناژی رقابت کنید
                        و پروازهایتان را زنده مشابه <span class="text-amber-700 dark:text-amber-300 font-bold" dir="ltr">Flightradar24</span> روی رادار ببینید.
                    </p>

                    <div class="flex flex-col sm:flex-row gap-3 pt-2">
                        @auth
                            <a href="{{ route('singleplayer.setup') }}" class="btn btn-warning btn-lg w-full sm:w-auto text-slate-950 font-black">بازی تک‌نفره (مقابل هوش مصنوعی)</a>
                            <a href="{{ route('matches.index') }}" class="btn btn-outline btn-lg w-full sm:w-auto border-base-300 font-bold">لابی مسابقات آنلاین</a>
                        @else
                            <a href="{{ route('register') }}" class="btn btn-warning btn-lg w-full sm:w-auto text-slate-950 font-black">ساخت حساب و ورود به مسابقه</a>
                            <a href="{{ route('login') }}" class="btn btn-outline btn-lg w-full sm:w-auto border-base-300">ورود با اکانت دمو</a>
                        @endauth
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-5 border-t border-base-300 max-w-xl">
                        <div class="flex sm:flex-col items-center sm:items-start justify-between gap-2 p-3.5 rounded-xl bg-base-100 border border-base-300">
                            <div class="text-2xl font-black text-amber-700 dark:text-amber-400 tabular-nums-ltr">136</div>
                            <div class="text-xs text-base-content/75 text-end sm:text-start">مدل واقعی هواپیما تا کنکورد</div>
                        </div>
                        <div class="flex sm:flex-col items-center sm:items-start justify-between gap-2 p-3.5 rounded-xl bg-base-100 border border-base-300">
                            <div class="text-2xl font-black text-sky-700 dark:text-cyan-400 tabular-nums-ltr">5</div>
                            <div class="text-xs text-base-content/75 text-end sm:text-start">مسیر استراتژیک پیروزی</div>
                        </div>
                        <div class="flex sm:flex-col items-center sm:items-start justify-between gap-2 p-3.5 rounded-xl bg-base-100 border border-base-300">
                            <div class="text-2xl font-black text-emerald-700 dark:text-emerald-400 tabular-nums-ltr">240x</div>
                            <div class="text-xs text-base-content/75 text-end sm:text-start">سرعت شبیه‌سازی (<bdi dir="ltr">1x</bdi> واقعی تا <bdi dir="ltr">240x</bdi>)</div>
                        </div>
                    </div>
                </div>

                <!-- 5 Chess Paths Preview Card -->
                <div class="lg:col-span-5">
                    <div class="rounded-2xl bg-base-100 border border-base-300 p-5 sm:p-6 shadow-xl space-y-4">
                        <div class="flex items-center justify-between gap-2 border-b border-base-300 pb-3">
                            <span class="font-black text-base-content flex items-center gap-2">
                                <x-icon name="trophy" class="w-5 h-5 text-amber-700 dark:text-amber-400" />
                                ۵ استراتژی پیروزی
                            </span>
                            <span class="badge badge-warning badge-sm text-slate-950 font-black">برنده: <bdi dir="ltr">Net Worth</bdi></span>
                        </div>
                        <div class="space-y-2.5 text-sm">
                            <div class="p-3 rounded-xl bg-base-200/80 border border-base-300">
                                <div class="font-bold text-amber-700 dark:text-amber-400">۱. ایرلاین اقتصادی پرتکرار (LCC)</div>
                                <div class="text-xs text-base-content/75 mt-1">کابین تمام‌اکونومی، بلیط رقابتی، فرکانس بالا و گردش نقدی سریع</div>
                            </div>
                            <div class="p-3 rounded-xl bg-base-200/80 border border-base-300">
                                <div class="font-bold text-purple-700 dark:text-purple-400">۲. لوکس، دوربرد و فراصوت VIP</div>
                                <div class="text-xs text-base-content/75 mt-1">پهن‌پیکرهای A350 و 787، جت‌های G650ER و Concorde با سود بالا</div>
                            </div>
                            <div class="p-3 rounded-xl bg-base-200/80 border border-base-300">
                                <div class="font-bold text-orange-700 dark:text-orange-400">۳. غول باربری و لجستیک تناژ/کیلو</div>
                                <div class="text-xs text-base-content/75 mt-1">سردخانه، بار فوری و شکار قراردادهای تابلوی زنده بار</div>
                            </div>
                            <div class="p-3 rounded-xl bg-base-200/80 border border-base-300">
                                <div class="font-bold text-sky-700 dark:text-cyan-400">۴. سلطان فرودگاه و هاب ترانزیت</div>
                                <div class="text-xs text-base-content/75 mt-1">توسعه باند/ترمینال/ترانزیت و کسب کارمزد دائمی از پرواز رقبا</div>
                            </div>
                            <div class="p-3 rounded-xl bg-base-200/80 border border-base-300">
                                <div class="font-bold text-emerald-700 dark:text-emerald-400">۵. دیپلماسی، اتحاد، اجاره و تحریم</div>
                                <div class="text-xs text-base-content/75 mt-1">اتحاد کدشیر، اجاره ناوگان، قرارداد انحصاری و جنگ اقتصادی هدفمند</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
