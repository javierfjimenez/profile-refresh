<?php

namespace Tests\Unit\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Profiles\FansApiSource;
use App\Refresh\AccountGate;
use Tests\TestCase;

/** Guards HTTP < job < worker < retry_after. */
class TimeoutOrderTest extends TestCase
{
    public function test_timeouts_keep_their_order(): void
    {
        $http = FansApiSource::TIMEOUT_SECONDS;
        $job = (new RefreshProfileJob('x', 0))->timeout;
        $worker = config('horizon.defaults.supervisor-1.timeout');
        $retryAfter = config('queue.connections.redis.retry_after');

        $this->assertSame([10, 20, 30, 60], [$http, $job, $worker, $retryAfter]);
        $this->assertLessThan($job, $http, 'an HTTP call must finish before the job times out');
        $this->assertLessThan($worker, $job, 'the job must time out before the worker gives up on it');
        $this->assertLessThan($retryAfter, $worker, 'Redis must not hand the job to another worker while one is still on it');
    }

    public function test_locks_outlive_the_job_but_not_retry_after(): void
    {
        $job = RefreshProfileJob::TIMEOUT_SECONDS;
        $retryAfter = config('queue.connections.redis.retry_after');

        foreach ([
            'overlap lock' => RefreshProfileJob::OVERLAP_LOCK_SECONDS,
            'account funnel slot' => AccountGate::FUNNEL_RELEASE_AFTER_SECONDS,
        ] as $name => $seconds) {
            $this->assertGreaterThan($job, $seconds, "{$name} must outlive a running job");
            $this->assertLessThan($retryAfter, $seconds, "{$name} must have expired when Redis redelivers after a crash");
        }
    }

    public function test_horizon_runs_a_fixed_pool(): void
    {
        $supervisor = config('horizon.defaults.supervisor-1');

        $this->assertSame('simple', $supervisor['balance']);
        $this->assertSame(4, $supervisor['minProcesses']);
        $this->assertSame(4, $supervisor['maxProcesses']);
        $this->assertSame(1, $supervisor['sleep']);
    }
}
