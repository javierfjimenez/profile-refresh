<?php

namespace App\Profiles;

/**
 * Something that can return the raw upstream answer for one profile.
 *
 * It only talks to the upstream. It does not validate the body and never
 * touches the database: that is the parser's and the writer's job.
 */
interface ProfileSource
{
    public function name(): string;

    public function fetch(string $username, bool $fresh = false): FetchResult;
}
