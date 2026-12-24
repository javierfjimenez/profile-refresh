<?php

namespace App\Profiles;

use App\Models\Profile;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Pure validation, no I/O. Only HTTP 200 with a JSON object is parsed.
 * exercise: {"likes": n, "revision": r} | {"profile": {"likes": n}, "revision": r};
 *   both shapes present must agree; revision required int >= 0.
 * fansapi:  {"data": {"favoritedCount": n, ...}, "_meta": {"_cache": {...}}};
 *   no upstream revision, so revision = observation time in ms (see fansApi()).
 * likes: JSON int >= 0; numeric strings rejected on purpose.
 * identity: id and username compared exactly with the stored profile; required for fansapi,
 *   optional for exercise (the incident shapes carry none).
 */
final class ProfileParser
{
    public function parseFor(FetchResult $result, Profile $profile): ParsedProfile|ParseFailure
    {
        return $this->parse($result, $profile->source, $profile->username, $profile->upstream_id);
    }

    public function parse(FetchResult $result, string $source = 'exercise', ?string $username = null, ?string $upstreamId = null): ParsedProfile|ParseFailure
    {
        if ($result->status !== 200) {
            return $this->statusFailure($result);
        }

        $json = $result->json();
        if ($json === null) {
            return $this->invalid('body is not a JSON object');
        }

        if ($source === 'fansapi') {
            return $this->fansApi($json, $result, $username, $upstreamId);
        }

        if ($source === 'onlyfans') {
            // OnlyFans' own API returns the user object at the top level, with no
            // cache metadata, so revision = request start (our clock).
            return $this->profileObject($json, $result->startedAtMs, $username, $upstreamId);
        }

        $nested = is_array($json['profile'] ?? null) ? $json['profile'] : [];
        $identity = $this->identity($json, $nested, $username, $upstreamId, required: false);
        if ($identity instanceof ParseFailure) {
            return $identity;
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

        return new ParsedProfile(likes: $likes, revision: $revision, payload: $json, upstreamId: $identity[0], username: $identity[1]);
    }

    /**
     * Revision = when the data was observed: `_meta._cache.cached_at` on a
     * cache hit, else the request start. Clock-based (provider clock for hits,
     * ours otherwise), so weaker than a provider revision.
     *
     * @param  array<string, mixed>  $json
     */
    private function fansApi(array $json, FetchResult $result, ?string $username, ?string $upstreamId): ParsedProfile|ParseFailure
    {
        $data = $json['data'] ?? null;
        if (! is_array($data) || array_is_list($data)) {
            return $this->invalid('data is not an object');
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

        return $this->profileObject($data, $revision, $username, $upstreamId);
    }

    /**
     * The OnlyFans-shaped user object (favoritedCount, id, username, name),
     * from FansAPI's `data` wrapper or from OnlyFans directly.
     *
     * @param  array<string, mixed>  $data
     */
    private function profileObject(array $data, int $revision, ?string $username, ?string $upstreamId): ParsedProfile|ParseFailure
    {
        if (array_is_list($data)) {
            return $this->invalid('profile is not an object');
        }
        if (! array_key_exists('favoritedCount', $data)) {
            return $this->invalid('favoritedCount is missing');
        }
        if (! is_int($data['favoritedCount'])) {
            return $this->invalid('favoritedCount is not an integer');
        }
        if ($data['favoritedCount'] < 0) {
            return $this->invalid('favoritedCount is negative');
        }

        $identity = $this->identity($data, [], $username, $upstreamId, required: true);
        if ($identity instanceof ParseFailure) {
            return $identity;
        }

        return new ParsedProfile(
            likes: $data['favoritedCount'],
            revision: $revision,
            payload: $data,
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            upstreamId: $identity[0],
            username: $identity[1],
        );
    }

    /**
     * Fields read from $top, or from $nested when $top lacks them; present in both = must agree.
     *
     * @param  array<string, mixed>  $top
     * @param  array<string, mixed>  $nested
     * @return array{0: ?string, 1: ?string}|ParseFailure [upstream id, username]
     */
    private function identity(array $top, array $nested, ?string $expectedUsername, ?string $expectedId, bool $required): array|ParseFailure
    {
        $values = [];
        foreach (['id', 'username'] as $field) {
            $found = array_values(array_filter(
                [$top[$field] ?? null, $nested[$field] ?? null],
                fn ($v) => $v !== null,
            ));
            if (count(array_unique(array_map('strval', array_filter($found, 'is_scalar')))) > 1) {
                return $this->invalid("{$field} and profile.{$field} disagree");
            }
            $values[$field] = $found[0] ?? null;
        }

        [$id, $name] = [$values['id'], $values['username']];

        if ($id === null || $name === null) {
            if ($required) {
                return $this->invalid(($id === null ? 'id' : 'username').' is missing');
            }
        }
        if ($id !== null && ! (is_int($id) && $id > 0) && ! (is_string($id) && preg_match('/^[1-9]\d*$/', $id))) {
            return $this->invalid('id is not a positive integer');
        }
        if ($name !== null && (! is_string($name) || $name === '')) {
            return $this->invalid('username is not a non-empty string');
        }

        $id = $id === null ? null : (string) $id;

        if ($expectedUsername !== null && $name !== null && $name !== $expectedUsername) {
            return new ParseFailure(ParseFailure::IDENTITY_MISMATCH, 'username does not match the stored profile', 200);
        }
        if ($expectedId !== null && $id !== null && $id !== $expectedId) {
            return new ParseFailure(ParseFailure::IDENTITY_MISMATCH, 'upstream id does not match the stored profile', 200);
        }

        return [$id, $name];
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
