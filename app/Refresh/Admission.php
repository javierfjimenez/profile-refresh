<?php

namespace App\Refresh;

final readonly class Admission
{
    private function __construct(public string $state, public int $waitSeconds = 0) {}

    public static function open(): self
    {
        return new self('open');
    }

    public static function probe(): self
    {
        return new self('probe');
    }

    public static function probeInFlight(): self
    {
        return new self('probe_in_flight');
    }

    public static function paused(int $seconds): self
    {
        return new self('paused', max(1, $seconds));
    }

    public function mayCallUpstream(): bool
    {
        return $this->state === 'open' || $this->state === 'probe';
    }
}
