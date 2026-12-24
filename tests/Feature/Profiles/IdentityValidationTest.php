<?php

namespace Tests\Feature\Profiles;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\UsesRedis;

class IdentityValidationTest extends TestCase
{
    use RefreshDatabase, UsesRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
    }

    private function profile(string $username, ?string $upstreamId): Profile
    {
        return Profile::create([
            'account_id' => Account::firstOrCreate(['name' => 'a'])->id, 'username' => $username, 'source' => 'exercise',
            'upstream_id' => $upstreamId, 'likes' => 120000, 'validated_likes' => 120000, 'validated_revision' => 10, 'revision' => 10,
            'last_success_at' => now()->subDays(3),
        ]);
    }

    private function runJob(Profile $profile, array $body): Refresh
    {
        Http::fake(["exercise.test/profiles/{$profile->username}" => Http::response($body)]);
        $refresh = app(RefreshScheduler::class)->request($profile);
        app()->call([RefreshProfileJob::for($refresh)->withFakeQueueInteractions(), 'handle']);

        return $refresh->fresh();
    }

    private function assertRejected(Profile $profile, Refresh $refresh, string $code, int $retryHours): void
    {
        $profile->refresh();
        $this->assertSame([120000, 10, '42'], [$profile->likes, $profile->revision, $profile->upstream_id ?? '42'], 'nothing written');
        $this->assertSame(Refresh::FAILED, $refresh->status);
        $this->assertSame(1, $refresh->upstream_attempts, 'not retried');
        $this->assertStringStartsWith($code, $refresh->failure_code);
        $this->assertSame($code, $profile->last_failure_code);
        $this->assertTrue($profile->next_refresh_at->equalTo(now()->addHours($retryHours)));
    }

    public function test_the_first_response_binds_the_upstream_id(): void
    {
        $profile = $this->profile('a-001', null);

        $this->runJob($profile, ['profile' => ['id' => 42, 'username' => 'a-001', 'likes' => 121000], 'revision' => 11]);

        $this->assertSame(['42', 121000], [$profile->fresh()->upstream_id, $profile->fresh()->likes]);
    }

    public function test_a_different_upstream_id_is_rejected_without_retry(): void
    {
        $profile = $this->profile('a-001', '42');

        $refresh = $this->runJob($profile, ['profile' => ['id' => 43, 'likes' => 121000], 'revision' => 11]);

        $this->assertRejected($profile, $refresh, 'identity_mismatch', 24);
    }

    public function test_a_different_username_is_rejected_without_retry(): void
    {
        $profile = $this->profile('a-001', '42');

        $refresh = $this->runJob($profile, ['profile' => ['id' => 42, 'username' => 'a-002', 'likes' => 121000], 'revision' => 11]);

        $this->assertRejected($profile, $refresh, 'identity_mismatch', 24);
    }

    public function test_an_upstream_id_owned_by_another_profile_is_rejected(): void
    {
        $this->profile('a-001', '42');
        $other = $this->profile('a-002', null);

        $refresh = $this->runJob($other, ['profile' => ['id' => 42, 'likes' => 121000], 'revision' => 11]);

        $other->refresh();
        $this->assertSame([120000, null], [$other->likes, $other->upstream_id], 'nothing written, id not bound');
        $this->assertSame('identity_conflict', $refresh->failure_code);
        $this->assertSame(1, $refresh->upstream_attempts);
        $this->assertTrue($other->next_refresh_at->equalTo(now()->addHours(24)));
    }

    public function test_the_database_refuses_two_profiles_with_one_upstream_id(): void
    {
        $this->profile('a-001', '42');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->profile('a-002', '42');
    }
}
