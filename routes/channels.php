<?php

use App\Models\Airline;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('match.{matchId}', function (User $user, int $matchId): bool {
    return Airline::where('game_match_id', $matchId)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('airline.{airlineId}', function (User $user, int $airlineId): bool {
    return Airline::where('id', $airlineId)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('lobby', function (User $user): bool {
    return $user->exists;
});
