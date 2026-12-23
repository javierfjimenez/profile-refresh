<?php

namespace App\Demo;

use App\Jobs\RefreshProfileJob;
use App\Legacy\LegacyRefreshJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use App\Refresh\RefreshLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Two-account workload against tools/fake-upstream.php through Horizon.
 * Account a: 429 without Retry-After for $rateLimitSeconds, then 200. Account b: always 200.
 * Every profile starts at the "last valid" 120000 likes / revision 1.
 */
final class Workload
{
    public const ACCOUNTS = ['a', 'b'];

    public const SEED_LIKES = 120000;

    public function __construct(private readonly RefreshScheduler $scheduler) {}

    /**
     * @param  callable(string): void  $progress
     * @return array<string, mixed>
     */
    public function run(string $mode, array $options, callable $progress): array
    {
        $this->assertReady();
        $this->reset();

        $counts = ['a' => $options['a_jobs'], 'b' => $options['b_jobs']];
        $accounts = [];
        foreach (self::ACCOUNTS as $name) {
            $accounts[$name] = Account::create(['name' => $name]);
            for ($i = 1; $i <= $counts[$name]; $i++) {
                Profile::create([
                    'account_id' => $accounts[$name]->id,
                    'username' => sprintf('%s-%03d', $name, $i),
                    'source' => 'exercise',
                    'likes' => self::SEED_LIKES,
                    'revision' => 1,
                    'data' => ['likes' => self::SEED_LIKES, 'revision' => 1],
                    'last_success_at' => now()->subDays(3),
                ]);
            }
        }

        $t0 = microtime(true);
        $this->writeUpstreamState([
            'latency_ms' => $options['latency_ms'],
            'accounts' => [
                'a' => ['mode' => 'rate_limited', 'until' => (int) ceil($t0) + $options['rate_limit_seconds']],
                'b' => ['mode' => 'ok'],
            ],
        ]);

        // Account a first, so its burst is at the head of the queue.
        $refreshIds = [];
        foreach (self::ACCOUNTS as $name) {
            foreach (Profile::where('account_id', $accounts[$name]->id)->orderBy('username')->get() as $profile) {
                $refresh = $this->scheduler->request($profile);
                $refreshIds[] = $refresh->id;
                dispatch($mode === 'before' ? new LegacyRefreshJob($refresh->id) : RefreshProfileJob::for($refresh));
                RefreshLog::event('refresh.queued', ['account_id' => $profile->account_id, 'profile_id' => $profile->id, 'refresh_id' => $refresh->id]);
            }
        }

        $samples = [];
        $deadline = $t0 + $options['timeout_seconds'];
        do {
            usleep(1_000_000 - (int) ((microtime(true) - $t0) * 1_000_000) % 1_000_000);
            $second = (int) round(microtime(true) - $t0);
            $sample = ['t' => $second];
            foreach ($accounts as $name => $account) {
                $oldest = Refresh::where('account_id', $account->id)->where('status', Refresh::PENDING)->min('queued_at');
                $sample[$name] = $oldest ? round(microtime(true) - CarbonImmutable::parse($oldest)->getTimestamp(), 1) : 0;
                $sample["{$name}_pending"] = Refresh::where('account_id', $account->id)->where('status', Refresh::PENDING)->count();
            }
            $samples[] = $sample;
            $progress(sprintf('t=%3ds  a: %2d pending, oldest %5.1fs | b: %2d pending, oldest %5.1fs',
                $second, $sample['a_pending'], $sample['a'], $sample['b_pending'], $sample['b']));
        } while (($sample['a_pending'] + $sample['b_pending']) > 0 && microtime(true) < $deadline);

        return $this->results($mode, $options, $accounts, $t0, $samples, $refreshIds);
    }

