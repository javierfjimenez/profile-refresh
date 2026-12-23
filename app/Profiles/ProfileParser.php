<?php

namespace App\Profiles;

/**
 * Decides whether an upstream answer can be stored. Pure: no database, no I/O.
 *
 * Accepted shapes (exercise formats):
 *   old: {"likes": 120000, "revision": 10}
 *   new: {"profile": {"likes": 121000}, "revision": 11}
 *
 * Rules:
 *   - only HTTP 200 with a JSON object body is a candidate
 *   - likes must be a JSON integer >= 0; 0 is valid. Missing, null, negative,
 *     decimal, boolean, text and numeric strings ("120000") are rejected.
 *     Rejecting numeric strings is our choice, stricter than the task.
 *   - if both `likes` and `profile.likes` are present they must agree
 *   - revision is required and must be an integer >= 0
 */
final class ProfileParser
{
    public function parse(FetchResult $result): ParsedProfile|ParseFailure
    {
        if ($result->status !== 200) {
            return $this->statusFailure($result);
        }

        $json = $result->json();
        if ($json === null) {
            return $this->invalid('body is not a JSON object');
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
