<?php

namespace App\Console\Commands;

use App\Services\AgentContests;
use Illuminate\Console\Command;

class SettleAgentContests extends Command
{
    protected $signature = 'promotions:settle-contests';

    protected $description = 'Freeze final rankings for ended agent contests';

    public function handle(AgentContests $contests): int
    {
        $this->info("Settled {$contests->settleDue()} contest(s).");

        return self::SUCCESS;
    }
}
