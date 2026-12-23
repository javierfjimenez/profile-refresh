<?php

namespace Tests\Feature\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use App\Refresh\AccountGate;
use App\Refresh\FailurePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\UsesRedis;

class RefreshProfileJobTest extends TestCase
{
    use RefreshDatabase, UsesRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
    }

    private function profile(string $account, string $username, int $likes = 120000, int $revision = 10): Profile
    {
        return Profile::create([
            'account_id' => Account::firstOrCreate(['name' => $account])->id,
            'username' => $username,
            'source' => 'exercise',
            'likes' => $likes,
            'revision' => $revision,
            'data' => ['likes' => $likes, 'revision' => $revision],
            'last_success_at' => now()->subDays(3),
        ]);
    }

    private function runJob(Profile $profile, ?Refresh $refresh = null): RefreshProfileJob
    {
        $refresh ??= Refresh::where('profile_id', $profile->id)->where('status', Refresh::PENDING)->first()
            ?? app(RefreshScheduler::class)->request($profile);
        $job = RefreshProfileJob::for($refresh)->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    private function upstream(string $username, mixed $body, int $status = 200, array $headers = []): void
    {
        Http::fake(["exercise.test/profiles/{$username}" => Http::response($body, $status, $headers)]);
    }

    public function test_a_valid_answer_is_stored_and_closes_the_refresh(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['profile' => ['likes' => 121000], 'revision' => 11]);

        $job = $this->runJob($profile);

        $job->assertNotReleased();
        $this->assertSame([121000, 11], [$profile->fresh()->likes, $profile->fresh()->revision]);
        $refresh = Refresh::sole();
        $this->assertSame(Refresh::SUCCEEDED, $refresh->status);
        $this->assertSame('applied', $refresh->attempts()->sole()->outcome);
    }

    public function test_a_429_pauses_the_account_and_releases_with_a_delay(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['error' => 'Too Many Requests'], 429);

        $job = $this->runJob($profile);

        $job->assertReleased();
        $this->assertGreaterThanOrEqual(1, $job->job->releaseDelay);
        $this->assertSame('paused', app(AccountGate::class)->admit($profile->account_id)->state);
        $this->assertSame(120000, $profile->fresh()->likes);
        $this->assertSame(Refresh::PENDING, Refresh::sole()->status);
    }

    public function test_retry_after_is_respected(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['error' => 'Too Many Requests'], 429, ['Retry-After' => '30']);

        $job = $this->runJob($profile);

        $this->assertGreaterThanOrEqual(30, $job->job->releaseDelay);
        $this->assertLessThanOrEqual(30 + FailurePolicy::RETRY_AFTER_JITTER_SECONDS, $job->job->releaseDelay);
    }

    public function test_a_paused_account_is_not_called_and_another_account_keeps_working(): void
    {
        $a = $this->profile('a', 'a-1');
        $b = $this->profile('b', 'b-1');
        app(AccountGate::class)->pause($a->account_id, 20);
        $this->upstream('b-1', ['likes' => 125000, 'revision' => 12]);

        $jobA = $this->runJob($a);
        $jobB = $this->runJob($b);

        $jobA->assertReleased();
        $this->assertGreaterThanOrEqual(20, $jobA->job->releaseDelay);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/profiles/b-1'));
        $jobB->assertNotReleased();
        $this->assertSame(125000, $b->fresh()->likes);
        $this->assertSame(0, Refresh::where('profile_id', $a->id)->sole()->upstream_attempts, 'waiting costs no upstream call');
    }

    public function test_after_the_pause_one_probe_reopens_the_account(): void
    {
        $profile = $this->profile('a', 'a-1');
        $gate = app(AccountGate::class);
        $gate->pause($profile->account_id, 2);
        $this->travel(3)->seconds();
        $this->upstream('a-1', ['likes' => 121000, 'revision' => 11]);

        $this->runJob($profile)->assertNotReleased();

        $this->assertSame(0, $gate->strikes($profile->account_id));
        $this->assertSame('open', $gate->admit($profile->account_id)->state);
    }

    public function test_server_errors_are_retried_then_fail_after_the_limit(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', '', 500);
        $refresh = app(RefreshScheduler::class)->request($profile);

        for ($call = 1; $call < FailurePolicy::MAX_TRANSIENT; $call++) {
            $this->runJob($profile, $refresh->fresh())->assertReleased();
        }
        $this->runJob($profile, $refresh->fresh())->assertNotReleased();

        $refresh->refresh();
        $this->assertSame(Refresh::FAILED, $refresh->status);
        $this->assertSame('server_error_retries_exhausted', $refresh->failure_code);
        $this->assertSame(FailurePolicy::MAX_TRANSIENT, $refresh->upstream_attempts);
        $this->assertNull($refresh->active_key);
        $this->assertEquals(now()->addHour(), $profile->fresh()->next_refresh_at, 'temporary failure: try again in 1 h');
        $this->assertEquals(now()->subDays(3), $profile->fresh()->last_success_at);
        $this->assertSame(120000, $profile->fresh()->likes);
    }

    public function test_a_404_fails_at_once_and_postpones_24_hours(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['error' => 'Not Found'], 404);

        $this->runJob($profile)->assertNotReleased();

        $this->assertSame(['failed', 'not_found'], [Refresh::sole()->status, Refresh::sole()->failure_code]);
        $this->assertEquals(now()->addHours(24), $profile->fresh()->next_refresh_at);
    }

    public function test_an_account_error_pauses_the_account_and_fails_the_refresh(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['error' => 'Payment Required'], 402);

        $this->runJob($profile)->assertNotReleased();

        $this->assertSame('account_error', Refresh::sole()->failure_code);
        $this->assertSame('paused', app(AccountGate::class)->admit($profile->account_id)->state);
        $this->assertEquals(now()->addHour(), $profile->fresh()->next_refresh_at, 'not blamed on the profile');
    }

    public function test_an_invalid_200_is_retried_once(): void
    {
        $profile = $this->profile('a', 'a-1');
        $this->upstream('a-1', ['revision' => 12]);
        $refresh = app(RefreshScheduler::class)->request($profile);

        $this->runJob($profile, $refresh)->assertReleased();
        $this->runJob($profile, $refresh->fresh())->assertNotReleased();

        $this->assertSame('invalid_response_retries_exhausted', $refresh->fresh()->failure_code);
        $this->assertSame(120000, $profile->fresh()->likes);
    }

    public function test_a_finished_refresh_is_not_fetched_again(): void
    {
        $profile = $this->profile('a', 'a-1');
        $refresh = app(RefreshScheduler::class)->request($profile);
        $refresh->update(['status' => Refresh::SUCCEEDED, 'active_key' => null]);
        Http::fake();

        $this->runJob($profile, $refresh)->assertNotReleased();

        Http::assertNothingSent();
    }

    public function test_a_job_that_keeps_crashing_its_worker_is_stopped(): void
    {
        $profile = $this->profile('a', 'a-1');
        $refresh = app(RefreshScheduler::class)->request($profile);
        cache()->put("refresh:{$refresh->id}:open_deliveries", RefreshProfileJob::MAX_CRASHED_DELIVERIES);
        Http::fake();

        $this->runJob($profile, $refresh);

        Http::assertNothingSent();
        $this->assertSame('worker_crashed', $refresh->fresh()->failure_code);
    }

    public function test_failed_closes_the_refresh_and_releases_the_profile(): void
    {
        $profile = $this->profile('a', 'a-1');
        $refresh = app(RefreshScheduler::class)->request($profile);

        RefreshProfileJob::for($refresh)->failed(new \RuntimeException('boom'));

        $this->assertSame(['failed', 'job_failed'], [$refresh->fresh()->status, $refresh->fresh()->failure_code]);
        $this->assertNotNull(app(RefreshScheduler::class)->request($profile), 'the profile can be refreshed again');
    }

    public function test_retry_until_is_the_refresh_deadline(): void
    {
        $refresh = app(RefreshScheduler::class)->request($this->profile('a', 'a-1'));

        $this->assertEquals($refresh->expires_at->getTimestamp(), RefreshProfileJob::for($refresh)->retryUntil()->getTimestamp());
    }
}
