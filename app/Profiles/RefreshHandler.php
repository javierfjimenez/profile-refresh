<?php

namespace App\Profiles;

use App\Models\Profile;

/**
 * Applies one upstream answer to a stored profile.
 */
interface RefreshHandler
{
    public function handle(Profile $profile, FetchResult $result): void;
}
