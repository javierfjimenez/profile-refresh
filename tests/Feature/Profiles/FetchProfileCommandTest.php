<?php

namespace Tests\Feature\Profiles;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FetchProfileCommandTest extends TestCase
{
    private const KEY = 'test-key-not-real';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.fansapi.key' => self::KEY, 'services.fansapi.base_url' => 'https://fansapi.test']);
    }

    public function test_it_prints_the_main_fields_and_never_the_key(): void
    {
        Http::fake(['*' => Http::response([
            'data' => ['id' => 1, 'username' => 'madison420ivy', 'name' => 'Madison', 'favoritedCount' => 123, 'favoritesCount' => 4],
            '_meta' => ['_credits' => ['used' => 1, 'balance' => 99], '_cache' => ['is_cached' => false]],
        ])]);

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('data.favoritedCount')
            ->expectsOutputToContain('_meta._credits.used')
            ->expectsOutputToContain('peak_memory_mb')
            ->doesntExpectOutputToContain(self::KEY)
            ->assertSuccessful();
    }

    public function test_an_empty_500_is_reported_as_a_failure(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('(empty)')
            ->assertFailed();
    }

    public function test_a_200_that_is_not_json_is_a_failure(): void
    {
        Http::fake(['*' => Http::response('<html>maintenance</html>', 200)]);

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('not a JSON object')
            ->assertFailed();
    }

    public function test_402_tells_the_operator_to_stop(): void
    {
        Http::fake(['*' => Http::response(['error' => 'Payment Required'], 402)]);

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('402 Payment Required: stop here')
            ->assertFailed();
    }

    public function test_without_a_key_it_fails_before_any_request(): void
    {
        config(['services.fansapi.key' => null]);
        Http::fake();

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('FANSAPI_KEY is not set')
            ->assertFailed();

        Http::assertNothingSent();
    }
}
