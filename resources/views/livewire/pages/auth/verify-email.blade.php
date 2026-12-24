<?php

use App\Livewire\Actions\Logout;
use App\Services\EmailVerificationOtpService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $code = '';

    public int $cooldownSeconds = 0;

    public bool $hasActiveCode = false;

    public function mount(): void
    {
        $user = Auth::user();

        if (! $user) {
            $this->redirect(route('login', absolute: false), navigate: true);

            return;
        }

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);

            return;
        }

        $otp = app(EmailVerificationOtpService::class);
        $this->cooldownSeconds = $otp->cooldownRemainingSeconds($user);
        $this->hasActiveCode = $otp->activeCodeFor($user) !== null;
    }

    public function verifyCode(): void
    {
        $user = Auth::user();

        if (! $user) {
            $this->redirect(route('login', absolute: false), navigate: true);

            return;
        }

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);

            return;
        }

        $this->resetValidation('code');

        $otp = app(EmailVerificationOtpService::class);
        $result = $otp->verifyCode($user, $this->code, request()->ip());

        if (! $result['verified']) {
            $this->addError('code', $result['error_fa'] ?? 'کد تأیید واردشده معتبر نیست.');
            $this->cooldownSeconds = $otp->cooldownRemainingSeconds($user);
            $this->hasActiveCode = $otp->activeCodeFor($user) !== null;
            $this->dispatch('otp-cooldown-updated', seconds: $this->cooldownSeconds);

            return;
        }

        Session::flash('status', 'ایمیل شما با موفقیت تأیید شد.');
        $this->dispatch('game-toast', type: 'success', message: 'ایمیل شما با موفقیت تأیید شد. خوش آمدید!');
        $this->redirectIntended(default: route('dashboard', absolute: false).'?verified=1', navigate: true);
    }

    public function sendVerification(): void
    {
        $user = Auth::user();

        if (! $user) {
            $this->redirect(route('login', absolute: false), navigate: true);

            return;
        }

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);

            return;
        }

        $this->resetValidation('code');

        $otp = app(EmailVerificationOtpService::class);
        $result = $otp->issueCode($user, request()->ip(), true);

        $this->cooldownSeconds = (int) $result['cooldown_remaining'];
        $this->hasActiveCode = $otp->activeCodeFor($user) !== null;
        $this->dispatch('otp-cooldown-updated', seconds: $this->cooldownSeconds);

        if (! $result['sent']) {
            $this->addError('code', $result['message_fa']);
            $this->dispatch('game-toast', type: 'warning', message: $result['message_fa']);

            return;
        }

        $this->code = '';
        Session::flash('status', $result['message_fa']);
        $this->dispatch('game-toast', type: 'success', message: $result['message_fa']);
    }

    public function resendCode(): void
    {
        $this->sendVerification();
    }

    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect('/', navigate: true);
    }
}; ?>

<div
    class="space-y-5"
    x-data="{
        remaining: {{ (int) $cooldownSeconds }},
        timer: null,
        start(seconds) {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
            this.remaining = Math.max(0, parseInt(seconds ?? 0, 10) || 0);
            if (this.remaining > 0) {
                this.timer = setInterval(() => {
                    if (this.remaining > 0) {
                        this.remaining--;
                    }
                    if (this.remaining <= 0 && this.timer) {
                        clearInterval(this.timer);
                        this.timer = null;
                    }
                }, 1000);
            }
        },
        normalizeDigits(val) {
            const map = {
                '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
                '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
                '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
                '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9'
            };
            return String(val || '')
                .replace(/[۰-۹٠-٩]/g, (ch) => map[ch] || ch)
                .replace(/\D+/g, '')
                .slice(0, 6);
        },
        handleInput(e) {
            const clean = this.normalizeDigits(e.target.value);
            if (e.target.value !== clean) {
                e.target.value = clean;
            }
            $wire.set('code', clean, false);
        },
        handlePaste(e) {
            const pasted = (e.clipboardData || window.clipboardData)?.getData('text') || '';
            const clean = this.normalizeDigits(pasted);
            if (clean) {
                e.preventDefault();
                e.target.value = clean;
                $wire.set('code', clean, false);
            }
        },
        init() {
            this.start(this.remaining);
        },
        destroy() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        }
    }"
    @otp-cooldown-updated.window="start($event.detail.seconds)"
