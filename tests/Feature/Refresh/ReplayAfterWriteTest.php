<?php

namespace Tests\Feature\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Models\RefreshAttempt;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\UsesRedis;

/** Redelivery of a job whose write already committed (worker died before ack). */
class ReplayAfterWriteTest extends TestCase
{
    use RefreshDatabase, UsesRedis;

    private Profile $profile;

    private Refresh $refresh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();
        Http::preventStrayRequests();
        Http::fake(['exercise.test/profiles/a-001' => Http::response(['profile' => ['likes' => 121000], 'revision' => 11])]);
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));

        $this->profile = Profile::create([
            'account_id' => Account::create(['name' => 'a'])->id, 'username' => 'a-001', 'source' => 'exercise',
            'likes' => 120000, 'revision' => 10,
        ]);
        $this->refresh = app(RefreshScheduler::class)->request($this->profile);
    }

    private function deliver(int $delivery): void
    {
        $job = RefreshProfileJob::for($this->refresh)->withFakeQueueInteractions();
        $job->job->attempts = $delivery;
        app()->call([$job, 'handle']);
    }

    private function snapshot(): array
    {
        return [
            'profile' => $this->profile->fresh()->only(['likes', 'revision', 'validated_likes', 'validated_revision', 'upstream_id', 'data', 'last_success_at', 'last_failure_code', 'next_refresh_at', 'updated_at']),
            'refresh' => $this->refresh->fresh()->only(['status', 'failure_code', 'upstream_attempts', 'finished_at']),
            'profiles' => Profile::count(),
            'refreshes' => Refresh::count(),
            'attempts' => RefreshAttempt::count(),
        ];
    }

    public function test_a_replayed_job_after_its_write_changes_nothing(): void
    {
        $this->deliver(1);
        $afterFirst = $this->snapshot();
        $this->assertSame([121000, 11], [$afterFirst['profile']['likes'], $afterFirst['profile']['revision']]);

        $this->travel(61)->seconds();
        $this->deliver(2);

        $this->assertEquals($afterFirst, $this->snapshot());
        Http::assertSentCount(1);
    }

    public function test_even_if_the_refresh_were_reopened_the_write_is_idempotent(): void
    {
        $this->deliver(1);
        $before = $this->profile->fresh();

        // Bypass the "already finished" guard to exercise the conditional UPDATE alone.
        Refresh::whereKey($this->refresh->id)->update(['status' => Refresh::PENDING, 'active_key' => $this->profile->id]);
        $this->travel(61)->seconds();
        $this->deliver(2);

        $after = $this->profile->fresh();
        $this->assertSame([$before->likes, $before->revision, $before->data], [$after->likes, $after->revision, $after->data]);
        $this->assertSame(['applied', 'unchanged'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
        $this->assertSame(1, Profile::count());
        $this->assertSame(Refresh::SUCCEEDED, $this->refresh->fresh()->status);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['exercise.test/profiles/a-001' => Http::response($body)]);
    }

    public function test_a_replayed_repair_changes_nothing_and_calls_nothing(): void
    {
        // Left by the broken handler: 0 at revision 11, validated values still from revision 10.
        $this->profile->update(['likes' => 0, 'revision' => 11, 'validated_likes' => 120000, 'validated_revision' => 10]);

        $this->deliver(1);
        $afterFirst = $this->snapshot();
        $this->assertSame([121000, 11], [$afterFirst['profile']['likes'], $afterFirst['profile']['revision']]);
        $this->assertSame('repaired', RefreshAttempt::sole()->outcome);

        $this->travel(61)->seconds();
        $this->deliver(2);

        $this->assertEquals($afterFirst, $this->snapshot());
        Http::assertSentCount(1);
    }

    public function test_a_replayed_identity_rejection_changes_nothing_and_calls_nothing(): void
    {
        $this->profile->update(['upstream_id' => '42']);
        $this->answer(['profile' => ['id' => 43, 'likes' => 121000], 'revision' => 11]);

        $this->deliver(1);
        $afterFirst = $this->snapshot();
        $this->assertSame([120000, 'identity_mismatch'], [$afterFirst['profile']['likes'], $afterFirst['profile']['last_failure_code']]);

        $this->travel(61)->seconds();
        $this->deliver(2);

        $this->assertEquals($afterFirst, $this->snapshot());
        Http::assertSentCount(1);
    }
}
