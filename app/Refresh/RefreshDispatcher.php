<?php

namespace App\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Models\Refresh;

final class RefreshDispatcher
{
    /** Dispatches after the surrounding transaction commits, never before. */
    public function dispatch(Refresh $refresh): void
    {
        dispatch(RefreshProfileJob::for($refresh))->afterCommit();

        RefreshLog::event('refresh.queued', [
            'account_id' => $refresh->account_id,
            'profile_id' => $refresh->profile_id,
            'refresh_id' => $refresh->id,
        ]);
    }
}
