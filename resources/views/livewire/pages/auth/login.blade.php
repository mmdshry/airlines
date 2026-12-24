<?php

use App\Livewire\Forms\LoginForm;
use App\Services\EmailVerificationOtpService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;

    public function login(): void
    {
        $this->validate();
        $this->form->authenticate();
        Session::regenerate();

        $user = Auth::user();

        if ($user && ! $user->hasVerifiedEmail()) {
            app(EmailVerificationOtpService::class)->ensureActiveCodeIssued($user, request()->ip());
            $this->redirect(route('verification.notice', absolute: false), navigate: true);

            return;
        }

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div class="space-y-5">
    <div>
        <h2 class="text-xl font-black text-base-content">ورود به مرکز فرماندهی</h2>
        @if (app()->environment(['local', 'testing']))
            <p class="text-xs text-base-content/75 mt-1.5 leading-relaxed">
                حساب‌های دمو آماده:
                <bdi dir="ltr"><code class="px-1.5 py-0.5 rounded bg-base-200 text-amber-700 dark:text-amber-400 font-mono text-[11px]">unshields@gmail.com</code></bdi>
                یا
                <bdi dir="ltr"><code class="px-1.5 py-0.5 rounded bg-base-200 text-amber-700 dark:text-amber-400 font-mono text-[11px]">majid@gmail.com</code></bdi>
                (رمز: <bdi dir="ltr"><code class="px-1.5 py-0.5 rounded bg-base-200 text-amber-700 dark:text-amber-400 font-mono text-[11px]">123456789</code></bdi>)
            </p>
        @else
            <p class="text-xs text-base-content/70 mt-1.5 leading-relaxed">
                ایمیل و رمز عبور حساب فرماندهی خود را وارد کنید تا وارد اتاق عملیات شوید.
            </p>
        @endif
    </div>

    @if (session('status'))
        <div role="status" class="alert alert-success text-xs font-medium py-2.5">
            <x-icon name="check" class="w-4 h-4 shrink-0" />
            <span>{{ session('status') }}</span>
        </div>
    @endif

    <form wire:submit="login" novalidate class="space-y-4">
        <div>
            <label for="email" class="form-label">ایمیل</label>
            <input wire:model="form.email" id="email" type="email" name="email" required autofocus autocomplete="username"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('form.email')" />
        </div>

        <div>
            <label for="password" class="form-label">رمز عبور</label>
            <input wire:model="form.password" id="password" type="password" name="password" required autocomplete="current-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('form.password')" />
        </div>

        <label for="remember" class="flex items-center gap-2.5 cursor-pointer text-sm text-base-content/80 min-h-[36px]">
            <input wire:model="form.remember" id="remember" type="checkbox" class="checkbox checkbox-warning checkbox-sm" />
            <span>مرا به خاطر بسپار</span>
        </label>

        <button type="submit" wire:loading.attr="disabled" wire:target="login"
                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
            <span wire:loading.remove wire:target="login">ورود به بازی</span>
            <span wire:loading wire:target="login" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال ورود...
            </span>
        </button>

        <div class="flex flex-wrap items-center justify-between gap-2 text-xs pt-3 border-t border-base-300">
            <a href="{{ route('register') }}" wire:navigate class="font-semibold text-amber-700 dark:text-amber-400 hover:underline py-1">
                حساب ندارید؟ ثبت‌نام کنید
            </a>
            @if (Route::has('password.request'))
                <a href="{{ route('password.request') }}" wire:navigate class="text-base-content/70 hover:text-base-content hover:underline py-1">
                    فراموشی رمز عبور
                </a>
            @endif
        </div>
    </form>
</div>
