<?php

namespace App\Refresh;

/** Exponential backoff, equal jitter: delay/2 fixed + random(0, delay/2). */
final class Backoff
{
    /** @param  int  $attempt  1-based */
    public static function seconds(int $attempt, int $baseSeconds, int $capSeconds): int
    {
        $delay = min($capSeconds, $baseSeconds * (2 ** max(0, $attempt - 1)));
        $half = intdiv($delay, 2);

        return max(1, $half + random_int(0, $delay - $half));
    }

    /** Adds 0..$maxSeconds of jitter to a delay the upstream asked for. */
    public static function plusJitter(int $seconds, int $maxSeconds): int
    {
        return max(1, $seconds + random_int(0, $maxSeconds));
    }
}
