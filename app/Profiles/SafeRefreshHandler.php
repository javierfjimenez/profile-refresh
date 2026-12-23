<?php

namespace App\Profiles;

use App\Models\Profile;

/** Parse, then conditional write. */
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
        return $this->writer->write($profile, $result, $this->parser->parse($result, $profile->source, $profile->username));
    }
}
