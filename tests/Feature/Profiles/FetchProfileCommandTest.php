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

    public function test_fixture_option_saves_a_sanitized_copy(): void
    {
        $path = base_path('tests/Fixtures/fansapi/fixture-test-user.json');
        Http::fake(['*' => Http::response([
            'data' => ['username' => 'fixture-test-user', 'avatar' => 'https://cdn.test/a.jpg?Signature=s'],
            '_meta' => ['_credits' => ['balance' => 99]],
        ])]);

        try {
            $this->artisan('profile:fetch', ['username' => 'fixture-test-user', '--fixture' => true])->assertSuccessful();

            $saved = json_decode(file_get_contents($path), true);
            $this->assertSame('https://example.invalid/redacted', $saved['data']['avatar']);
            $this->assertArrayNotHasKey('_credits', $saved['_meta']);
        } finally {
            @unlink($path);
        }
    }

    public function test_the_real_madison420ivy_fixture_is_read_without_a_network_call(): void
    {
        $body = file_get_contents(base_path('tests/Fixtures/fansapi/madison420ivy.json'));
        Http::fake(['fansapi.test/api/profiles/madison420ivy' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);

        $json = json_decode($body, true);
        $this->assertSame('madison420ivy', $json['data']['username']);
        $this->assertIsInt($json['data']['favoritedCount']);

        $this->artisan('profile:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain((string) $json['data']['favoritedCount'])
            ->assertSuccessful();
    }
}
