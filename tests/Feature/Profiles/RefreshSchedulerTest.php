<?php

namespace Tests\Feature\Profiles;

use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefreshSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private RefreshScheduler $scheduler;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $this->scheduler = app(RefreshScheduler::class);
        $this->account = Account::create(['name' => 'account-a']);
    }

    public static function thresholds(): array
    {
        return [
            '0 likes' => [0, 72],
            '99,999' => [99_999, 72],
            'exactly 100,000 is in the 72 h group' => [100_000, 72],
            '100,001' => [100_001, 24],
            '121,000' => [121_000, 24],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_refresh_interval_depends_on_likes(int $likes, int $hours): void
    {
        $this->assertSame($hours, $this->scheduler->intervalHours($likes));
    }

    public function test_tracking_the_same_username_twice_creates_one_profile(): void
    {
        $first = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');
        $second = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::count());
    }

    public function test_two_requests_for_the_same_profile_create_one_refresh(): void
    {
        $profile = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');

        $first = $this->scheduler->request($profile);
        $second = $this->scheduler->request($profile);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, Refresh::count());
        $this->assertSame($profile->id, $first->active_key);
        $this->assertEquals(now()->addMinutes(RefreshScheduler::REFRESH_TTL_MINUTES), $first->expires_at);
    }

    public function test_a_finished_refresh_allows_a_new_one(): void
    {
        $profile = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');
        $first = $this->scheduler->request($profile);
        $first->update(['status' => Refresh::SUCCEEDED, 'active_key' => null]);

        $this->assertNotNull($this->scheduler->request($profile));
        $this->assertSame(2, Refresh::count());
    }

    public function test_an_expired_refresh_releases_the_profile(): void
    {
        $profile = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');
        $stuck = $this->scheduler->request($profile);

        $this->travel(RefreshScheduler::REFRESH_TTL_MINUTES + 1)->minutes();
        $this->assertSame(1, $this->scheduler->expireOverdue());

        $stuck->refresh();
        $this->assertSame(Refresh::EXPIRED, $stuck->status);
        $this->assertNull($stuck->active_key);
        $this->assertNotNull($this->scheduler->request($profile), 'the profile can be requested again');
    }

    public function test_a_refresh_within_its_ttl_is_not_expired(): void
    {
        $profile = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');
        $this->scheduler->request($profile);

        $this->travel(RefreshScheduler::REFRESH_TTL_MINUTES - 1)->minutes();

        $this->assertSame(0, $this->scheduler->expireOverdue());
    }

    public function test_only_due_profiles_without_pending_work_are_requested(): void
    {
        $new = $this->scheduler->track($this->account, 'never-fetched', 'fansapi');
        $due = $this->scheduler->track($this->account, 'due', 'fansapi');
        $due->update(['next_refresh_at' => now()->subMinute()]);
        $later = $this->scheduler->track($this->account, 'not-due', 'fansapi');
        $later->update(['next_refresh_at' => now()->addHour()]);

        $created = $this->scheduler->requestDue();
        $again = $this->scheduler->requestDue();

        $this->assertEqualsCanonicalizing([$new->id, $due->id], array_map(fn ($r) => $r->profile_id, $created));
        $this->assertSame([], $again, 'pending work is not scheduled twice');
    }

    public function test_postponing_after_a_failure_keeps_last_success(): void
    {
        $profile = $this->scheduler->track($this->account, 'madison420ivy', 'fansapi');
        $profile->update(['last_success_at' => now()->subDays(2), 'next_refresh_at' => now()->subMinute()]);

        $this->scheduler->postponeAfterFailure($profile, permanent: false);
        $this->assertEquals(now()->addHour(), $profile->fresh()->next_refresh_at);

        $this->scheduler->postponeAfterFailure($profile, permanent: true);
        $this->assertEquals(now()->addHours(24), $profile->fresh()->next_refresh_at);
        $this->assertEquals(now()->subDays(2), $profile->fresh()->last_success_at);
    }
}
