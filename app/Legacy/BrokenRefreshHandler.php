<?php

namespace App\Legacy;

use App\Models\Profile;
use App\Profiles\FetchResult;
use App\Profiles\RefreshHandler;

/**
 * Incident reproduction, kept on purpose. Top-level likes, missing = 0, any
 * status = success, revision written unchecked. Not bound; refuses production.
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
