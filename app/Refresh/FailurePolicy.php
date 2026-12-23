<?php

namespace App\Refresh;

use App\Models\Refresh;
use App\Profiles\ParseFailure;

/**
 * Limits count upstream calls (refreshes.*_count), not attempts():
 * release() increments attempts() even when no call was made.
 */
final class FailurePolicy
{
    public const MAX_RATE_LIMITED = 8;

    public const MAX_TRANSIENT = 5;

    public const MAX_INVALID = 2;

    public const RATE_LIMIT_BASE_SECONDS = 2;

    public const RATE_LIMIT_CAP_SECONDS = 120;

    public const RETRY_AFTER_JITTER_SECONDS = 3;

    public const TRANSIENT_BASE_SECONDS = 1;

    public const TRANSIENT_CAP_SECONDS = 30;

    public const INVALID_DELAY_SECONDS = 30;

    public const ACCOUNT_PAUSE_SECONDS = 900;

    /** @param  Refresh  $refresh  counters before this attempt */
    public function decide(ParseFailure $failure, Refresh $refresh, ?int $retryAfter, int $accountStrikes): Decision
    {
        return match ($failure->code) {
            ParseFailure::RATE_LIMITED => $this->rateLimited($refresh->rate_limited_count + 1, $retryAfter, $accountStrikes + 1),
            ParseFailure::SERVER_ERROR, ParseFailure::TRANSPORT_ERROR => $refresh->transient_count + 1 < self::MAX_TRANSIENT
                ? Decision::retry(Backoff::seconds($refresh->transient_count + 1, self::TRANSIENT_BASE_SECONDS, self::TRANSIENT_CAP_SECONDS), $failure->code)
                : Decision::fail($failure->code.'_retries_exhausted', permanent: false),
            ParseFailure::INVALID_RESPONSE => $refresh->invalid_count + 1 < self::MAX_INVALID
                ? Decision::retry(Backoff::plusJitter(self::INVALID_DELAY_SECONDS, 10), $failure->code)
                : Decision::fail('invalid_response_retries_exhausted', permanent: false),
            // Key/credits/ban: pause the account, retry the profile later.
            ParseFailure::ACCOUNT_ERROR => Decision::fail($failure->code, permanent: false, pauseAccount: true, pauseSeconds: self::ACCOUNT_PAUSE_SECONDS),
            default => Decision::fail($failure->code, permanent: true),
        };
    }

    private function rateLimited(int $count, ?int $retryAfter, int $strikes): Decision
    {
        if ($count >= self::MAX_RATE_LIMITED) {
            return Decision::fail('rate_limited_retries_exhausted', permanent: false);
        }

        $delay = $retryAfter !== null
            ? Backoff::plusJitter($retryAfter, self::RETRY_AFTER_JITTER_SECONDS)
            : Backoff::seconds($strikes, self::RATE_LIMIT_BASE_SECONDS, self::RATE_LIMIT_CAP_SECONDS);

        return Decision::retry($delay, ParseFailure::RATE_LIMITED, pauseAccount: true);
    }
}
