<?php

namespace App\Legacy;

use App\Models\Profile;
use App\Profiles\FetchResult;
use App\Profiles\RefreshHandler;

/**
 * Reproduction of the handler from the incident. Do not fix it: it exists to
 * show the bug and to run the regression tests against.
 *
 * - reads `likes` from the top level of the JSON body
 * - defaults a missing value to 0
 * - ignores the HTTP status and marks every response as a successful refresh
 * - writes the response's revision without comparing it with the stored one
 *
 * It refuses to exist in production, and nothing binds it in the container.
 */
final class BrokenRefreshHandler implements RefreshHandler
{
    public function __construct()
    {
        if (app()->isProduction()) {
            throw new \LogicException('BrokenRefreshHandler is a reproduction of the incident and cannot run in production.');
        }
    }

    public function handle(Profile $profile, FetchResult $result): void
    {
        $json = json_decode($result->body, true) ?? [];

        $profile->likes = $json['likes'] ?? 0;
        $profile->revision = $json['revision'] ?? $profile->revision;
        $profile->data = $json;
        $profile->last_attempt_at = now();
        $profile->last_success_at = now();
        $profile->save();
    }
}