>
    <div class="space-y-2">
        <div class="flex items-center gap-2.5">
            <span class="w-9 h-9 rounded-xl bg-amber-400/15 text-amber-500 flex items-center justify-center shrink-0">
                <x-icon name="lock" class="w-5 h-5" />
            </span>
            <div>
                <h2 class="text-xl font-black text-base-content">تأیید آدرس ایمیل</h2>
                <p class="text-[11px] text-base-content/70">کد ۶رقمی یک‌بارمصرف • اعتبار ۱۰ دقیقه</p>
            </div>
        </div>

        <p class="text-xs text-base-content/80 leading-relaxed">
            کد تأیید ۶رقمی به آدرس ایمیل
            <bdi dir="ltr"><code class="px-1.5 py-0.5 rounded bg-base-200 text-amber-700 dark:text-amber-400 font-mono text-[11px]">{{ Auth::user()?->email }}</code></bdi>
            ارسال شده است. کد دریافتی را در کادر زیر وارد کنید.
        </p>
    </div>

    @if (session('status'))
        <div role="status" class="alert alert-success text-xs font-medium py-2.5">
            <x-icon name="check" class="w-4 h-4 shrink-0" />
            <span>{{ session('status') }}</span>
        </div>
    @endif

    @if (config('mail.default') === 'log')
        <div class="rounded-xl border border-info/30 bg-info/10 px-3.5 py-2.5 text-[11px] text-base-content/80 leading-relaxed">
            <span class="font-bold text-info">حالت توسعه محلی (Log Mailer):</span>
            ایمیل تأیید در فایل لاگ سرور (<code class="font-mono" dir="ltr">storage/logs/laravel.log</code>) ثبت شده است.
        </div>
    @endif

    <form wire:submit="verifyCode" novalidate class="space-y-4">
        <div>
            <label for="otp_code" class="form-label flex items-center justify-between">
                <span>کد تأیید ۶رقمی</span>
                <span class="text-[11px] font-normal text-base-content/70">ارقام فارسی یا انگلیسی</span>
            </label>
            <input
                wire:model="code"
                id="otp_code"
                name="code"
                type="text"
                inputmode="numeric"
                maxlength="6"
                autocomplete="one-time-code"
                dir="ltr"
                placeholder="••••••"
                required
                autofocus
                @input="handleInput($event)"
                @paste="handlePaste($event)"
                class="input input-bordered w-full bg-base-100 text-base-content text-center font-mono text-2xl sm:text-3xl font-black tracking-[0.45em] min-h-[56px] focus:border-amber-400"
            />
            <x-input-error :messages="$errors->get('code')" />
        </div>

        <button
            type="submit"
            wire:loading.attr="disabled"
            wire:target="verifyCode"
            class="btn btn-warning w-full text-slate-950 font-black min-h-[46px]"
        >
            <span wire:loading.remove wire:target="verifyCode">تأیید ایمیل و ورود به فرماندهی</span>
            <span wire:loading wire:target="verifyCode" class="inline-flex items-center gap-2">
                <span class="loading loading-spinner loading-xs"></span>
                در حال بررسی کد...
            </span>
        </button>
    </form>

    <div class="pt-3 border-t border-base-300 space-y-3">
        <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2.5">
            <button
                type="button"
                wire:click="sendVerification"
                wire:loading.attr="disabled"
                wire:target="sendVerification,resendCode"
                :disabled="remaining > 0"
                class="btn btn-outline btn-sm min-h-[44px] flex-1"
            >
                <span wire:loading.remove wire:target="sendVerification,resendCode">
                    <span x-show="remaining > 0" x-cloak>
                        ارسال مجدد کد (<span x-text="remaining" class="font-mono" dir="ltr"></span> ثانیه)
                    </span>
                    <span x-show="remaining <= 0">
                        {{ $hasActiveCode ? 'ارسال مجدد کد تأیید' : 'ارسال کد تأیید به ایمیل' }}
                    </span>
                </span>
                <span wire:loading wire:target="sendVerification,resendCode" class="inline-flex items-center gap-2">
                    <span class="loading loading-spinner loading-xs"></span>
                    در حال ارسال...
                </span>
            </button>

            <button
                wire:click="logout"
                type="button"
                class="btn btn-ghost btn-sm min-h-[44px]"
            >
                خروج از حساب
            </button>
        </div>

        <div class="text-xs text-center text-base-content/70">
            آدرس ایمیل را اشتباه وارد کرده‌اید؟
            <a href="{{ route('profile') }}" wire:navigate class="font-bold text-amber-700 dark:text-amber-400 hover:underline">
                ویرایش ایمیل در پروفایل
            </a>
        </div>
    </div>
</div>