    private function results(string $mode, array $options, array $accounts, float $t0, array $samples, array $refreshIds): array
    {
        $served = $this->servedSince($t0);
        $perAccount = [];

        foreach ($accounts as $name => $account) {
            $profiles = Profile::where('account_id', $account->id)->get();
            $verified = 0;
            $zeroed = 0;
            foreach ($profiles as $profile) {
                $last = $served['last_valid'][$profile->username] ?? null;
                if ($last && $profile->likes === $last['likes'] && $profile->revision === $last['revision']) {
                    $verified++;
                }
                if ($profile->likes === 0) {
                    $zeroed++;
                }
            }

            $refreshes = Refresh::where('account_id', $account->id)->get();
            $finished = $refreshes->whereNotNull('finished_at')->max('finished_at');
            $calls = $served['calls'][$name] ?? 0;

            $perAccount[$name] = [
                'jobs' => $profiles->count(),
                'declared_successes' => $refreshes->where('status', Refresh::SUCCEEDED)->count(),
                'verified_updates' => $verified,
                'profiles_left_at_zero' => $zeroed,
                'profiles_unchanged_from_seed' => $profiles->where('likes', self::SEED_LIKES)->count(),
                'failed' => $refreshes->where('status', Refresh::FAILED)->count(),
                'still_pending' => $refreshes->where('status', Refresh::PENDING)->count(),
                'upstream_calls' => $calls,
                'upstream_429s' => $served['rate_limited'][$name] ?? 0,
                'attempts_per_verified_update' => $verified > 0 ? round($calls / $verified, 2) : 'n/a',
                'max_oldest_waiting_job_s' => max(array_column($samples, $name)),
                'drain_time_s' => $finished ? round(CarbonImmutable::parse($finished)->getTimestamp() - $t0, 1) : null,
                'first_valid_response_s' => isset($served['first_200'][$name]) ? round($served['first_200'][$name] - $t0, 1) : null,
            ];
        }

        return [
            'mode' => $mode,
            'run' => $options['run'],
            'started_at' => CarbonImmutable::createFromTimestamp($t0)->toIso8601String(),
            'options' => $options,
            'machine' => php_uname('s').' '.php_uname('r').' '.php_uname('m').', PHP '.PHP_VERSION,
            'accounts' => $perAccount,
            'samples' => $samples,
            'refresh_ids' => $refreshIds,
        ];
    }

    /** Reads the fake upstream's response log for this run. */
    private function servedSince(float $t0): array
    {
        $out = ['calls' => [], 'rate_limited' => [], 'last_valid' => [], 'first_200' => []];
        $path = config('demo.fake_upstream_log');

        foreach (is_file($path) ? file($path) : [] as $line) {
            $row = json_decode($line, true);
            if (! $row || $row['at'] < $t0) {
                continue;
            }
            $account = $row['account'];
            $out['calls'][$account] = ($out['calls'][$account] ?? 0) + 1;
            if ($row['status'] === 429) {
                $out['rate_limited'][$account] = ($out['rate_limited'][$account] ?? 0) + 1;
            }
            if ($row['status'] === 200 && $row['likes'] !== null) {
                $current = $out['last_valid'][$row['username']] ?? null;
                if ($current === null || $row['revision'] > $current['revision']) {
                    $out['last_valid'][$row['username']] = $row;
                }
                $out['first_200'][$account] = min($out['first_200'][$account] ?? INF, $row['at']);
            }
        }

        return $out;
    }

    private function reset(): void
    {
        $accountIds = Account::whereIn('name', self::ACCOUNTS)->pluck('id');
        $profileIds = Profile::whereIn('account_id', $accountIds)->pluck('id');
        $refreshIds = Refresh::whereIn('profile_id', $profileIds)->pluck('id');

        DB::transaction(function () use ($accountIds, $profileIds, $refreshIds) {
            DB::table('refresh_attempts')->whereIn('refresh_id', $refreshIds)->delete();
            DB::table('refreshes')->whereIn('id', $refreshIds)->delete();
            DB::table('profiles')->whereIn('id', $profileIds)->delete();
            DB::table('accounts')->whereIn('id', $accountIds)->delete();
        });

        app('queue')->connection('redis')->clear('default');
        foreach ($accountIds as $id) {
            Redis::del("account:{$id}:paused_until", "account:{$id}:strikes", "account:{$id}:probe");
        }

        @unlink(config('demo.fake_upstream_log'));
    }

    private function writeUpstreamState(array $state): void
    {
        file_put_contents(config('demo.fake_upstream_state'), json_encode($state, JSON_PRETTY_PRINT));
    }

    private function assertReady(): void
    {
        try {
            Http::timeout(2)->get(rtrim(config('services.exercise_upstream.base_url'), '/').'/profiles/x-1');
        } catch (\Throwable) {
            throw new RuntimeException('Fake upstream is not running. Use tools/run-workload.sh.');
        }

        if (empty(app(\Laravel\Horizon\Contracts\MasterSupervisorRepository::class)->all())) {
            throw new RuntimeException('Horizon is not running. Use tools/run-workload.sh.');
        }
    }
}
