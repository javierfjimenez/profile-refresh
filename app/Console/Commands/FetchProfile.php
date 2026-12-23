<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Refresh;
use App\Profiles\FixtureSanitizer;
use App\Profiles\MissingApiKey;
use App\Profiles\ProfileSource;
use App\Profiles\RefreshScheduler;
use App\Refresh\RefreshDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

/** Prints one upstream answer (stores nothing), or with --queue stores it through Horizon. */
class FetchProfile extends Command
{
    protected $signature = 'profile:fetch
        {username : OnlyFans username, e.g. madison420ivy}
        {--fresh : Ask FansAPI to bypass its 24 h cache (costs a credit)}
        {--fixture : Save the sanitized 200 response to tests/Fixtures/fansapi/{username}.json}
        {--queue : Track the profile and refresh it through the queue instead}
        {--account=fansapi : Account for --queue}
        {--wait=0 : With --queue, seconds to wait for the refresh to finish}';

    protected $description = 'Fetch one profile from the upstream and print the main fields';

    /** Fields shown from `data`, in this order. */
    private const FIELDS = [
        'id', 'username', 'name', 'favoritedCount', 'favoritesCount',
        'postsCount', 'photosCount', 'videosCount', 'subscribersCount',
        'joinDate', 'lastSeen',
    ];

    public function handle(ProfileSource $source, FixtureSanitizer $sanitizer): int
    {
        $username = (string) $this->argument('username');

        if ($this->option('queue')) {
            return $this->queue($username);
        }

        try {
            $result = $source->fetch($username, (bool) $this->option('fresh'));
        } catch (MissingApiKey|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [
            ['source', $source->name()],
            ['http_status', $result->status ?? 'no response'],
            ['duration_ms', $result->durationMs],
        ];

        if ($result->transportError !== null) {
            $rows[] = ['transport_error', $result->transportError];
        }
        if ($result->retryAfterSeconds !== null) {
            $rows[] = ['retry_after_s', $result->retryAfterSeconds];
        }

        $json = $result->json();

        if ($json === null) {
            $rows[] = ['body', $result->body === '' ? '(empty)' : 'not a JSON object ('.strlen($result->body).' bytes)'];
        } else {
            foreach (self::FIELDS as $field) {
                if (Arr::has($json, "data.$field")) {
                    $rows[] = ["data.$field", $this->scalar(Arr::get($json, "data.$field"))];
                }
            }
            foreach (['_meta._cache.is_cached', '_meta._cache.cached_at', '_meta._credits.used', '_meta._rate_limits.remaining_minute', 'error', 'code'] as $path) {
                if (Arr::has($json, $path)) {
                    $rows[] = [$path, $this->scalar(Arr::get($json, $path))];
                }
            }
        }

        $rows[] = ['peak_memory_mb', round(memory_get_peak_usage(true) / 1048576, 1)];

        $this->table(['field', 'value'], $rows);

        if ($this->option('fixture') && $result->status === 200 && $json !== null) {
            $path = base_path("tests/Fixtures/fansapi/{$username}.json");
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, json_encode($sanitizer->sanitize($json), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->info('Fixture saved: '.str_replace(base_path().'/', '', $path));
        }

        if ($result->status === 402) {
            $this->warn('402 Payment Required: stop here, no credits will be bought from this tool.');
        }

        return $result->status === 200 && $json !== null ? self::SUCCESS : self::FAILURE;
    }

    private function queue(string $username): int
    {
        $scheduler = app(RefreshScheduler::class);
        $account = Account::firstOrCreate(['name' => $this->option('account')]);
        $profile = $scheduler->track($account, $username, 'fansapi');

        if ($profile->source !== 'fansapi') {
            $this->error("Profile already tracked with source [{$profile->source}].");

            return self::FAILURE;
        }

        if ($refresh = $scheduler->request($profile)) {
            app(RefreshDispatcher::class)->dispatch($refresh);
            $this->info("queued refresh {$refresh->id}");
        } else {
            $refresh = Refresh::where('active_key', $profile->id)->firstOrFail();
            $this->warn("refresh {$refresh->id} already pending");
        }

        $deadline = microtime(true) + (int) $this->option('wait');
        while ($refresh->refresh()->status === Refresh::PENDING && microtime(true) < $deadline) {
            usleep(250_000);
        }

        $profile->refresh();
        $this->table(['field', 'value'], [
            ['refresh_status', $refresh->status],
            ['refresh_failure', $refresh->failure_code ?? '-'],
            ['upstream_calls', $refresh->upstream_attempts],
            ['likes', $profile->likes ?? '-'],
            ['revision', $profile->revision ?? '-'],
            ['last_success_at', $profile->last_success_at?->toIso8601String() ?? '-'],
            ['next_refresh_at', $profile->next_refresh_at?->toIso8601String() ?? '-'],
        ]);

        return $refresh->status === Refresh::SUCCEEDED ? self::SUCCESS : self::FAILURE;
    }

    private function scalar(mixed $value): string
    {
        return is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value);
    }
}
