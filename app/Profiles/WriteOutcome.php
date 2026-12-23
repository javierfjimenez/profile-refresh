<?php

namespace App\Profiles;

enum WriteOutcome: string
{
    /** Newer revision: data replaced. Counts as a success. */
    case Applied = 'applied';

    /** Same revision, same likes: confirms what is stored. Counts as a success. */
    case Unchanged = 'unchanged';

    /** Older revision: newer data was already accepted. Not a success, not a failure. */
    case Stale = 'stale';

    /** Same revision, different likes: the upstream broke its own contract. */
    case RevisionConflict = 'revision_conflict';

    /** The answer could not be used (HTTP error, timeout or invalid body). */
    case Failed = 'failed';

    public function isSuccess(): bool
    {
        return $this === self::Applied || $this === self::Unchanged;
    }
}
