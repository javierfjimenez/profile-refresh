<?php

namespace App\Profiles;

/** Returns the raw upstream answer; no validation, no database. */
interface ProfileSource
{
    public function name(): string;

    public function fetch(string $username, bool $fresh = false): FetchResult;
}
