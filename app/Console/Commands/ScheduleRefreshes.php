<?php

namespace App\Console\Commands;

use App\Profiles\RefreshScheduler;
use App\Refresh\RefreshDispatcher;
use Illuminate\Console\Command;

class ScheduleRefreshes extends Command
{
    protected $signature = 'refresh:schedule {--limit=500}';

    protected $description = 'Expire stuck refreshes, then queue one refresh per due profile';

    public function handle(RefreshScheduler $scheduler, RefreshDispatcher $dispatcher): int
    {
        $expired = $scheduler->expireOverdue();
        $created = $scheduler->requestDue((int) $this->option('limit'));

        foreach ($created as $refresh) {
            $dispatcher->dispatch($refresh);
        }

        $this->info("expired={$expired} queued=".count($created));

        return self::SUCCESS;
    }
}
