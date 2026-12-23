<?php

namespace Tests\Unit\Refresh;

use App\Models\Refresh;
use App\Profiles\ParseFailure;
use App\Refresh\FailurePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FailurePolicyTest extends TestCase
{
    private function refresh(array $counters = []): Refresh
    {
        $refresh = new Refresh;
        foreach (['rate_limited_count', 'transient_count', 'invalid_count'] as $column) {
            $refresh->{$column} = $counters[$column] ?? 0;
        }

        return $refresh;
    }

    private function decide(string $code, array $counters = [], ?int $retryAfter = null, int $strikes = 0)
    {
        return (new FailurePolicy)->decide(new ParseFailure($code, 'x'), $this->refresh($counters), $retryAfter, $strikes);
    }

    public function test_429_without_retry_after_pauses_the_account_with_exponential_backoff(): void
    {
        $first = $this->decide(ParseFailure::RATE_LIMITED, strikes: 0);
        $this->assertTrue($first->retry);
        $this->assertTrue($first->pauseAccount);
        $this->assertGreaterThanOrEqual(1, $first->delaySeconds);
        $this->assertLessThanOrEqual(2, $first->delaySeconds);

        $fourth = $this->decide(ParseFailure::RATE_LIMITED, strikes: 3);
        $this->assertGreaterThanOrEqual(8, $fourth->delaySeconds);
        $this->assertLessThanOrEqual(16, $fourth->delaySeconds);
    }

    public function test_429_with_retry_after_respects_it_plus_jitter(): void
    {
        $decision = $this->decide(ParseFailure::RATE_LIMITED, retryAfter: 40, strikes: 5);

        $this->assertTrue($decision->pauseAccount);
        $this->assertGreaterThanOrEqual(40, $decision->delaySeconds);
        $this->assertLessThanOrEqual(40 + FailurePolicy::RETRY_AFTER_JITTER_SECONDS, $decision->delaySeconds);
    }

    public static function limits(): array
    {
        return [
            '429: 8 calls' => [ParseFailure::RATE_LIMITED, 'rate_limited_count', FailurePolicy::MAX_RATE_LIMITED],
            '5xx: 5 calls' => [ParseFailure::SERVER_ERROR, 'transient_count', FailurePolicy::MAX_TRANSIENT],
            'timeout: 5 calls' => [ParseFailure::TRANSPORT_ERROR, 'transient_count', FailurePolicy::MAX_TRANSIENT],
            'invalid 200: 2 calls' => [ParseFailure::INVALID_RESPONSE, 'invalid_count', FailurePolicy::MAX_INVALID],
        ];
    }

    #[DataProvider('limits')]
    public function test_each_kind_of_failure_has_its_own_limit(string $code, string $counter, int $max): void
    {
        $this->assertTrue($this->decide($code, [$counter => $max - 2])->retry, 'the call before last is retried');

        $last = $this->decide($code, [$counter => $max - 1]);
        $this->assertFalse($last->retry, "the {$max}th call is the last one");
        $this->assertFalse($last->permanent);
        $this->assertStringEndsWith('_retries_exhausted', $last->reason);
    }

    public function test_limits_are_independent(): void
    {
        $decision = $this->decide(ParseFailure::SERVER_ERROR, ['rate_limited_count' => 7, 'invalid_count' => 1]);

        $this->assertTrue($decision->retry, '429s already seen do not use up the 5xx budget');
    }

    public function test_transient_backoff_grows(): void
    {
        $this->assertLessThanOrEqual(1, $this->decide(ParseFailure::SERVER_ERROR)->delaySeconds);
        $third = $this->decide(ParseFailure::SERVER_ERROR, ['transient_count' => 2])->delaySeconds;
        $this->assertGreaterThanOrEqual(2, $third);
        $this->assertLessThanOrEqual(4, $third);
    }

    public static function permanent(): array
    {
        return [[ParseFailure::NOT_FOUND], [ParseFailure::CLIENT_ERROR], [ParseFailure::UNEXPECTED_STATUS]];
    }

    #[DataProvider('permanent')]
    public function test_permanent_failures_are_not_retried(string $code): void
    {
        $decision = $this->decide($code);

        $this->assertFalse($decision->retry);
        $this->assertTrue($decision->permanent);
        $this->assertFalse($decision->pauseAccount);
    }

    public function test_account_errors_pause_the_account_and_do_not_blame_the_profile(): void
    {
        $decision = $this->decide(ParseFailure::ACCOUNT_ERROR);

        $this->assertFalse($decision->retry);
        $this->assertFalse($decision->permanent, 'the profile is retried later, as a temporary failure');
        $this->assertTrue($decision->pauseAccount);
        $this->assertSame(FailurePolicy::ACCOUNT_PAUSE_SECONDS, $decision->delaySeconds);
    }
}
