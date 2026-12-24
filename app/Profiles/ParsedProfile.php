<?php

namespace App\Profiles;

/** Validated answer, normalised from any accepted shape. */
final readonly class ParsedProfile
{
    /** @param  array<string, mixed>  $payload  stored in profiles.data */
    public function __construct(
        public int $likes,
        public int $revision,
        public array $payload,
        public ?string $name = null,
        public ?string $upstreamId = null,
        public ?string $username = null,
    ) {}
}
