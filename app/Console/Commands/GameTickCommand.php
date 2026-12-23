<?php

namespace App\Console\Commands;

use App\Services\GameTickEngine;
use Illuminate\Console\Command;

class GameTickCommand extends Command
{
    protected $signature = 'game:tick {--minutes= : Force elapsed game minutes for testing/simulation}';

    protected $description = 'Advance all active Airlines matches: demand pools, flights, transit hubs, leases, events, and Net Worth.';

    public function handle(GameTickEngine $engine): int
    {
        $forced = $this->option('minutes') !== null ? (int) $this->option('minutes') : null;
        $count = $engine->tickAllMatches($forced);
        $this->info("Processed {$count} active match(es).");

        return self::SUCCESS;
    }
}
