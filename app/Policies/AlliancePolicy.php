<?php

namespace App\Policies;

use App\Models\Alliance;
use App\Models\User;

class AlliancePolicy
{
    public function manage(User $user, Alliance $alliance): bool
    {
        $airline = $user->airlineForMatch($alliance->game_match_id);

        return $airline !== null && $alliance->leader_airline_id === $airline->id;
    }
}
