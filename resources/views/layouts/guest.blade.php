<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="night">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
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

    <title>مرکز فرماندهی ایرلاینز | ورود و ثبت‌نام</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-screen bg-base-200 text-base-content antialiased">
    <x-toast-stack />

    <div class="min-h-screen flex flex-col justify-center items-center px-4 py-8 relative bg-[radial-gradient(ellipse_at_top,_rgba(245,158,11,0.12),_transparent_55%)]">
        <!-- Theme toggle top-start/end (RTL logical) -->
        <div
            x-data="{ theme: 'dark', sync() { this.theme = document.documentElement.dataset.theme === 'corporate' ? 'light' : 'dark'; } }"
            x-init="sync()"
            @aviation-theme-changed.window="sync()"
            class="absolute top-4 start-4"
        >
            <button type="button" onclick="window.toggleAviationTheme()" class="btn btn-ghost btn-sm btn-circle min-h-[44px] min-w-[44px]" :aria-label="theme === 'dark' ? 'تغییر به تم روشن' : 'تغییر به تم تاریک'">
                <span x-show="theme === 'dark'" x-cloak><x-icon name="sun" class="w-5 h-5 text-amber-400" /></span>
                <span x-show="theme === 'light'" x-cloak><x-icon name="moon" class="w-5 h-5 text-slate-700" /></span>
            </button>
        </div>

        <a href="/" wire:navigate class="flex items-center gap-3 mb-6">
            <span class="w-11 h-11 rounded-xl bg-amber-400 text-slate-950 flex items-center justify-center shadow-lg shadow-amber-500/20">
                <x-icon name="plane" class="w-6 h-6" />
            </span>
            <div class="text-start">
                <div class="text-xl font-black tracking-tight text-base-content">مرکز فرماندهی ایرلاینز</div>
                <div class="text-xs text-base-content/70">بازی آنلاین استراتژیک هوانوردی و مدیریت فرودگاه</div>
            </div>
        </a>

        <div class="w-full sm:max-w-md bg-base-100 border border-base-300 shadow-2xl rounded-2xl p-6 sm:p-8">
            {{ $slot }}
        </div>
    </div>
    @livewireScripts
</body>
</html>
