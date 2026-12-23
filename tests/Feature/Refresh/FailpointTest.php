<?php

namespace Tests\Feature\Refresh;

use App\Support\Failpoint;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Tests\TestCase;

class FailpointTest extends TestCase
{
    public function test_it_cannot_be_armed_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(LogicException::class);
        Failpoint::arm(Failpoint::AFTER_COMMIT, 'r1');
    }

    public function test_an_armed_failpoint_is_inert_in_production(): void
    {
        Cache::put('failpoint:after_commit:r1', true);
        $this->app->detectEnvironment(fn () => 'production');

        Failpoint::crashIfArmed(Failpoint::AFTER_COMMIT, 'r1');

        $this->assertTrue(Cache::has('failpoint:after_commit:r1'), 'not consumed, and this process is still alive');
    }

    public function test_an_unarmed_failpoint_does_nothing(): void
    {
        Failpoint::crashIfArmed(Failpoint::AFTER_COMMIT, 'not-armed');

        $this->assertTrue(true, 'this process is still alive');
    }
}
