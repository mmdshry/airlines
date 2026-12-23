<?php

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

new class extends Component
{
    public string $password = '';
    public bool $confirmingDeletion = false;

    public function openDeletionModal(): void
    {
        $this->resetErrorBag();
        $this->password = '';
        $this->confirmingDeletion = true;
    }

    public function closeDeletionModal(): void
    {
        $this->confirmingDeletion = false;
        $this->password = '';
    }

    public function deleteUser(Logout $logout): void
    {
        $this->validate([
            'password' => ['required', 'string', 'current_password'],
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

<section class="space-y-4">
    <header>
        <h3 class="text-lg font-black text-red-700 dark:text-rose-400">حذف دائم حساب کاربری</h3>
        <p class="mt-1 text-xs sm:text-sm text-base-content/70 leading-relaxed">
            پس از حذف حساب، تمامی سوابق مسابقات، آمار ELO و داده‌های مرتبط برای همیشه پاک می‌شوند و قابل بازیابی نخواهند بود.
        </p>
    </header>

    <button type="button" wire:click="openDeletionModal" class="btn btn-error btn-outline font-bold min-h-[44px]">
        حذف حساب کاربری
    </button>

    @if($confirmingDeletion)
        <div class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/70 backdrop-blur-xs p-4"
             role="dialog" aria-modal="true" aria-labelledby="delete-account-title"
             x-data
             x-on:keydown.escape.window="$wire.closeDeletionModal()"
             wire:click.self="closeDeletionModal">
            <div class="bg-base-100 text-base-content border border-base-300 rounded-2xl shadow-2xl w-full max-w-md max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6 space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <h4 id="delete-account-title" class="text-base sm:text-lg font-black text-red-700 dark:text-rose-400">
                        آیا از حذف حساب خود مطمئن هستید؟
                    </h4>
                    <button type="button" wire:click="closeDeletionModal" aria-label="بستن"
                            class="btn btn-ghost btn-sm btn-square min-h-[40px] min-w-[40px]">
                        <x-icon name="close" class="w-4 h-4" />
                    </button>
                </div>

                <p class="text-xs sm:text-sm text-base-content/75 leading-relaxed">
                    این عملیات غیرقابل بازگشت است. برای تأیید نهایی، رمز عبور فعلی خود را وارد کنید.
                </p>

                <form wire:submit="deleteUser" novalidate class="space-y-4">
                    <div>
                        <label for="delete_account_password" class="form-label">رمز عبور فعلی</label>
                        <input wire:model="password" id="delete_account_password" name="password" type="password"
                               placeholder="رمز عبور خود را وارد کنید"
                               class="input input-bordered w-full bg-base-100 text-base-content min-h-[44px]" dir="ltr" />
                        <x-input-error :messages="$errors->get('password')" />
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-base-300">
                        <button type="button" wire:click="closeDeletionModal" class="btn btn-ghost min-h-[44px]">
                            انصراف
                        </button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="deleteUser"
                                class="btn btn-error font-bold min-h-[44px]">
                            <span wire:loading.remove wire:target="deleteUser">بله، حذف دائمی حساب</span>
                            <span wire:loading wire:target="deleteUser" class="loading loading-spinner loading-xs"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</section>
