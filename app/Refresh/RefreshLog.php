<?php

namespace App\Refresh;

use Illuminate\Support\Facades\Log;

/** One JSON line per state change. Whitelisted fields only: no headers, keys or bodies. */
final class RefreshLog
{
    private const FIELDS = [
        'account_id', 'profile_id', 'refresh_id', 'job_uuid', 'delivery', 'upstream_attempt',
        'outcome', 'http_status', 'duration_ms', 'revision', 'retry_delay', 'reason',
    ];

    public static function event(string $event, array $context, string $level = 'info'): void
    {
        $fields = array_intersect_key($context, array_flip(self::FIELDS));

        Log::channel('refresh')->log($level, $event, ['event' => $event] + $fields);
    }
}
