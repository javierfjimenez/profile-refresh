<?php

namespace App\Profiles;

use RuntimeException;

final class MissingApiKey extends RuntimeException
{
    public static function forFansApi(): self
    {
        return new self('FANSAPI_KEY is not set. Add it to .env; it is never read from the command line.');
    }
}
