<?php

namespace App\Refresh;

/**
 * What the job does after an attempt that could not be used.
 */
final readonly class Decision
{
    private function __construct(
        public bool $retry,
        public int $delaySeconds,
        public bool $permanent,
        public bool $pauseAccount,
        public string $reason,
    ) {}

    public static function retry(int $delaySeconds, string $reason, bool $pauseAccount = false): self
    {
        return new self(true, $delaySeconds, false, $pauseAccount, $reason);
    }

    public static function fail(string $reason, bool $permanent, bool $pauseAccount = false, int $pauseSeconds = 0): self
    {
        return new self(false, $pauseSeconds, $permanent, $pauseAccount, $reason);
    }
}
