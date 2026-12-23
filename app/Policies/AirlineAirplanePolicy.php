<?php

namespace App\Policies;

use App\Models\AirlineAirplane;
use App\Models\User;

class AirlineAirplanePolicy
{
    public function operate(User $user, AirlineAirplane $aircraft): bool
    {
        $airline = $user->airlineForMatch($aircraft->game_match_id);

        return $airline !== null && $aircraft->operator_airline_id === $airline->id;
    }

    public function own(User $user, AirlineAirplane $aircraft): bool
    {
        $airline = $user->airlineForMatch($aircraft->game_match_id);

        return $airline !== null && $aircraft->owner_airline_id === $airline->id;
    }
}
