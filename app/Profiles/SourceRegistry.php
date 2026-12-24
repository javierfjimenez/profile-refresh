<?php

namespace App\Profiles;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** profiles.source -> ProfileSource. */
final class SourceRegistry
{
    public function __construct(private readonly Container $container) {}

    public function for(string $name): ProfileSource
    {
        return match ($name) {
            'fansapi' => $this->container->make(ProfileSource::class),
            'exercise' => $this->container->make(ExerciseHttpSource::class),
            'onlyfans' => $this->container->make(OnlyFansSource::class),
            default => throw new InvalidArgumentException("Unknown profile source [{$name}]."),
        };
    }
}
