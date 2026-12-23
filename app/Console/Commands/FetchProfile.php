<?php

namespace App\Console\Commands;

use App\Profiles\FixtureSanitizer;
use App\Profiles\MissingApiKey;
use App\Profiles\ProfileSource;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

/**
 * Phase 1: query the upstream once and print what came back.
 * It does not store anything yet.
 */
class FetchProfile extends Command
{
    protected $signature = 'profile:fetch
        {username : OnlyFans username, e.g. madison420ivy}
        {--fresh : Ask FansAPI to bypass its 24 h cache (costs a credit)}
        {--fixture : Save the sanitized 200 response to tests/Fixtures/fansapi/{username}.json}';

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

    private function scalar(mixed $value): string
    {
        return is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value);
    }
}
