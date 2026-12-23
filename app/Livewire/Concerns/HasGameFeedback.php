<?php

namespace App\Livewire\Concerns;

trait HasGameFeedback
{
    public ?string $modalError = null;

    protected function notifySuccess(string $message, bool $flashForRedirect = false): void
    {
        $this->modalError = null;
        if ($flashForRedirect) {
            session()->flash('success', $message);
        }
        $this->dispatch('game-toast', type: 'success', message: $message);
    }

    protected function notifyError(string $message, bool $showInModal = false, bool $flashForRedirect = false): void
    {
        if ($showInModal) {
            $this->modalError = $message;
        }
        if ($flashForRedirect) {
            session()->flash('error', $message);
        }
        $this->dispatch('game-toast', type: 'error', message: $message);
    }

    protected function notifyInfo(string $message): void
    {
        $this->dispatch('game-toast', type: 'info', message: $message);
    }

    protected function clearModalError(): void
    {
        $this->modalError = null;
    }
}
