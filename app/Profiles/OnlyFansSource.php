<?php

namespace App\Profiles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use InvalidArgumentException;

/**
 * Direct, browser-free HTTP to OnlyFans' own API: GET /api2/v2/users/{username},
 * one request, no headless browser.
 *
 * It sends an honest User-Agent and NO forged credentials. OnlyFans gates this
 * endpoint behind a per-request `sign` header (plus `app-token`, `x-bc` and a
 * session), computed by rotating, obfuscated client code; without it the API
 * answers HTTP 400/401. Producing a valid `sign` means reverse-engineering and
 * replicating that anti-bot signing, which this project does not do. The source
 * is wired into the same pipeline and parses a legitimate 200 (parseFor, source
 * 'onlyfans'); it is the signing we decline to forge, not the integration.
 */
final class OnlyFansSource implements ProfileSource
{
    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
        private readonly string $userAgent,
    ) {}

    public function name(): string
    {
        return 'onlyfans';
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
                ->withUserAgent($this->userAgent)
                ->acceptJson()
                ->connectTimeout(FansApiSource::CONNECT_TIMEOUT_SECONDS)
                ->timeout(FansApiSource::TIMEOUT_SECONDS)
                ->get('/api2/v2/users/'.$username);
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
