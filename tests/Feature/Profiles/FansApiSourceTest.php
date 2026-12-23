<?php

namespace Tests\Feature\Profiles;

use App\Profiles\FansApiSource;
use App\Profiles\MissingApiKey;
use App\Profiles\ProfileSource;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class FansApiSourceTest extends TestCase
{
    private const KEY = 'test-key-not-real';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.fansapi.key' => self::KEY, 'services.fansapi.base_url' => 'https://fansapi.test']);
    }

    public function test_it_calls_the_profile_endpoint_with_a_bearer_token(): void
    {
        Http::fake(['fansapi.test/api/profiles/madison420ivy*' => Http::response(['data' => ['username' => 'madison420ivy']])]);

        $result = app(ProfileSource::class)->fetch('madison420ivy');

        $this->assertSame(200, $result->status);
        $this->assertSame('madison420ivy', $result->json()['data']['username']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === 'https://fansapi.test/api/profiles/madison420ivy'
            && $r->header('Authorization') === ['Bearer '.self::KEY]);
    }

    public function test_fresh_adds_the_query_option(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        app(ProfileSource::class)->fetch('madison420ivy', fresh: true);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://fansapi.test/api/profiles/madison420ivy?fresh=true');
    }

    public function test_http_errors_are_returned_not_thrown(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('', 500)
            ->push(['error' => 'Too Many Requests'], 429)
            ->push(['error' => 'Too Many Requests'], 429, ['Retry-After' => '7'])]);

        $source = app(ProfileSource::class);

        $empty500 = $source->fetch('madison420ivy');
        $this->assertSame(500, $empty500->status);
        $this->assertNull($empty500->json());

        $this->assertNull($source->fetch('madison420ivy')->retryAfterSeconds);
        $this->assertSame(7, $source->fetch('madison420ivy')->retryAfterSeconds);
    }

    public function test_a_failed_connection_has_no_status(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

        $result = app(ProfileSource::class)->fetch('madison420ivy');

        $this->assertNull($result->status);
        $this->assertStringContainsString('timed out', $result->transportError);
    }

    public function test_it_refuses_to_call_without_a_key(): void
    {
        config(['services.fansapi.key' => '']);
        Http::fake();

        try {
            app(ProfileSource::class)->fetch('madison420ivy');
            $this->fail('Expected MissingApiKey.');
        } catch (MissingApiKey) {
            Http::assertNothingSent();
        }
    }

    public function test_it_rejects_usernames_that_could_change_the_path(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);

        try {
            app(ProfileSource::class)->fetch('../me');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_the_timeouts_keep_the_planned_order(): void
    {
        $this->assertLessThan(FansApiSource::TIMEOUT_SECONDS, FansApiSource::CONNECT_TIMEOUT_SECONDS);
        $this->assertSame(10, FansApiSource::TIMEOUT_SECONDS);
    }
}
