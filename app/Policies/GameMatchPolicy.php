<?php

namespace App\Policies;

use App\Enums\MatchStatusEnum;
use App\Models\GameMatch;
use App\Models\User;

class GameMatchPolicy
{
    public function view(User $user, GameMatch $match): bool
    {
        return true;
    }

    public function start(User $user, GameMatch $match): bool
    {
        if ($match->status !== MatchStatusEnum::LOBBY) {
            return false;
        }

        return $match->created_by_user_id === $user->id || $user->isAdmin();
    }
}
