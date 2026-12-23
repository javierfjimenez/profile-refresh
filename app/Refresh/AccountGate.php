<?php

namespace App\Refresh;

use Illuminate\Contracts\Redis\LimiterTimeoutException;
use Illuminate\Support\Facades\Redis;

/**
 * Per-account isolation in Redis: concurrency funnel, pause after 429,
 * single probe when the pause ends (success reopens, 429 extends the pause).
 */
final class AccountGate
{
    public const CONCURRENCY_PER_ACCOUNT = 2;

    /** > job timeout, < retry_after. */
    public const FUNNEL_RELEASE_AFTER_SECONDS = 25;

    /** Short wait for a slot: a healthy account frees one in ~latency; bouncing cost seconds. */
    public const FUNNEL_WAIT_SECONDS = 1;

    public const PROBE_TTL_SECONDS = 25;

    public function admit(int $accountId): Admission
    {
        $pausedUntilMs = (int) Redis::get($this->key($accountId, 'paused_until'));
        $nowMs = $this->nowMs();

        if ($pausedUntilMs > $nowMs) {
            return Admission::paused((int) ceil(($pausedUntilMs - $nowMs) / 1000));
        }

        if ($this->strikes($accountId) > 0) {
            // Half-open: one probe at a time.
            $won = Redis::set($this->key($accountId, 'probe'), '1', 'EX', self::PROBE_TTL_SECONDS, 'NX');

            return $won ? Admission::probe() : Admission::probeInFlight();
        }

        return Admission::open();
    }

    /** Paused accounts never reach the funnel, so the wait only applies to working ones. */
    public function withinLimit(int $accountId, callable $callback, callable $whenFull): mixed
    {
        try {
            return Redis::funnel($this->key($accountId, 'concurrency'))
                ->limit(self::CONCURRENCY_PER_ACCOUNT)
                ->releaseAfter(self::FUNNEL_RELEASE_AFTER_SECONDS)
                ->block(self::FUNNEL_WAIT_SECONDS)
                ->then($callback);
        } catch (LimiterTimeoutException) {
            return $whenFull();
        }
    }

    public function pause(int $accountId, int $seconds): void
    {
        $nowMs = $this->nowMs();
        $current = (int) Redis::get($this->key($accountId, 'paused_until'));

        // One strike per burst: only count when the account was open.
        if ($current <= $nowMs) {
            Redis::incr($this->key($accountId, 'strikes'));
        }

        Redis::set($this->key($accountId, 'paused_until'), (string) max($current, $nowMs + $seconds * 1000));
        Redis::del($this->key($accountId, 'probe'));
    }

    public function recordSuccess(int $accountId): void
    {
        if ($this->strikes($accountId) > 0) {
            Redis::del($this->key($accountId, 'strikes'), $this->key($accountId, 'paused_until'), $this->key($accountId, 'probe'));
        }
    }

    public function strikes(int $accountId): int
    {
        return (int) Redis::get($this->key($accountId, 'strikes'));
    }

    public function pausedUntilMs(int $accountId): ?int
    {
        $value = Redis::get($this->key($accountId, 'paused_until'));

        return $value === null || $value === false ? null : (int) $value;
    }

    private function key(int $accountId, string $suffix): string
    {
        return "account:{$accountId}:{$suffix}";
    }

    private function nowMs(): int
    {
        return (int) floor(now()->getPreciseTimestamp(3));
    }
}
