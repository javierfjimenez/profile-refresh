<?php

namespace App\Console\Commands;

use App\Legacy\BrokenRefreshHandler;
use App\Models\Account;
use App\Models\Profile;
use App\Profiles\RefreshHandler;
use App\Profiles\SafeRefreshHandler;
use App\Support\ResponseFixture;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Runs the incident fixtures through the broken handler and prints what it
 * stored. Uses a throwaway in-memory database, never the real one.
 */
class ReproduceBrokenHandler extends Command
{
    protected $signature = 'incident:broken-handler
        {--handler=broken : broken (the incident) or safe (the fix), same cases}';

    protected $description = 'Show what a handler stores for each incident response';

    /** [label, fixture, starting likes, starting revision] */
    private const CASES = [
        ['old format',               'incident/old-format',         120000, 10],
        ['new format (profile.likes)', 'incident/new-format',       120000, 10],
        ['429 without Retry-After',  'incident/rate-limited',       120000, 10],
        ['500 with empty body',      'incident/server-error-empty', 120000, 10],
        ['old answer arrives late',  'incident/old-format',         121000, 11],
    ];

    public function handle(): int
    {
        $handler = match ($this->option('handler')) {
            'broken' => new BrokenRefreshHandler,
            'safe' => app(SafeRefreshHandler::class),
            default => null,
        };
        if (! $handler instanceof RefreshHandler) {
            $this->error('--handler must be broken or safe');

            return self::INVALID;
        }

        $this->useScratchDatabase();
        $this->line('Handler: '.class_basename($handler));

        $account = Account::create(['name' => 'incident-demo']);
        $lastSuccess = Carbon::parse('2026-12-20 09:00:00');
        $rows = [];

        foreach (self::CASES as $i => [$label, $fixture, $likes, $revision]) {
            $profile = Profile::create([
                'account_id' => $account->id,
                'username' => "case-{$i}",
                'source' => 'fixture',
                'likes' => $likes,
                'revision' => $revision,
                'last_success_at' => $lastSuccess,
            ]);

            $result = ResponseFixture::load($fixture);
            Carbon::setTestNow('2026-12-23 12:00:00');
            $handler->handle($profile, $result);
            Carbon::setTestNow();

            $profile->refresh();
            $rows[] = [
                $label,
                $result->status,
                "{$likes} / r{$revision}",
                "{$profile->likes} / r{$profile->revision}",
                $profile->last_success_at->equalTo($lastSuccess) ? 'no' : 'yes',
                $profile->last_failure_at ? 'yes' : 'no',
            ];
        }

        $this->table(
            ['case', 'http', 'before (likes / rev)', 'stored after', 'counted as success', 'failure recorded'],
            $rows,
        );

        return self::SUCCESS;
    }

    private function useScratchDatabase(): void
    {
        config(['database.connections.incident_scratch' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('incident_scratch');
        Artisan::call('migrate', ['--database' => 'incident_scratch', '--force' => true]);
    }
}
