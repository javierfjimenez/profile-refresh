<?php

namespace App\Profiles;

use App\Models\Profile;

/**
 * The fix: validate first, then write conditionally.
 */
final class SafeRefreshHandler implements RefreshHandler
{
    public function __construct(
        private readonly ProfileParser $parser,
        private readonly ProfileWriter $writer,
    ) {}

    public function handle(Profile $profile, FetchResult $result): void
    {
        $this->apply($profile, $result);
    }

    public function apply(Profile $profile, FetchResult $result): WriteOutcome
    {
        return $this->writer->write($profile, $result, $this->parser->parse($result));
    }
}
