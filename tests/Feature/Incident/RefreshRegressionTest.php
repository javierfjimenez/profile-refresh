<?php

namespace Tests\Feature\Incident;

use App\Profiles\RefreshHandler;
use App\Profiles\SafeRefreshHandler;
use App\Models\Account;
use App\Models\Profile;
use App\Profiles\FetchResult;
use App\Support\ResponseFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression tests for the incident. They describe the CORRECT behaviour.
 *
 * Phase 2 ran them against BrokenRefreshHandler: 17 of 19 failed
 * (docs/evidence/03-failing-tests.txt). Since phase 3 they run against the
 * fix. Only handler() changed; no assertion was weakened.
 */
class RefreshRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $lastSuccess;

    private Carbon $now;

    protected function handler(): RefreshHandler
    {
        return app(SafeRefreshHandler::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->lastSuccess = Carbon::parse('2026-12-20 09:00:00');
        $this->now = Carbon::parse('2026-12-23 12:00:00');
        $this->travelTo($this->now);
    }

    public function test_new_format_with_likes_inside_profile_is_accepted(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, ResponseFixture::load('incident/new-format'));

        $this->assertStored($profile, likes: 121000, revision: 11);
        $this->assertCountedAsSuccess($profile);
    }

    public function test_old_format_is_still_accepted(): void
    {
        $profile = $this->profileWith(likes: 119000, revision: 9);

        $this->handler()->handle($profile, ResponseFixture::load('incident/old-format'));

        $this->assertStored($profile, likes: 120000, revision: 10);
        $this->assertCountedAsSuccess($profile);
    }

    public function test_an_explicit_zero_is_valid(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, $this->response(['likes' => 0, 'revision' => 12]));

        $this->assertStored($profile, likes: 0, revision: 12);
        $this->assertCountedAsSuccess($profile);
    }

    public function test_429_without_retry_after_keeps_the_last_valid_profile(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, ResponseFixture::load('incident/rate-limited'));

        $this->assertUnchangedAndFailed($profile);
    }

    public function test_500_with_an_empty_body_keeps_the_last_valid_profile(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, ResponseFixture::load('incident/server-error-empty'));

        $this->assertUnchangedAndFailed($profile);
    }

    public function test_a_200_that_is_not_json_keeps_the_last_valid_profile(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, $this->response('<html>maintenance</html>'));

        $this->assertUnchangedAndFailed($profile);
    }

    public static function invalidLikes(): array
    {
        return [
            'missing likes' => [['revision' => 12]],
            'missing inside profile' => [['profile' => [], 'revision' => 12]],
            'null' => [['likes' => null, 'revision' => 12]],
            'negative' => [['likes' => -5, 'revision' => 12]],
            'negative inside profile' => [['profile' => ['likes' => -5], 'revision' => 12]],
            'decimal' => [['likes' => 120000.5, 'revision' => 12]],
            'boolean' => [['likes' => true, 'revision' => 12]],
            'text' => [['likes' => 'many', 'revision' => 12]],
            'numeric string (our stricter choice)' => [['likes' => '120000', 'revision' => 12]],
            'both formats disagree' => [['likes' => 120000, 'profile' => ['likes' => 121000], 'revision' => 12]],
            'missing revision' => [['likes' => 121000]],
        ];
    }

    #[DataProvider('invalidLikes')]
    public function test_an_invalid_body_keeps_the_last_valid_profile(array $body): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, $this->response($body));

        $this->assertUnchangedAndFailed($profile);
    }

    public function test_an_older_revision_arriving_last_does_not_overwrite_newer_data(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, ResponseFixture::load('incident/new-format'));
        $acceptedAt = $profile->fresh()->last_success_at;

        $this->travel(5)->seconds();
        $this->handler()->handle($profile->fresh(), ResponseFixture::load('incident/old-format'));

        $this->assertStored($profile, likes: 121000, revision: 11);
        $this->assertTrue($profile->fresh()->last_success_at->equalTo($acceptedAt), 'A stale answer must not count as a new success.');
    }

    public function test_handling_the_same_answer_twice_is_harmless(): void
    {
        $profile = $this->profileWith(likes: 120000, revision: 10);

        $this->handler()->handle($profile, ResponseFixture::load('incident/new-format'));
        $this->handler()->handle($profile->fresh(), ResponseFixture::load('incident/new-format'));

        $this->assertStored($profile, likes: 121000, revision: 11);
        $this->assertSame(1, Profile::count());
    }

    private function profileWith(int $likes, int $revision): Profile
    {
        $account = Account::firstOrCreate(['name' => 'account-a']);

        return Profile::create([
            'account_id' => $account->id,
            'username' => 'madison420ivy',
            'source' => 'fixture',
            'likes' => $likes,
            'revision' => $revision,
            'data' => ['likes' => $likes, 'revision' => $revision],
            'last_success_at' => $this->lastSuccess,
        ]);
    }

    private function response(array|string $body, int $status = 200): FetchResult
    {
        return new FetchResult(
            status: $status,
            body: is_array($body) ? json_encode($body) : $body,
            durationMs: 0,
            startedAtMs: 0,
        );
    }

    private function assertStored(Profile $profile, int $likes, int $revision): void
    {
        $fresh = $profile->fresh();
        $this->assertSame($likes, $fresh->likes, 'likes');
        $this->assertSame($revision, $fresh->revision, 'revision');
    }

    private function assertCountedAsSuccess(Profile $profile): void
    {
        $fresh = $profile->fresh();
        $this->assertTrue($fresh->last_success_at->equalTo($this->now), 'last_success_at should move to now');
        $this->assertTrue($fresh->last_attempt_at->equalTo($this->now), 'last_attempt_at should move to now');
    }

    private function assertUnchangedAndFailed(Profile $profile): void
    {
        $fresh = $profile->fresh();
        $this->assertSame(120000, $fresh->likes, 'the last valid likes must survive');
        $this->assertSame(10, $fresh->revision, 'the last valid revision must survive');
        $this->assertSame(['likes' => 120000, 'revision' => 10], $fresh->data, 'the stored profile data must survive');
        $this->assertTrue($fresh->last_success_at->equalTo($this->lastSuccess), 'a failure must not count as a success');
        $this->assertTrue($fresh->last_attempt_at?->equalTo($this->now) ?? false, 'the attempt must be recorded');
        $this->assertTrue($fresh->last_failure_at?->equalTo($this->now) ?? false, 'the failure time must be recorded');
        $this->assertNotNull($fresh->last_failure_code, 'the failure reason must be recorded');
    }
}
