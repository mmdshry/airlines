<div
    x-data="{
        scrollBottom() {
            this.$nextTick(() => {
                const el = this.$refs.chatScroll;
                if (el) el.scrollTop = el.scrollHeight;
            });
        }
    }"
    @toggle-room-chat.window="$wire.toggleDrawer()"
    @chat-scroll-bottom.window="scrollBottom()"
    @keydown.escape.window="if ($wire.isOpen) $wire.closeDrawer()"
    @if($isOpen) wire:poll.8s @endif
>
    @if($isOpen)
        <!-- Backdrop -->
        <div class="fixed inset-0 z-[59] bg-slate-950/55 backdrop-blur-xs"
             wire:click="closeDrawer"
             aria-hidden="true"></div>

        <!-- Slide-Over Chat & Diplomacy Drawer (Left Side in RTL — border-s faces content) -->
        <aside role="dialog" aria-modal="true" aria-label="کانال مذاکره و چت اتاق"
               x-init="$nextTick(() => $refs.chatCloseBtn?.focus())"
               class="fixed inset-y-0 left-0 z-[60] w-full sm:w-96 max-w-full bg-base-100 text-base-content border-s border-base-300 shadow-2xl flex flex-col overscroll-contain">
            <!-- Drawer Header -->
            <div class="bg-base-200 px-4 py-3 flex items-center justify-between border-b border-base-300 shrink-0">
                <div class="flex items-center gap-2 min-w-0">
                    <span class="w-8 h-8 rounded-xl bg-amber-500/15 text-amber-700 dark:text-amber-400 flex items-center justify-center shrink-0">
                        <x-icon name="chat" class="w-4 h-4" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="font-black text-sm text-base-content truncate">کانال مذاکره و چت اتاق</h3>
                        <p class="text-[11px] text-base-content/70 truncate">{{ $match->name }}</p>
                    </div>
                </div>
                <button type="button" x-ref="chatCloseBtn" wire:click="closeDrawer" aria-label="بستن چت"
                        class="btn btn-sm btn-ghost btn-square min-h-[44px] min-w-[44px]">
                    <x-icon name="close" class="w-4 h-4" />
                </button>
            </div>

            <!-- Channel Selector -->
            <div class="p-3 bg-base-200/50 border-b border-base-300 shrink-0">
                <label for="chat_recipient" class="form-label mb-1">کانال گفتگو</label>
                <select id="chat_recipient" wire:model.live="recipientAirlineId" class="select select-bordered select-sm w-full bg-base-100 min-h-[44px]">
                    <option value="">چت عمومی اتاق مسابقه</option>
                    @foreach($rivals as $rival)
                        <option value="{{ $rival->id }}">مذاکره خصوصی با {{ $rival->name }}{{ $rival->is_ai ? ' (' . $rival->aiBadgeLabel() . ')' : '' }}</option>
                    @endforeach
                </select>
            </div>

            <!-- Message Stream -->
            <div x-ref="chatScroll" x-init="scrollBottom()"
                 class="flex-1 p-3.5 overflow-y-auto overscroll-contain space-y-2.5 text-xs">
                @forelse($messages as $m)
                    @php $mine = $airline && $m->sender_airline_id === $airline->id; @endphp
                    <div class="flex flex-col {{ $mine ? 'items-start' : 'items-end' }}">
                        <div class="max-w-[85%] rounded-2xl px-3.5 py-2.5 {{ $mine ? 'bg-amber-500/15 border border-amber-500/35' : 'bg-base-200 border border-base-300' }}">
                            <div class="flex items-center justify-between gap-2 mb-1 flex-wrap">
                                <span class="text-[11px] font-black flex items-center gap-1.5 flex-wrap {{ $mine ? 'text-amber-700 dark:text-amber-400' : 'text-sky-700 dark:text-cyan-400' }}">
                                    <span>{{ $m->sender->name }}</span>
                                    <x-ai-badge :airline="$m->sender" compact />
                                </span>
                                <span class="text-[10px] text-base-content/70 tabular-nums-ltr">
                                    {{ \Morilog\Jalali\Jalalian::fromCarbon($m->created_at)->format('H:i') }}
                                </span>
                            </div>
                            <p class="leading-relaxed text-base-content break-words">{{ $m->body }}</p>
                        </div>
                    </div>
                @empty
                    <div class="flex flex-col items-center justify-center text-center text-base-content/70 py-14 gap-2">
                        <x-icon name="chat" class="w-8 h-8 opacity-40" />
                        <p class="text-xs">هنوز پیامی در این کانال ارسال نشده است.</p>
                        <p class="text-[11px] text-base-content/70">مذاکره برای قرارداد مسیر یا ائتلاف را از همینجا شروع کنید.</p>
                    </div>
                @endforelse
            </div>

            <!-- Composer Form -->
            <form wire:submit="send" novalidate class="p-3 border-t border-base-300 bg-base-200/40 shrink-0 space-y-1.5">
                <div class="flex items-center gap-2">
                    <label for="chat_message_body" class="sr-only">متن پیام</label>
                    <input wire:model="messageBody" id="chat_message_body" type="text" maxlength="500"
                           placeholder="پیام مذاکره بنویسید..."
                           class="input input-bordered input-sm flex-1 min-w-0 bg-base-100 min-h-[44px]" />
                    <button type="submit" wire:loading.attr="disabled" wire:target="send"
                            class="btn btn-warning btn-sm text-slate-950 font-black min-h-[44px] px-4 shrink-0">
                        <span wire:loading.remove wire:target="send">ارسال</span>
                        <span wire:loading wire:target="send" class="loading loading-spinner loading-xs"></span>
                    </button>
                </div>
                <x-input-error :messages="$errors->get('messageBody')" />
            </form>
        </aside>
    @endif
</div>
