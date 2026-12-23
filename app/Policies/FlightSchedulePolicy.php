<?php

namespace App\Policies;

use App\Models\FlightSchedule;
use App\Models\User;

class FlightSchedulePolicy
{
    public function manage(User $user, FlightSchedule $schedule): bool
    {
        $airline = $user->airlineForMatch($schedule->game_match_id);

        return $airline !== null && $schedule->airline_id === $airline->id;
    }
}
