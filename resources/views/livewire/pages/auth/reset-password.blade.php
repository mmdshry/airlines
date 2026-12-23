<?php

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    #[Locked]
    public string $token = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        $this->email = request()->string('email');
    }

    public function resetPassword(): void
    {
        $this->validate([
            'token' => ['required'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ]);

        $status = Password::reset(
            $this->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) {
                $user->forceFill([
                    'password' => Hash::make($this->password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status != Password::PASSWORD_RESET) {
            $this->addError('email', __($status));
            $this->dispatch('game-toast', type: 'error', message: __($status));

            return;
        }

        Session::flash('status', __($status));

        $this->redirectRoute('login', navigate: true);
    }
}; ?>

<div class="space-y-5">
    <div>
        <h2 class="text-xl font-black text-base-content">تنظیم رمز عبور جدید</h2>
        <p class="text-xs text-base-content/70 mt-1.5 leading-relaxed">
            رمز عبور جدید حساب فرماندهی خود را انتخاب و تأیید کنید.
        </p>
    </div>

    <form wire:submit="resetPassword" novalidate class="space-y-4">
        <div>
            <label for="email" class="form-label">ایمیل</label>
            <input wire:model="email" id="email" type="email" name="email" required autofocus autocomplete="username"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('email')" />
        </div>

        <div>
            <label for="password" class="form-label">رمز عبور جدید</label>
            <input wire:model="password" id="password" type="password" name="password" required autocomplete="new-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password')" />
        </div>

        <div>
            <label for="password_confirmation" class="form-label">تکرار رمز عبور جدید</label>
            <input wire:model="password_confirmation" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password_confirmation')" />
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="resetPassword"
                class="btn btn-warning w-full text-slate-950 font-black min-h-[44px]">
            <span wire:loading.remove wire:target="resetPassword">ذخیره رمز عبور جدید</span>
            <span wire:loading wire:target="resetPassword" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال ثبت...
            </span>
        </button>
    </form>
</div>
