<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Command;

class ShowProfile extends Command
{
    protected $signature = 'profile:show {username}';

    protected $description = 'Show the stored profile, its last refresh and attempts';

    public function handle(): int
    {
        $profile = Profile::with('account')->where('username', $this->argument('username'))->first();

        if ($profile === null) {
            $this->error('Profile not found.');

            return self::FAILURE;
        }

        $date = fn ($value) => $value?->toIso8601String() ?? '-';

        $this->table(['field', 'value'], [
            ['username', $profile->username],
            ['name', $profile->name ?? '-'],
            ['upstream_id', $profile->upstream_id ?? '-'],
            ['account', $profile->account->name],
            ['source', $profile->source],
            ['likes', $profile->likes ?? '-'],
            ['revision', $profile->revision ?? '-'],
            ['last_attempt_at', $date($profile->last_attempt_at)],
            ['last_success_at', $date($profile->last_success_at)],
            ['last_failure_at', $date($profile->last_failure_at)],
            ['last_failure', $profile->last_failure_code ? "{$profile->last_failure_code}: {$profile->last_failure_message}" : '-'],
            ['next_refresh_at', $date($profile->next_refresh_at)],
            ['stored_fields', is_array($profile->data) ? count($profile->data) : 0],
        ]);

        $refresh = $profile->refreshes()->latest('queued_at')->first();
        if ($refresh) {
            $this->line("Last refresh {$refresh->id}: {$refresh->status}".($refresh->failure_code ? " ({$refresh->failure_code})" : ''));
            $this->table(
                ['at', 'delivery', 'outcome', 'http', 'revision', 'ms', 'retry_delay'],
                $refresh->attempts()->orderBy('id')->get()
                    ->map(fn ($a) => [$a->created_at, $a->delivery, $a->outcome, $a->http_status ?? '-', $a->revision ?? '-', $a->duration_ms, $a->retry_delay ?? '-'])
                    ->all(),
            );
        }

        return self::SUCCESS;
    }
}
