<?php

namespace Tests\Feature\Profiles;

use App\Models\Profile;
use App\Models\Refresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\UsesRedis;

/** profile:fetch --queue with the real madison420ivy response; no network. */
class LiveProfileFlowTest extends TestCase
{
    use RefreshDatabase, UsesRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRedis();

        Http::preventStrayRequests();
        config(['services.fansapi.key' => 'test-key-not-real', 'services.fansapi.base_url' => 'https://fansapi.test']);
    }

    private function fixtureResponse()
    {
        return Http::response(file_get_contents(base_path('tests/Fixtures/fansapi/madison420ivy.json')), 200, ['Content-Type' => 'application/json']);
    }

    private function fakeFixture(): void
    {
        Http::fake(['fansapi.test/api/profiles/madison420ivy' => $this->fixtureResponse()]);
    }

    public function test_the_queue_stores_the_real_profile(): void
    {
        $this->fakeFixture();

        $this->artisan('profile:fetch', ['username' => 'madison420ivy', '--queue' => true])
            ->expectsOutputToContain('succeeded')
            ->assertSuccessful();

        $profile = Profile::sole();
        $this->assertSame(['fansapi', 617505, '5140520', 'Madison Ivy'], [$profile->source, $profile->likes, $profile->upstream_id, $profile->name]);
        $this->assertSame(1798050783000, $profile->revision);
        $this->assertSame(617505, $profile->data['favoritedCount']);
        $this->assertEquals(now()->addHours(24)->startOfSecond(), $profile->next_refresh_at->startOfSecond(), '617,505 > 100,000: 24 h');
        Http::assertSentCount(1);
    }

    public function test_the_same_cached_answer_again_is_unchanged_not_a_new_row(): void
    {
        $this->fakeFixture();

        $this->artisan('profile:fetch', ['username' => 'madison420ivy', '--queue' => true])->assertSuccessful();
        $this->artisan('profile:fetch', ['username' => 'madison420ivy', '--queue' => true])->assertSuccessful();

        $this->assertSame(1, Profile::count());
        $this->assertSame(2, Refresh::where('status', Refresh::SUCCEEDED)->count());
        $this->assertSame(['applied', 'unchanged'], Refresh::orderBy('queued_at')->get()->map(fn ($r) => $r->attempts()->sole()->outcome)->all());
    }

    public function test_show_and_search_read_the_stored_profile(): void
    {
        $this->fakeFixture();

        $this->artisan('profile:fetch', ['username' => 'madison420ivy', '--queue' => true])->assertSuccessful();

        $this->artisan('profile:show', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('617505')
            ->expectsOutputToContain('applied')
            ->assertSuccessful();

        $this->artisan('profile:search', ['text' => 'Madison'])
            ->expectsOutputToContain('madison420ivy')
            ->assertSuccessful();

        $this->artisan('profile:search', ['text' => 'nobody'])
            ->doesntExpectOutputToContain('madison420ivy')
            ->assertSuccessful();
    }

    public function test_an_api_failure_keeps_the_stored_profile(): void
    {
        Http::fake(['fansapi.test/api/profiles/madison420ivy' => Http::sequence()->pushResponse($this->fixtureResponse())->push('', 500)]);
        $this->artisan('profile:fetch', ['username' => 'madison420ivy', '--queue' => true])->assertSuccessful();
        Profile::sole()->update(['next_refresh_at' => now()->subMinute()]);

        $this->artisan('refresh:schedule')->assertSuccessful();

        $profile = Profile::sole();
        $this->assertSame(617505, $profile->likes);
        $this->assertSame('server_error', $profile->last_failure_code);
    }
}
