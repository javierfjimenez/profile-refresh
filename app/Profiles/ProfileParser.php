<?php

namespace App\Profiles;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Pure validation, no I/O. Only HTTP 200 with a JSON object is parsed.
 * exercise: {"likes": n, "revision": r} | {"profile": {"likes": n}, "revision": r};
 *   both shapes present must agree; revision required int >= 0.
 * fansapi:  {"data": {"favoritedCount": n, ...}, "_meta": {"_cache": {...}}};
 *   no upstream revision, so revision = observation time in ms (see fansApi()).
 * likes: JSON int >= 0; numeric strings rejected on purpose.
 */
final class ProfileParser
{
    public function parse(FetchResult $result, string $source = 'exercise', ?string $username = null): ParsedProfile|ParseFailure
    {
        if ($result->status !== 200) {
            return $this->statusFailure($result);
        }

        $json = $result->json();
        if ($json === null) {
            return $this->invalid('body is not a JSON object');
        }

        if ($source === 'fansapi') {
            return $this->fansApi($json, $result, $username);
        }

        $likes = $this->likes($json);
        if ($likes instanceof ParseFailure) {
            return $likes;
        }

        $revision = $json['revision'] ?? null;
        if (! array_key_exists('revision', $json)) {
            return $this->invalid('revision is missing');
        }
        if (! is_int($revision) || $revision < 0) {
            return $this->invalid('revision is not a non-negative integer');
        }

        return new ParsedProfile(likes: $likes, revision: $revision, payload: $json);
    }

    /**
     * Revision = when the data was observed: `_meta._cache.cached_at` on a
     * cache hit, else the request start. Clock-based (provider clock for hits,
     * ours otherwise), so weaker than a provider revision.
     *
     * @param  array<string, mixed>  $json
     */
    private function fansApi(array $json, FetchResult $result, ?string $username): ParsedProfile|ParseFailure
    {
        $data = $json['data'] ?? null;
        if (! is_array($data) || array_is_list($data)) {
            return $this->invalid('data is not an object');
        }

        if (! array_key_exists('favoritedCount', $data)) {
            return $this->invalid('data.favoritedCount is missing');
        }
        if (! is_int($data['favoritedCount'])) {
            return $this->invalid('data.favoritedCount is not an integer');
        }
        if ($data['favoritedCount'] < 0) {
            return $this->invalid('data.favoritedCount is negative');
        }

        if ($username !== null && strcasecmp((string) ($data['username'] ?? ''), $username) !== 0) {
            return $this->invalid('data.username does not match the requested profile');
        }

        $cache = $json['_meta']['_cache'] ?? [];
        $revision = $result->startedAtMs;

        if (($cache['is_cached'] ?? false) === true) {
            $cachedAt = $cache['cached_at'] ?? null;
            // Checked before parsing: Carbon::parse('') returns "now".
            if (! is_string($cachedAt) || ! preg_match('/^\d{4}-\d{2}-\d{2}T/', $cachedAt)) {
                return $this->invalid('cached response without a valid _meta._cache.cached_at');
            }
            try {
                $revision = (int) CarbonImmutable::parse($cachedAt)->getPreciseTimestamp(3);
            } catch (Throwable) {
                return $this->invalid('cached response without a valid _meta._cache.cached_at');
            }
        }

        return new ParsedProfile(
            likes: $data['favoritedCount'],
            revision: $revision,
            payload: $data,
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            upstreamId: isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function likes(array $json): int|ParseFailure
    {
        $candidates = [];

        if (array_key_exists('likes', $json)) {
            $candidates['likes'] = $json['likes'];
        }

        if (array_key_exists('profile', $json)) {
            if (! is_array($json['profile']) || array_is_list($json['profile']) && $json['profile'] !== []) {
                return $this->invalid('profile is not an object');
            }
            if (array_key_exists('likes', $json['profile'])) {
                $candidates['profile.likes'] = $json['profile']['likes'];
            }
        }

        if ($candidates === []) {
            return $this->invalid('likes is missing');
        }

        foreach ($candidates as $field => $value) {
            if (! is_int($value)) {
                return $this->invalid("{$field} is not an integer");
            }
            if ($value < 0) {
                return $this->invalid("{$field} is negative");
            }
        }

        if (count(array_unique($candidates)) > 1) {
            return $this->invalid('likes and profile.likes disagree');
        }

        return reset($candidates);
    }

    private function statusFailure(FetchResult $result): ParseFailure
    {
        $status = $result->status;

        if ($status === null) {
            return new ParseFailure(ParseFailure::TRANSPORT_ERROR, $result->transportError ?? 'no response');
        }

        $code = match (true) {
            $status === 429 => ParseFailure::RATE_LIMITED,
            $status >= 500 => ParseFailure::SERVER_ERROR,
            in_array($status, [401, 402, 403], true) => ParseFailure::ACCOUNT_ERROR,
            in_array($status, [404, 410], true) => ParseFailure::NOT_FOUND,
            $status >= 400 => ParseFailure::CLIENT_ERROR,
            default => ParseFailure::UNEXPECTED_STATUS,
        };

        return new ParseFailure($code, "HTTP {$status}", $status);
    }

    private function invalid(string $message): ParseFailure
    {
        return new ParseFailure(ParseFailure::INVALID_RESPONSE, $message, 200);
    }
}
