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

    <title>{{ $title ?? 'مرکز فرماندهی ایرلاینز | بازی استراتژیک هوانوردی' }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-screen bg-base-200 text-base-content antialiased selection:bg-amber-400 selection:text-slate-950">
    <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:start-4 focus:z-[100] focus:btn focus:btn-warning focus:btn-sm focus:text-slate-950 focus:font-black">
        پرش به محتوای اصلی
    </a>
    <div class="min-h-screen flex flex-col">
        <livewire:layout.navigation :match="$match ?? null" />

        <x-toast-stack />

        @if (isset($header))
            <header class="bg-base-100/90 backdrop-blur border-b border-base-300">
                <div class="max-w-[1600px] mx-auto py-3 px-4 sm:px-6 lg:px-8">
                    {{ $header }}
                </div>
            </header>
        @endif

        <main id="main-content" class="flex-1 pb-10">
            {{ $slot }}
        </main>
    </div>

    @if(isset($match) && $match)
        <livewire:match.room-chat-drawer :match="$match" />
        <livewire:match.onboarding-guide :match="$match" />
    @endif

    @livewireScripts
</body>
</html>
