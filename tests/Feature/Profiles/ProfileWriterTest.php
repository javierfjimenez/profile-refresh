<?php

namespace Tests\Feature\Profiles;

use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\FetchResult;
use App\Profiles\ProfileParser;
use App\Profiles\ProfileWriter;
use App\Profiles\WriteOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ProfileWriterTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $account = Account::create(['name' => 'account-a']);
        $this->profile = Profile::create([
            'account_id' => $account->id,
            'username' => 'madison420ivy',
            'source' => 'fixture',
            'likes' => 121000,
            'revision' => 11,
            'data' => ['likes' => 121000, 'revision' => 11],
            'last_success_at' => Carbon::parse('2026-12-22 08:00:00'),
            'next_refresh_at' => Carbon::parse('2026-12-23 08:00:00'),
        ]);
    }

    private function write(array|string $body, int $status = 200, ?Refresh $refresh = null): WriteOutcome
    {
        $result = new FetchResult($status, is_array($body) ? json_encode($body) : $body, 42, 0);

        return app(ProfileWriter::class)->write(
            $this->profile, $result, (new ProfileParser)->parse($result), $refresh,
            ['job_uuid' => '00000000-0000-0000-0000-000000000001', 'delivery' => 3],
        );
    }

    private function pendingRefresh(): Refresh
    {
        return Refresh::create([
            'account_id' => $this->profile->account_id,
            'profile_id' => $this->profile->id,
            'status' => Refresh::PENDING,
            'active_key' => $this->profile->id,
            'queued_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function test_a_newer_revision_is_applied_and_scheduled_by_likes(): void
    {
        $this->assertSame(WriteOutcome::Applied, $this->write(['profile' => ['likes' => 122000], 'revision' => 12]));

        $p = $this->profile->fresh();
        $this->assertSame([122000, 12], [$p->likes, $p->revision]);
        $this->assertSame(['profile' => ['likes' => 122000], 'revision' => 12], $p->data);
        $this->assertEquals(now()->addHours(24), $p->next_refresh_at);
    }

    public function test_same_revision_and_likes_is_unchanged_and_counts_as_success(): void
    {
        $this->assertSame(WriteOutcome::Unchanged, $this->write(['likes' => 121000, 'revision' => 11]));

        $p = $this->profile->fresh();
        $this->assertEquals(now(), $p->last_success_at);
        $this->assertEquals(now()->addHours(24), $p->next_refresh_at);
        $this->assertNull($p->last_failure_at);
    }

    public function test_same_revision_with_different_likes_is_a_conflict_and_changes_nothing(): void
    {
        $refresh = $this->pendingRefresh();

        $this->assertSame(WriteOutcome::RevisionConflict, $this->write(['likes' => 999, 'revision' => 11], refresh: $refresh));

        $p = $this->profile->fresh();
        $this->assertSame([121000, 11], [$p->likes, $p->revision]);
        $this->assertEquals(Carbon::parse('2026-12-22 08:00:00'), $p->last_success_at);
        $this->assertSame('revision_conflict', $p->last_failure_code);
        $this->assertSame(Refresh::FAILED, $refresh->fresh()->status);
        $this->assertNull($refresh->fresh()->active_key);
    }

    public function test_an_older_revision_is_stale_and_supersedes_the_refresh(): void
    {
        $refresh = $this->pendingRefresh();

        $this->assertSame(WriteOutcome::Stale, $this->write(['likes' => 120000, 'revision' => 10], refresh: $refresh));

        $p = $this->profile->fresh();
        $this->assertSame([121000, 11], [$p->likes, $p->revision]);
        $this->assertEquals(Carbon::parse('2026-12-22 08:00:00'), $p->last_success_at, 'stale must not count as success');
        $this->assertEquals(Carbon::parse('2026-12-23 08:00:00'), $p->next_refresh_at, 'stale must not reschedule');
        $this->assertEquals(now(), $p->last_attempt_at);
        $this->assertNull($p->last_failure_at, 'stale is not a failure either');
        $this->assertSame(Refresh::SUPERSEDED, $refresh->fresh()->status);
    }

    public function test_a_success_closes_the_refresh_and_records_the_attempt(): void
    {
        $refresh = $this->pendingRefresh();

        $this->write(['likes' => 125000, 'revision' => 12], refresh: $refresh);

        $refresh->refresh();
        $this->assertSame(Refresh::SUCCEEDED, $refresh->status);
        $this->assertNull($refresh->active_key, 'a finished refresh releases the profile');
        $this->assertEquals(now(), $refresh->finished_at);
        $this->assertSame(1, $refresh->upstream_attempts);

        $attempt = $refresh->attempts()->sole();
        $this->assertSame('applied', $attempt->outcome);
        $this->assertSame(200, $attempt->http_status);
        $this->assertSame(12, $attempt->revision);
        $this->assertSame(42, $attempt->duration_ms);
        $this->assertSame(3, $attempt->delivery);
    }

    public function test_failures_are_counted_by_kind_and_leave_the_refresh_pending(): void
    {
        $refresh = $this->pendingRefresh();

        $this->write(['error' => 'Too Many Requests'], 429, $refresh);
        $this->write('', 500, $refresh);
        $this->write(['revision' => 12], 200, $refresh);

        $refresh->refresh();
        $this->assertSame(Refresh::PENDING, $refresh->status, 'retry is the job\'s decision');
        $this->assertSame($this->profile->id, $refresh->active_key);
        $this->assertSame([3, 1, 1, 1], [$refresh->upstream_attempts, $refresh->rate_limited_count, $refresh->transient_count, $refresh->invalid_count]);
        $this->assertSame(['rate_limited', 'server_error', 'invalid_response'], $refresh->attempts()->orderBy('id')->pluck('outcome')->all());

        $p = $this->profile->fresh();
        $this->assertSame([121000, 11], [$p->likes, $p->revision]);
        $this->assertSame('invalid_response', $p->last_failure_code);
        $this->assertSame('likes is missing', $p->last_failure_message);
    }

    public function test_a_finished_refresh_is_not_reopened_by_a_late_write(): void
    {
        $refresh = $this->pendingRefresh();
        $this->write(['likes' => 125000, 'revision' => 12], refresh: $refresh);

        $this->write(['likes' => 120000, 'revision' => 10], refresh: $refresh);

        $this->assertSame(Refresh::SUCCEEDED, $refresh->fresh()->status);
    }
}
