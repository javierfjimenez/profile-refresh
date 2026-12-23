<?php

namespace App\Profiles;

use Carbon\CarbonImmutable;

/**
 * When a profile should be refreshed next.
 */
final class RefreshScheduler
{
    /** Strictly above this many likes: refresh every 24 h. At or below: 72 h. */
    public const HIGH_LIKES_THRESHOLD = 100_000;

    public const HIGH_LIKES_INTERVAL_HOURS = 24;

    public const DEFAULT_INTERVAL_HOURS = 72;

    public function intervalHours(int $likes): int
    {
        return $likes > self::HIGH_LIKES_THRESHOLD
            ? self::HIGH_LIKES_INTERVAL_HOURS
            : self::DEFAULT_INTERVAL_HOURS;
    }

    public function nextRefreshAt(int $likes, CarbonImmutable $from): CarbonImmutable
    {
        return $from->addHours($this->intervalHours($likes));
    }
}
