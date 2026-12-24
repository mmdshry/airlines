<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

new class extends Component
{
    public string $name = '';
    public string $email = '';

    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
        ]);

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        $this->dispatch('profile-updated', name: $user->name);
        $this->dispatch('game-toast', type: 'success', message: 'اطلاعات پروفایل با موفقیت ذخیره شد.');
    }

    public function sendVerification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-code-sent');
        $this->dispatch('game-toast', type: 'success', message: 'کد تأیید ۶رقمی به ایمیل شما ارسال شد.');
    }
}; ?>

<section class="space-y-5">
    <header>
        <h3 class="text-lg font-black text-base-content">اطلاعات پروفایل</h3>
        <p class="mt-1 text-xs sm:text-sm text-base-content/70">
            نام نمایشی و آدرس ایمیل حساب فرماندهی خود را ویرایش کنید.
        </p>
    </header>

    <form wire:submit="updateProfileInformation" novalidate class="space-y-4 max-w-xl">
        <div>
            <label for="profile_name" class="form-label">نام نمایشی</label>
            <input wire:model="name" id="profile_name" name="name" type="text" required autofocus autocomplete="name"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" />
            <x-input-error :messages="$errors->get('name')" />
        </div>

        <div>
            <label for="profile_email" class="form-label">آدرس ایمیل</label>
            <input wire:model="email" id="profile_email" name="email" type="email" required autocomplete="username"
                   class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
            <x-input-error :messages="$errors->get('email')" />

            @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! auth()->user()->hasVerifiedEmail())
                <div class="mt-3 p-3.5 rounded-xl bg-base-200 border border-amber-500/35 text-xs text-base-content/85 space-y-2.5">
                    <p class="leading-relaxed">
                        آدرس ایمیل شما هنوز تأیید نشده است. برای دسترسی کامل به مسابقات، کد تأیید ۶رقمی ارسال‌شده به ایمیلتان را وارد کنید.
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('verification.notice') }}" wire:navigate class="btn btn-sm btn-warning text-slate-950 font-black min-h-[44px]">
                            وارد کردن کد تأیید ۶رقمی
                        </a>
                        <button type="button" wire:click.prevent="sendVerification" class="btn btn-sm btn-outline min-h-[44px]">
                            ارسال مجدد کد تأیید ۶رقمی
                        </button>
                    </div>

                    @if (session('status') === 'verification-code-sent' || session('status') === 'verification-link-sent')
                        <p class="font-semibold text-emerald-700 dark:text-emerald-400">
                            کد تأیید ۶رقمی جدید به ایمیل شما ارسال شد.
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-3 pt-1">
            <button type="submit" wire:loading.attr="disabled" wire:target="updateProfileInformation"
                    class="btn btn-warning text-slate-950 font-black min-h-[44px] px-6">
                <span wire:loading.remove wire:target="updateProfileInformation">ذخیره تغییرات</span>
                <span wire:loading wire:target="updateProfileInformation" class="inline-flex items-center gap-2">
                    <span class="loading loading-spinner loading-xs"></span>
                    در حال ذخیره...
                </span>
            </button>

            <span x-data="{ shown: false, timeout: null }"
                  x-init="@this.on('profile-updated', () => { clearTimeout(timeout); shown = true; timeout = setTimeout(() => { shown = false }, 2500); })"
                  x-show="shown"
                  x-transition.opacity
                  style="display: none;"
                  class="text-xs font-bold text-emerald-700 dark:text-emerald-400 inline-flex items-center gap-1">
                <x-icon name="check" class="w-4 h-4" />
                ذخیره شد.
            </span>
        </div>
    </form>
</section>
