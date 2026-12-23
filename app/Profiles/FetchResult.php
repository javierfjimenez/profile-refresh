<?php

namespace App\Profiles;

/** Raw outcome of one upstream call. status null = no HTTP response. */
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

    /** @return array<string, mixed>|null null unless the body is a JSON object */
    public function json(): ?array
    {
        $trimmed = ltrim($this->body);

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
