<?php

namespace App\Profiles;

enum WriteOutcome: string
{
    /** Newer revision: data replaced. Counts as a success. */
    case Applied = 'applied';

    /** Same revision, same likes: confirms what is stored. Counts as a success. */
    case Unchanged = 'unchanged';

    /** Same revision, stored 0 never validated (written by the broken handler): replaced. Counts as a success. */
    case Repaired = 'repaired';

    /** Older revision: newer data was already accepted. Not a success, not a failure. */
    case Stale = 'stale';

    /** Same revision, different likes: the upstream broke its own contract. */
    case RevisionConflict = 'revision_conflict';

    /** Upstream id already bound to another profile. */
    case IdentityConflict = 'identity_conflict';

    /** The answer could not be used (HTTP error, timeout or invalid body). */
    case Failed = 'failed';

    /** Closes the refresh as failed and postpones the profile. */
    public function isConflict(): bool
    {
        return $this === self::RevisionConflict || $this === self::IdentityConflict;
    }

    public function isSuccess(): bool
    {
        return in_array($this, [self::Applied, self::Unchanged, self::Repaired], true);
    }
}
