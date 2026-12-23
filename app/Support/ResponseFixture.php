<?php

namespace App\Support;

use App\Profiles\FetchResult;
use InvalidArgumentException;

/**
 * Loads a recorded upstream answer from tests/Fixtures.
 *
 * A fixture is {"status": int, "headers": {...}, "json": {...}} or, for bodies
 * that are not JSON (empty, HTML), {"status": int, "raw": "..."}.
 */
final class ResponseFixture
{
    public static function load(string $name): FetchResult
    {
        $path = base_path("tests/Fixtures/{$name}.json");

        if (! is_file($path)) {
            throw new InvalidArgumentException("Fixture not found: {$name}");
        }

        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $headers = array_change_key_case($fixture['headers'] ?? [], CASE_LOWER);
        $body = array_key_exists('json', $fixture)
            ? json_encode($fixture['json'], JSON_UNESCAPED_SLASHES)
            : (string) ($fixture['raw'] ?? '');

        return new FetchResult(
            status: $fixture['status'],
            body: $body,
            durationMs: 0,
            startedAtMs: 0,
            retryAfterSeconds: isset($headers['retry-after']) ? (int) $headers['retry-after'] : null,
        );
    }
}
