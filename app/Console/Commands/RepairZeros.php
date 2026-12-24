<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** After deploying the fix: make every unproven 0 due now; the next validated answer repairs it. */
class RepairZeros extends Command
{
    protected $signature = 'refresh:repair-zeros {--dry-run : only count}';

    protected $description = 'Schedule profiles whose stored 0 likes was never accepted by the validating writer';

    public function handle(): int
    {
        $suspect = Profile::query()
            ->where('likes', 0)
            ->where(fn ($q) => $q->whereNull('validated_revision')
                ->orWhereColumn('validated_revision', '!=', 'revision')
                ->orWhere('validated_likes', '!=', 0))
            ->whereNotExists(fn ($q) => $q->from('refreshes')->whereColumn('refreshes.active_key', 'profiles.id'));

        $count = (clone $suspect)->count();

        if (! $this->option('dry-run')) {
            $suspect->update(['next_refresh_at' => now(), 'updated_at' => now()]);
        }

        $this->info(($this->option('dry-run') ? 'would schedule' : 'scheduled')." {$count} unproven zero-like profiles");

        return self::SUCCESS;
    }
}
