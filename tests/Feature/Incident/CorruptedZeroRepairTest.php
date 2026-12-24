<?php

namespace Tests\Feature\Incident;

use App\Jobs\RefreshProfileJob;
use App\Legacy\BrokenRefreshHandler;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use App\Support\ResponseFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\UsesRedis;

/** A 0 left by the broken handler at the same revision is repaired; a validated 0 is kept. */
class CorruptedZeroRepairTest extends TestCase
{
    use RefreshDatabase, UsesRedis;

    private array $body = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();
        Http::preventStrayRequests();
        // One stub reading $body: re-faking would stack stubs and keep the first.
        Http::fake(['exercise.test/profiles/a-001' => fn () => Http::response($this->body)]);
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
    }

    private function validProfile(): Profile
    {
        return Profile::create([
            'account_id' => Account::create(['name' => 'a'])->id, 'username' => 'a-001', 'source' => 'exercise',
            'likes' => 120000, 'validated_likes' => 120000, 'validated_revision' => 10, 'revision' => 10,
            'last_success_at' => now()->subDays(3), 'next_refresh_at' => now()->subMinute(),
        ]);
    }

    /** What the incident left behind. */
    private function corruptWith(Profile $profile, string $fixture): Profile
    {
        (new BrokenRefreshHandler)->handle($profile, ResponseFixture::load($fixture));

        return $profile->fresh();
    }

    private function upstream(array $body): void
    {
        $this->body = $body;
    }

    private function runJob(Profile $profile): Refresh
    {
        $refresh = app(RefreshScheduler::class)->request($profile);
        app()->call([RefreshProfileJob::for($refresh)->withFakeQueueInteractions(), 'handle']);

        return $refresh->fresh();
    }

    public function test_the_new_format_zero_is_repaired_at_the_same_revision(): void
    {
        $profile = $this->corruptWith($this->validProfile(), 'incident/new-format');
        $this->assertSame([0, 11, false], [$profile->likes, $profile->revision, $profile->likesAreValidated()], 'corrupted');

        $this->upstream(['profile' => ['likes' => 121000], 'revision' => 11]);
        $refresh = $this->runJob($profile);

        $profile->refresh();
        $this->assertSame([121000, 11, true], [$profile->likes, $profile->revision, $profile->likesAreValidated()]);
        $this->assertSame(121000, $refresh->attempts()->sole()->likes, 'attempt records the accepted value');
        $this->assertSame(Refresh::SUCCEEDED, $refresh->status);
        $this->assertSame('repaired', $refresh->attempts()->sole()->outcome);
        $this->assertTrue($profile->next_refresh_at->equalTo(now()->addHours(24)), '> 100,000 likes: 24 h');
    }

    public function test_the_zero_written_after_a_429_is_repaired(): void
    {
        $profile = $this->corruptWith($this->validProfile(), 'incident/rate-limited');
        $this->assertSame([0, 10], [$profile->likes, $profile->revision], 'corrupted, revision kept');

        $this->upstream(['likes' => 120000, 'revision' => 10]);
        $refresh = $this->runJob($profile);

        $this->assertSame(120000, $profile->fresh()->likes);
        $this->assertSame('repaired', $refresh->attempts()->sole()->outcome);
    }

    public function test_a_validated_zero_is_kept_and_the_conflict_is_not_requeued(): void
    {
        $profile = $this->validProfile();
        $this->upstream(['likes' => 0, 'revision' => 11]);
        $this->runJob($profile);
        $this->assertSame([0, 11, true], [$profile->fresh()->likes, $profile->fresh()->revision, $profile->fresh()->likesAreValidated()]);

        $this->travel(4)->days();
        $this->upstream(['likes' => 121000, 'revision' => 11]);
        $refresh = $this->runJob($profile);

        $profile->refresh();
        $this->assertSame(0, $profile->likes, 'legitimate zero kept');
        $this->assertSame(Refresh::FAILED, $refresh->status);
        $this->assertSame('revision_conflict', $refresh->failure_code);
        $this->assertTrue($profile->next_refresh_at->equalTo(now()->addHour()), 'postponed, not due');
        $this->assertSame([], app(RefreshScheduler::class)->requestDue(), 'scheduler does not re-queue it');
    }

    public function test_an_unvalidated_non_zero_is_not_overwritten_at_the_same_revision(): void
    {
        $profile = $this->validProfile();
        $profile->update(['likes' => 5000, 'revision' => 11]);

        $this->upstream(['likes' => 121000, 'revision' => 11]);
        $refresh = $this->runJob($profile);

        $this->assertSame(5000, $profile->fresh()->likes, 'only the 0 signature is repaired');
        $this->assertSame('revision_conflict', $refresh->failure_code);
    }

    public function test_an_explicit_zero_at_the_same_revision_confirms_and_validates(): void
    {
        $profile = $this->corruptWith($this->validProfile(), 'incident/new-format');

        $this->upstream(['profile' => ['likes' => 0], 'revision' => 11]);
        $refresh = $this->runJob($profile);

        $profile->refresh();
        $this->assertSame([0, true], [$profile->likes, $profile->likesAreValidated()]);
        $this->assertSame('unchanged', $refresh->attempts()->sole()->outcome);
    }

    public function test_an_older_revision_never_repairs(): void
    {
        $profile = $this->corruptWith($this->validProfile(), 'incident/new-format');

        $this->upstream(['likes' => 120000, 'revision' => 10]);
        $refresh = $this->runJob($profile);

        $this->assertSame(0, $profile->fresh()->likes, 'stale stays stale');
        $this->assertSame(Refresh::SUPERSEDED, $refresh->status);
    }
}
