<?php

namespace App\Legacy;

use App\Models\Refresh;
use App\Profiles\SourceRegistry;
use App\Refresh\RefreshLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** "Before" job for demo:workload: one call, BrokenRefreshHandler, always declared a success. */
class LegacyRefreshJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 20;

    public function __construct(public readonly string $refreshId) {}

    public function handle(SourceRegistry $sources): void
    {
        $refresh = Refresh::with('profile')->findOrFail($this->refreshId);
        $profile = $refresh->profile;

        $result = $sources->for($profile->source)->fetch($profile->username);
        (new BrokenRefreshHandler)->handle($profile, $result);

        DB::table('refreshes')->where('id', $refresh->id)->update([
            'status' => Refresh::SUCCEEDED,
            'active_key' => null,
            'upstream_attempts' => DB::raw('upstream_attempts + 1'),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        RefreshLog::event('refresh.finished', [
            'account_id' => $refresh->account_id,
            'profile_id' => $profile->id,
            'refresh_id' => $refresh->id,
            'job_uuid' => $this->job?->uuid(),
            'delivery' => $this->attempts(),
            'upstream_attempt' => 1,
            'outcome' => 'declared_success',
            'http_status' => $result->status,
            'duration_ms' => $result->durationMs,
        ]);
    }
}
