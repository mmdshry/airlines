<?php

namespace App\Events;

use App\Models\MatchMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MatchMessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public int $messageId;

    public ?int $recipientAirlineId;

    public function __construct(MatchMessage $message)
    {
        $this->matchId = $message->game_match_id;
        $this->messageId = $message->id;
        $this->recipientAirlineId = $message->recipient_airline_id;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("match.{$this->matchId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'chat.message';
    }
}
