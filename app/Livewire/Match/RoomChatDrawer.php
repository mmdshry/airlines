<?php

namespace App\Livewire\Match;

use App\Events\MatchMessageSent;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Services\DiplomacyService;
use App\Services\GameTickEngine;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class RoomChatDrawer extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public ?Airline $airline = null;

    public bool $isOpen = false;

    public ?int $recipientAirlineId = null; // null = public room chat

    public string $messageBody = '';

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()?->airlineForMatch($match);
    }

    public function toggleDrawer(): void
    {
        $this->isOpen = ! $this->isOpen;
        if ($this->isOpen) {
            $this->markChatAsRead();
            $this->dispatch('chat-scroll-bottom');
        }
    }

    private function markChatAsRead(): void
    {
        if ($this->airline) {
            $this->airline->update(['last_chat_read_at' => now()]);
            $this->dispatch('chat-read');
        }
    }

    public function closeDrawer(): void
    {
        $this->isOpen = false;
    }

    public function send(DiplomacyService $diplomacy): void
    {
        if (! $this->airline) {
            $this->notifyError('شما عضو این اتاق مسابقه نیستید.');

            return;
        }

        $this->validate([
            'messageBody' => ['required', 'string', 'min:1', 'max:500'],
        ], [
            'messageBody.required' => 'لطفاً متن پیام را وارد کنید.',
            'messageBody.max' => 'متن پیام نمی‌تواند بیش از ۵۰۰ کاراکتر باشد.',
        ]);

        try {
            $msg = $diplomacy->sendMessage($this->airline, $this->messageBody, $this->recipientAirlineId ?: null);
            $this->messageBody = '';
            $this->resetErrorBag('messageBody');
            $this->markChatAsRead();
            $this->dispatch('chat-scroll-bottom');
            try {
                event(new MatchMessageSent($msg));
            } catch (\Throwable) {
            }
        } catch (\Throwable $e) {
            $this->addError('messageBody', $e->getMessage());
            $this->notifyError($e->getMessage());
        }
    }

    public function render(GameTickEngine $tickEngine): View
    {
        if ($this->isOpen && $this->match->isSingleplayer()) {
            $tickEngine->tickIfDue($this->match, 5);
        }

        $rivals = $this->airline
            ? $this->match->airlines()->where('id', '!=', $this->airline->id)->get()
            : collect();

        $messages = collect();
        if ($this->airline && $this->isOpen) {
            $q = $this->match->messages()->with(['sender', 'recipient']);
            if ($this->recipientAirlineId) {
                $rid = $this->recipientAirlineId;
                $myId = $this->airline->id;
                $q->where(function ($sub) use ($myId, $rid): void {
                    $sub->where(fn ($x) => $x->where('sender_airline_id', $myId)->where('recipient_airline_id', $rid))
                        ->orWhere(fn ($x) => $x->where('sender_airline_id', $rid)->where('recipient_airline_id', $myId));
                });
            } else {
                $q->whereNull('recipient_airline_id');
            }
            $messages = $q->latest()->limit(30)->get()->reverse()->values();
        }

        return view('livewire.match.room-chat-drawer', [
            'rivals' => $rivals,
            'messages' => $messages,
        ]);
    }
}
