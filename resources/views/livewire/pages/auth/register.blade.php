<?php

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    public function register(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ]);

        $validated['password'] = Hash::make($validated['password']);
        event(new Registered($user = User::create($validated)));
        Auth::login($user);

        $this->redirect(route('verification.notice', absolute: false), navigate: true);
    }
}; ?>

<div class="space-y-5">
    <div>
        <h2 class="text-xl font-black text-base-content">ثبت‌نام فرمانده جدید</h2>
        <p class="text-xs text-base-content/70 mt-1.5 leading-relaxed">
            حساب شما با امتیاز اولیه ۱۰۰۰ ELO ساخته می‌شود و یک کد تأیید ۶رقمی برای فعال‌سازی حساب به ایمیل شما ارسال خواهد شد.
        </p>
    </div>

    <form wire:submit="register" novalidate class="space-y-4">
        <div>
            <label for="name" class="form-label">نام نمایشی</label>
            <input wire:model="name" id="name" type="text" required autofocus autocomplete="name"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" />
            <x-input-error :messages="$errors->get('name')" />
        </div>

        <div>
            <label for="email" class="form-label">ایمیل</label>
            <input wire:model="email" id="email" type="email" required autocomplete="username"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('email')" />
        </div>

        <div>
            <label for="password" class="form-label">رمز عبور</label>
            <input wire:model="password" id="password" type="password" required autocomplete="new-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password')" />
        </div>

        <div>
            <label for="password_confirmation" class="form-label">تکرار رمز عبور</label>
            <input wire:model="password_confirmation" id="password_confirmation" type="password" required autocomplete="new-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password_confirmation')" />
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="register"
                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
            <span wire:loading.remove wire:target="register">ساخت حساب کاربری</span>
            <span wire:loading wire:target="register" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال ثبت‌نام...
            </span>
        </button>

        <div class="text-xs text-center pt-3 border-t border-base-300">
            <a href="{{ route('login') }}" wire:navigate class="font-semibold text-amber-700 dark:text-amber-400 hover:underline py-1">
                قبلاً ثبت‌نام کرده‌اید؟ وارد شوید
            </a>
        </div>
    </form>
</div>
