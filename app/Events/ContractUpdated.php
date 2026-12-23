<?php

namespace App\Events;

use App\Models\RouteContract;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ContractUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public int $contractId;

    public string $status;

    public function __construct(RouteContract $contract)
    {
        $this->matchId = $contract->game_match_id;
        $this->contractId = $contract->id;
        $this->status = $contract->status->value;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("match.{$this->matchId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'contract.updated';
    }
}
