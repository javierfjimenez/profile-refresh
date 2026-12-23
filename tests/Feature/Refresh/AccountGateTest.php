<?php

namespace Tests\Feature\Refresh;

use App\Refresh\AccountGate;
use Tests\TestCase;
use Tests\UsesRedis;

class AccountGateTest extends TestCase
{
    use UsesRedis;

    private AccountGate $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();
        $this->gate = new AccountGate;
    }

    public function test_an_account_starts_open(): void
    {
        $this->assertSame('open', $this->gate->admit(1)->state);
    }

    public function test_a_pause_blocks_only_that_account(): void
    {
        $this->gate->pause(1, 10);

        $admission = $this->gate->admit(1);
        $this->assertSame('paused', $admission->state);
        $this->assertGreaterThanOrEqual(9, $admission->waitSeconds);
        $this->assertLessThanOrEqual(10, $admission->waitSeconds);
        $this->assertSame('open', $this->gate->admit(2)->state);
    }

    public function test_after_the_pause_exactly_one_probe_goes_through(): void
    {
        $this->gate->pause(1, 1);
        $this->travel(2)->seconds();

        $this->assertSame('probe', $this->gate->admit(1)->state);
        $this->assertSame('probe_in_flight', $this->gate->admit(1)->state);
        $this->assertSame('probe_in_flight', $this->gate->admit(1)->state);
    }

    public function test_a_successful_probe_reopens_the_account(): void
    {
        $this->gate->pause(1, 1);
        $this->travel(2)->seconds();
        $this->gate->admit(1);

        $this->gate->recordSuccess(1);

        $this->assertSame(0, $this->gate->strikes(1));
        $this->assertSame('open', $this->gate->admit(1)->state);
    }

    public function test_a_failed_probe_pauses_again_and_counts_a_strike(): void
    {
        $this->gate->pause(1, 1);
        $this->travel(2)->seconds();
        $this->gate->admit(1);

        $this->gate->pause(1, 5);

        $this->assertSame(2, $this->gate->strikes(1));
        $this->assertSame('paused', $this->gate->admit(1)->state);
    }

    public function test_a_burst_of_429s_counts_one_strike(): void
    {
        $this->gate->pause(1, 5);
        $this->gate->pause(1, 3);
        $this->gate->pause(1, 8);

        $this->assertSame(1, $this->gate->strikes(1));
        $this->assertGreaterThanOrEqual(7, $this->gate->admit(1)->waitSeconds, 'the longest pause wins');
    }

    public function test_the_funnel_limits_concurrent_calls_per_account(): void
    {
        $results = [];

        // Hold both slots of account 1 while trying a third call.
        $this->gate->withinLimit(1, function () use (&$results) {
            $this->gate->withinLimit(1, function () use (&$results) {
                $results['third'] = $this->gate->withinLimit(1, fn () => 'ran', fn () => 'full');
                $results['other account'] = $this->gate->withinLimit(2, fn () => 'ran', fn () => 'full');
            }, fn () => $results['second'] = 'full');
        }, fn () => $results['first'] = 'full');

        $this->assertSame(['third' => 'full', 'other account' => 'ran'], $results);
    }
}
