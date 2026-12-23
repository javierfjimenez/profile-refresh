<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Profiles\RefreshScheduler;
use App\Refresh\RefreshDispatcher;
use App\Support\Failpoint;
use Illuminate\Console\Command;

class RequestRefresh extends Command
{
    protected $signature = 'refresh:request
        {username}
        {--account=default : account whose quota the refresh uses}
        {--source=exercise : exercise (local fake upstream) or fansapi}
        {--crash-after-commit : local/testing only: SIGKILL the worker after the write commits}';

    protected $description = 'Track a profile and queue a refresh for it now';

    public function handle(RefreshScheduler $scheduler, RefreshDispatcher $dispatcher): int
    {
        $account = Account::firstOrCreate(['name' => $this->option('account')]);
        $profile = $scheduler->track($account, $this->argument('username'), $this->option('source'));

        if ($profile->source !== $this->option('source')) {
            $this->error("Profile already tracked with source [{$profile->source}].");

            return self::FAILURE;
        }

        $refresh = $scheduler->request($profile);

        if ($refresh === null) {
            $this->warn('A refresh is already pending for this profile.');

            return self::SUCCESS;
        }

        if ($this->option('crash-after-commit')) {
            Failpoint::arm(Failpoint::AFTER_COMMIT, $refresh->id);
        }

        $dispatcher->dispatch($refresh);
        $this->info("queued refresh {$refresh->id} for {$profile->username} (profile {$profile->id})");

        return self::SUCCESS;
    }
}
