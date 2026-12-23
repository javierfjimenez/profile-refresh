<?php

namespace Tests\Feature\Http;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProfileApiTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->profile = Profile::create([
            'account_id' => Account::create(['name' => 'fansapi'])->id, 'username' => 'madison420ivy',
            'source' => 'fansapi', 'name' => 'Madison Ivy', 'likes' => 617505, 'revision' => 1798050783000,
            'data' => ['id' => 5140520, 'favoritedCount' => 617505],
        ]);
    }

    public function test_show_returns_the_stored_profile(): void
    {
        $this->getJson('/api/profiles/madison420ivy')
            ->assertOk()
            ->assertJsonPath('data.username', 'madison420ivy')
            ->assertJsonPath('data.likes', 617505)
            ->assertJsonPath('data.account', 'fansapi')
            ->assertJsonPath('data.last_failure', null)
            ->assertJsonPath('data.last_refresh', null)
            ->assertJsonPath('data.upstream_data.favoritedCount', 617505);
    }

    public function test_show_includes_the_last_refresh_and_failure(): void
    {
        $this->profile->update(['last_failure_at' => now(), 'last_failure_code' => 'rate_limited', 'last_failure_message' => 'HTTP 429']);
        $refresh = app(RefreshScheduler::class)->request($this->profile);

        $this->getJson('/api/profiles/madison420ivy')
            ->assertOk()
            ->assertJsonPath('data.last_failure.code', 'rate_limited')
            ->assertJsonPath('data.last_refresh.id', $refresh->id)
            ->assertJsonPath('data.last_refresh.status', Refresh::PENDING)
            ->assertJsonPath('data.last_refresh.attempts', []);
    }

    public function test_show_returns_404_for_an_unknown_profile(): void
    {
        $this->getJson('/api/profiles/nobody')->assertNotFound();
    }

    public function test_refresh_queues_a_job(): void
    {
        $response = $this->postJson('/api/profiles/madison420ivy/refresh')
            ->assertStatus(202)
            ->assertJsonPath('queued', true)
            ->assertJsonPath('refresh.status', Refresh::PENDING);

        $this->assertSame(1, Refresh::where('profile_id', $this->profile->id)->count());
        $this->assertSame($response->json('refresh.id'), Refresh::first()->id);
        Queue::assertPushed(RefreshProfileJob::class, 1);
    }

    public function test_refresh_does_not_queue_twice_while_one_is_pending(): void
    {
        $first = $this->postJson('/api/profiles/madison420ivy/refresh')->assertStatus(202)->json('refresh.id');

        $this->postJson('/api/profiles/madison420ivy/refresh')
            ->assertOk()
            ->assertJsonPath('queued', false)
            ->assertJsonPath('reason', 'already_pending')
            ->assertJsonPath('refresh.id', $first);

        $this->assertSame(1, Refresh::count());
        Queue::assertPushed(RefreshProfileJob::class, 1);
    }

    public function test_refresh_never_tracks_an_unknown_username(): void
    {
        $this->postJson('/api/profiles/somebody-else/refresh')->assertNotFound();

        $this->assertSame(1, Profile::count());
        Queue::assertNothingPushed();
    }

    public function test_refresh_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/profiles/madison420ivy/refresh')->assertSuccessful();
        }

        $this->postJson('/api/profiles/madison420ivy/refresh')->assertStatus(429);
    }
}
