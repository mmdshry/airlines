<?php

namespace App\Policies;

use App\Models\RouteContract;
use App\Models\User;

class RouteContractPolicy
{
    public function view(User $user, RouteContract $contract): bool
    {
        $airline = $user->airlineForMatch($contract->game_match_id);
        if (! $airline) {
            return false;
        }

        return $contract->proposer_airline_id === $airline->id
            || $contract->target_airline_id === $airline->id
            || $user->isAdmin();
    }

    public function respond(User $user, RouteContract $contract): bool
    {
        $airline = $user->airlineForMatch($contract->game_match_id);
        if (! $airline) {
            return false;
        }

        return $contract->isPendingDecisionBy($airline);
    }

    public function breach(User $user, RouteContract $contract): bool
    {
        $airline = $user->airlineForMatch($contract->game_match_id);
        if (! $airline) {
            return false;
        }

        return $contract->proposer_airline_id === $airline->id
            || $contract->target_airline_id === $airline->id;
    }
}
