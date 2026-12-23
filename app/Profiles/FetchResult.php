<?php

namespace App\Profiles;

/**
 * The raw outcome of one HTTP call to the upstream.
 *
 * `status` is null when no HTTP response arrived (timeout, DNS, refused
 * connection). The body is kept as received so the parser can decide whether
 * it is valid; nothing here assumes a 200 means good data.
 */
final readonly class FetchResult
{
    public function __construct(
        public ?int $status,
        public string $body,
        public int $durationMs,
        public int $startedAtMs,
        public ?int $retryAfterSeconds = null,
        public ?string $transportError = null,
    ) {}

    public function receivedResponse(): bool
    {
        return $this->status !== null;
    }

    /**
     * Decodes the body as a JSON object. Returns null for an empty body,
     * invalid JSON or JSON that is not an object.
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $trimmed = ltrim($this->body);

        // Only a JSON object is a valid answer; "{" also rules out lists,
        // scalars and an empty body without decoding twice.
        if ($trimmed === '' || $trimmed[0] !== '{') {
            return null;
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
