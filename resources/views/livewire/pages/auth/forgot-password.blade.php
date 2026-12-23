<?php

use Illuminate\Support\Facades\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    public function sendPasswordResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $status = Password::sendResetLink(
            $this->only('email')
        );

        if ($status != Password::RESET_LINK_SENT) {
            $this->addError('email', __($status));
            $this->dispatch('game-toast', type: 'error', message: __($status));

            return;
        }

        $this->reset('email');

        session()->flash('status', __($status));
        $this->dispatch('game-toast', type: 'success', message: __($status));
    }
}; ?>

<div class="space-y-5">
    <div>
        <h2 class="text-xl font-black text-base-content">بازیابی رمز عبور</h2>
        <p class="text-xs text-base-content/70 mt-1.5 leading-relaxed">
            رمز عبور خود را فراموش کرده‌اید؟ ایمیل حساب خود را وارد کنید تا لینک بازنشانی رمز عبور برایتان ارسال شود.
        </p>
    </div>

    @if (session('status'))
        <div role="status" class="alert alert-success text-xs font-medium py-2.5">
            <x-icon name="check" class="w-4 h-4 shrink-0" />
            <span>{{ session('status') }}</span>
        </div>
    @endif

    <form wire:submit="sendPasswordResetLink" novalidate class="space-y-4">
        <div>
            <label for="email" class="form-label">ایمیل حساب کاربری</label>
            <input wire:model="email" id="email" type="email" name="email" required autofocus autocomplete="username"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('email')" />
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="sendPasswordResetLink"
                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
            <span wire:loading.remove wire:target="sendPasswordResetLink">ارسال لینک بازیابی رمز عبور</span>
            <span wire:loading wire:target="sendPasswordResetLink" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال ارسال...
            </span>
        </button>

        <div class="text-xs text-center pt-3 border-t border-base-300">
            <a href="{{ route('login') }}" wire:navigate class="font-semibold text-amber-700 dark:text-amber-400 hover:underline py-1">
                بازگشت به صفحه ورود
            </a>
        </div>
    </form>
</div>
