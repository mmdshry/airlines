<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => ['required', 'string', 'current_password'],
                'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        $this->dispatch('password-updated');
        $this->dispatch('game-toast', type: 'success', message: 'رمز عبور با موفقیت تغییر یافت.');
    }
}; ?>

<section class="space-y-5">
    <header>
        <h3 class="text-lg font-black text-base-content">تغییر رمز عبور</h3>
        <p class="mt-1 text-xs sm:text-sm text-base-content/70">
            برای حفظ امنیت حساب کاربری، از رمز عبور قوی و منحصر‌به‌فرد استفاده کنید.
        </p>
    </header>

    <form wire:submit="updatePassword" novalidate class="space-y-4 max-w-xl">
        <div>
            <label for="update_password_current_password" class="form-label">رمز عبور فعلی</label>
            <input wire:model="current_password" id="update_password_current_password" name="current_password" type="password"
                   autocomplete="current-password" class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('current_password')" />
        </div>

        <div>
            <label for="update_password_password" class="form-label">رمز عبور جدید</label>
            <input wire:model="password" id="update_password_password" name="password" type="password"
                   autocomplete="new-password" class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password')" />
        </div>

        <div>
            <label for="update_password_password_confirmation" class="form-label">تکرار رمز عبور جدید</label>
            <input wire:model="password_confirmation" id="update_password_password_confirmation" name="password_confirmation" type="password"
                   autocomplete="new-password" class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('password_confirmation')" />
        </div>

        <div class="flex flex-wrap items-center gap-3 pt-1">
            <button type="submit" wire:loading.attr="disabled" wire:target="updatePassword"
                    class="btn btn-primary font-bold min-h-[44px] px-6">
                <span wire:loading.remove wire:target="updatePassword">به‌روزرسانی رمز عبور</span>
                <span wire:loading wire:target="updatePassword" class="inline-flex items-center gap-2">
                    <span class="loading loading-spinner loading-xs"></span>
                    در حال ثبت...
                </span>
            </button>

            <span x-data="{ shown: false, timeout: null }"
                  x-init="@this.on('password-updated', () => { clearTimeout(timeout); shown = true; timeout = setTimeout(() => { shown = false }, 2500); })"
                  x-show="shown"
                  x-transition.opacity
                  style="display: none;"
                  class="text-xs font-bold text-emerald-700 dark:text-emerald-400 inline-flex items-center gap-1">
                <x-icon name="check" class="w-4 h-4" />
                رمز عبور تغییر کرد.
            </span>
        </div>
    </form>
</section>
