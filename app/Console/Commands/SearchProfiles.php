<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Command;

class SearchProfiles extends Command
{
    protected $signature = 'profile:search {text}';

    protected $description = 'Search stored profiles by username or name (Laravel Scout)';

    public function handle(): int
    {
        $results = Profile::search($this->argument('text'))->take(20)->get();

        $this->table(
            ['username', 'name', 'likes', 'last_success_at'],
            $results->map(fn (Profile $p) => [$p->username, $p->name ?? '-', $p->likes ?? '-', $p->last_success_at?->toIso8601String() ?? '-'])->all(),
        );

        return self::SUCCESS;
    }
}
