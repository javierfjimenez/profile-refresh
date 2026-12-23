<?php

namespace App\Profiles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use InvalidArgumentException;

/** Exercise-format upstream, served locally by tools/fake-upstream.php. */
final class ExerciseHttpSource implements ProfileSource
{
    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
    ) {}

    public function name(): string
    {
        return 'exercise';
    }

    public function fetch(string $username, bool $fresh = false): FetchResult
    {
        if (! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $username)) {
            throw new InvalidArgumentException('Invalid username.');
        }

        $startedAtMs = (int) floor(microtime(true) * 1000);
        $start = hrtime(true);

        try {
            $response = $this->http
                ->baseUrl(rtrim($this->baseUrl, '/'))
                ->acceptJson()
                ->connectTimeout(FansApiSource::CONNECT_TIMEOUT_SECONDS)
                ->timeout(FansApiSource::TIMEOUT_SECONDS)
                ->get('/profiles/'.$username);
        } catch (ConnectionException $e) {
            return new FetchResult(null, '', intdiv(hrtime(true) - $start, 1_000_000), $startedAtMs, transportError: $e->getMessage());
        }

        $retryAfter = $response->header('Retry-After');

        return new FetchResult(
            status: $response->status(),
            body: $response->body(),
            durationMs: intdiv(hrtime(true) - $start, 1_000_000),
            startedAtMs: $startedAtMs,
            retryAfterSeconds: is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null,
        );
    }
}
