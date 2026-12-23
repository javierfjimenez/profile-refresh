<?php

namespace App\Support;

use App\Refresh\RefreshLog;
use Illuminate\Support\Facades\Cache;
use LogicException;

/** One-shot crash points for local/testing only. Inert in any other environment. */
final class Failpoint
{
    public const AFTER_COMMIT = 'after_commit';

    public static function arm(string $name, string $key): void
    {
        if (! self::allowed()) {
            throw new LogicException('Failpoints are only available in local and testing.');
        }

        Cache::put(self::key($name, $key), true, now()->addMinutes(10));
    }

    /** SIGKILLs the current process if armed: no finally, no ack, no cleanup. */
    public static function crashIfArmed(string $name, string $key, array $log = []): void
    {
        if (! self::allowed() || ! Cache::pull(self::key($name, $key))) {
            return;
        }

        RefreshLog::event('failpoint.crash', $log + ['reason' => "{$name}: SIGKILL pid ".getmypid()], 'warning');
        posix_kill(getmypid(), SIGKILL);
    }

    private static function allowed(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    private static function key(string $name, string $key): string
    {
        return "failpoint:{$name}:{$key}";
    }
}
