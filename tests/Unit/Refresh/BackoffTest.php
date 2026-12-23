<?php

namespace Tests\Unit\Refresh;

use App\Refresh\Backoff;
use PHPUnit\Framework\TestCase;

class BackoffTest extends TestCase
{
    public function test_equal_jitter_stays_within_half_and_full_delay(): void
    {
        foreach ([1 => 2, 2 => 4, 3 => 8, 4 => 16, 7 => 120, 20 => 120] as $attempt => $full) {
            $seen = [];
            for ($i = 0; $i < 300; $i++) {
                $delay = Backoff::seconds($attempt, 2, 120);
                $this->assertGreaterThanOrEqual(intdiv($full, 2), $delay, "attempt {$attempt}");
                $this->assertLessThanOrEqual($full, $delay, "attempt {$attempt}");
                $seen[$delay] = true;
            }
            $this->assertGreaterThan(1, count($seen), "attempt {$attempt} must be randomised");
        }
    }

    public function test_never_zero(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->assertGreaterThanOrEqual(1, Backoff::seconds(1, 1, 1));
            $this->assertGreaterThanOrEqual(1, Backoff::plusJitter(0, 0));
        }
    }

    public function test_retry_after_is_respected_plus_bounded_jitter(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $delay = Backoff::plusJitter(30, 3);
            $this->assertGreaterThanOrEqual(30, $delay);
            $this->assertLessThanOrEqual(33, $delay);
        }
    }
}
