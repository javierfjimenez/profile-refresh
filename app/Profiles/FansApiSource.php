<?php

namespace App\Profiles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use InvalidArgumentException;

/**
 * Reads a public OnlyFans profile through the FansAPI REST endpoint
 * `GET /api/profiles/{username}`. One plain HTTP request, no browser.
 */
final class FansApiSource implements ProfileSource
{
    public const CONNECT_TIMEOUT_SECONDS = 3;

    public const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
    ) {}

    public function name(): string
    {
        return 'fansapi';
    }

    public function fetch(string $username, bool $fresh = false): FetchResult
    {
        if (! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $username)) {
            throw new InvalidArgumentException('Invalid username.');
        }

        if ($this->apiKey === null || $this->apiKey === '') {
            throw MissingApiKey::forFansApi();
        }

        $startedAtMs = (int) floor(microtime(true) * 1000);
        $start = hrtime(true);

        try {
            $response = $this->http
                ->baseUrl(rtrim($this->baseUrl, '/'))
                ->withToken($this->apiKey)
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->get('/api/profiles/'.$username, $fresh ? ['fresh' => 'true'] : []);
        } catch (ConnectionException $e) {
            return new FetchResult(
                status: null,
                body: '',
                durationMs: $this->elapsedMs($start),
                startedAtMs: $startedAtMs,
                transportError: $this->withoutSecrets($e->getMessage()),
            );
        }

        $retryAfter = $response->header('Retry-After');

        return new FetchResult(
            status: $response->status(),
            body: $response->body(),
            durationMs: $this->elapsedMs($start),
            startedAtMs: $startedAtMs,
            retryAfterSeconds: is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null,
        );
    }

    private function elapsedMs(int $start): int
    {
        return intdiv(hrtime(true) - $start, 1_000_000);
    }

    private function withoutSecrets(string $message): string
    {
        return $this->apiKey ? str_replace($this->apiKey, '[redacted]', $message) : $message;
    }
}
