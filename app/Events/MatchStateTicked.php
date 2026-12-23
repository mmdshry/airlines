<?php

namespace App\Events;

use App\Models\GameMatch;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MatchStateTicked implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public string $gameClock;

    public string $seasonFa;

    public float $fuelIndex;

    public function __construct(GameMatch $match)
    {
        $this->matchId = $match->id;
        $this->gameClock = $match->formattedGameClock();
        $this->seasonFa = $match->current_season->labelFa();
        $this->fuelIndex = (float) $match->global_fuel_index;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("match.{$this->matchId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'match.ticked';
    }
}
