<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $password = '';

    public function confirmPassword(): void
    {
        $this->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->validate([
            'email' => Auth::user()->email,
            'password' => $this->password,
        ])) {
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        session(['auth.password_confirmed_at' => time()]);

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div class="space-y-5">
    <div>
        <h2 class="text-xl font-black text-base-content">تأیید امنیتی رمز عبور</h2>
        <p class="text-xs text-base-content/70 mt-1.5 leading-relaxed">
            این بخش نیازمند تأیید هویت است. لطفاً پیش از ادامه، رمز عبور خود را وارد کنید.
        </p>
    </div>

    <form wire:submit="confirmPassword" novalidate class="space-y-4">
        <div>
            <label for="password" class="form-label">رمز عبور</label>
            <input wire:model="password" id="password" type="password" name="password" required autocomplete="current-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password')" />
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="confirmPassword"
                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
            <span wire:loading.remove wire:target="confirmPassword">تأیید و ادامه</span>
            <span wire:loading wire:target="confirmPassword" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال بررسی...
            </span>
        </button>
    </form>
</div>
