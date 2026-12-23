<?php

namespace App\Legacy;

use App\Models\Profile;
use App\Profiles\FetchResult;

/**
 * Applies one upstream answer to a stored profile.
 */
interface RefreshHandler
{
    public function handle(Profile $profile, FetchResult $result): void;
}
