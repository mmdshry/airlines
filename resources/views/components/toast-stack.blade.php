@php
    $initialToasts = [];
    if (session('success')) {
        $initialToasts[] = ['type' => 'success', 'message' => session('success')];
    }
    if (session('error')) {
        $initialToasts[] = ['type' => 'error', 'message' => session('error')];
    }
    if (session('warning')) {
        $initialToasts[] = ['type' => 'warning', 'message' => session('warning')];
    }
    if (session('status')) {
        $initialToasts[] = ['type' => 'info', 'message' => session('status')];
    }
@endphp

<div
    x-data="{
        toasts: [],
        nextId: 1,
        add(type, message) {
            if (!message) return;
            const id = this.nextId++;
            this.toasts.push({ id, type: type || 'info', message });
            const ttl = type === 'error' ? 7500 : (type === 'warning' ? 6200 : 4800);
            setTimeout(() => this.remove(id), ttl);
        },
        remove(id) {
            this.toasts = this.toasts.filter(t => t.id !== id);
        },
        init() {
            const initial = @js($initialToasts);
            initial.forEach(item => this.add(item.type, item.message));
        }
    }"
    @game-toast.window="add($event.detail?.type ?? $event.detail?.[0]?.type ?? 'info', $event.detail?.message ?? $event.detail?.[0]?.message ?? '')"
    aria-live="assertive"
    class="fixed top-20 inset-x-4 sm:inset-x-auto sm:end-4 sm:w-[400px] z-[90] flex flex-col gap-2.5 pointer-events-none"
>
    <template x-for="toast in toasts" :key="toast.id">
        <div
            role="alert"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 -translate-y-2 scale-95"
            x-transition:enter-end="opacity-100 translate-y-0 scale-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 translate-y-0 scale-100"
            x-transition:leave-end="opacity-0 -translate-y-2 scale-95"
            class="pointer-events-auto rounded-2xl border shadow-2xl p-3.5 flex items-start gap-3 text-xs sm:text-sm backdrop-blur-md"
            :class="{
                'bg-red-950/95 text-red-50 border-red-500/70 dark:bg-red-950/95 dark:text-red-50': toast.type === 'error',
                'bg-emerald-950/95 text-emerald-50 border-emerald-500/70 dark:bg-emerald-950/95 dark:text-emerald-50': toast.type === 'success',
                'bg-amber-950/95 text-amber-50 border-amber-500/70 dark:bg-amber-950/95 dark:text-amber-50': toast.type === 'warning',
                'bg-slate-900/95 text-slate-50 border-sky-400/60': !['error', 'success', 'warning'].includes(toast.type),
            }"
        >
            <span class="shrink-0 mt-0.5" aria-hidden="true">
                <template x-if="toast.type === 'error'">
                    <svg class="w-5 h-5 text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/></svg>
                </template>
                <template x-if="toast.type === 'success'">
                    <svg class="w-5 h-5 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </template>
                <template x-if="toast.type === 'warning'">
                    <svg class="w-5 h-5 text-amber-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z"/></svg>
                </template>
                <template x-if="!['error', 'success', 'warning'].includes(toast.type)">
                    <svg class="w-5 h-5 text-sky-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/></svg>
                </template>
            </span>

            <div class="flex-1 leading-relaxed font-medium" x-text="toast.message"></div>

            <button
                type="button"
                @click="remove(toast.id)"
                class="shrink-0 min-h-[36px] min-w-[36px] -m-1.5 flex items-center justify-center rounded-lg hover:bg-white/15 transition text-white/85 hover:text-white cursor-pointer"
                aria-label="بستن اعلان"
            >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
    </template>
</div>
