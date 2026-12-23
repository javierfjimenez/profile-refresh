<?php

namespace App\Profiles;

/**
 * A validated upstream answer, normalised from any accepted response shape.
 */
final readonly class ParsedProfile
{
    /**
     * @param  array<string, mixed>  $payload  the profile as received, stored in profiles.data
     */
    public function __construct(
        public int $likes,
        public int $revision,
        public array $payload,
        public ?string $name = null,
        public ?string $upstreamId = null,
    ) {}
}
