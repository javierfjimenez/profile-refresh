<?php

namespace Tests\Unit\Profiles;

use App\Profiles\FetchResult;
use App\Profiles\ParsedProfile;
use App\Profiles\ParseFailure;
use App\Profiles\ProfileParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FansApiParserTest extends TestCase
{
    private const STARTED_AT_MS = 1798056000123;

    private static function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../Fixtures/fansapi/madison420ivy.json'), true);
    }

    private function parse(array|string $body, ?string $username = 'madison420ivy'): ParsedProfile|ParseFailure
    {
        $result = new FetchResult(200, is_array($body) ? json_encode($body) : $body, 0, self::STARTED_AT_MS);

        return (new ProfileParser)->parse($result, 'fansapi', $username);
    }

    public function test_the_real_cached_response_is_parsed(): void
    {
        $parsed = $this->parse(self::fixture());

        $this->assertInstanceOf(ParsedProfile::class, $parsed);
        $this->assertSame(617505, $parsed->likes, 'favoritedCount = likes received');
        $this->assertSame('Madison Ivy', $parsed->name);
        $this->assertSame('5140520', $parsed->upstreamId);
        $this->assertSame(89, count($parsed->payload), 'the whole data object is stored');
    }

    public function test_a_cache_hit_uses_cached_at_as_revision(): void
    {
        $parsed = $this->parse(self::fixture());

        // 2026-12-23T18:33:03+00:00
        $this->assertSame(1798050783000, $parsed->revision);
    }

    public function test_a_cache_miss_uses_the_request_start_as_revision(): void
    {
        $body = self::fixture();
        $body['_meta']['_cache'] = ['is_cached' => false];

        $this->assertSame(self::STARTED_AT_MS, $this->parse($body)->revision);
    }

    public function test_an_older_cache_entry_gets_a_lower_revision_than_a_newer_one(): void
    {
        $older = self::fixture();
        $newer = self::fixture();
        $newer['_meta']['_cache']['cached_at'] = '2026-12-24T09:00:00+00:00';

        $this->assertLessThan($this->parse($newer)->revision, $this->parse($older)->revision);
    }

    public static function invalid(): array
    {
        $f = self::fixture();

        return [
            'error body with 200' => [['error' => 'Something went wrong'], 'data is not an object'],
            'data is a list' => [['data' => [1, 2]], 'data is not an object'],
            'missing favoritedCount' => [['data' => array_diff_key($f['data'], ['favoritedCount' => 1])] + $f, 'data.favoritedCount is missing'],
            'null favoritedCount' => [['data' => ['favoritedCount' => null] + $f['data']] + $f, 'data.favoritedCount is not an integer'],
            'string favoritedCount' => [['data' => ['favoritedCount' => '617505'] + $f['data']] + $f, 'data.favoritedCount is not an integer'],
            'negative favoritedCount' => [['data' => ['favoritedCount' => -1] + $f['data']] + $f, 'data.favoritedCount is negative'],
            'cache hit without cached_at' => [['_meta' => ['_cache' => ['is_cached' => true]]] + $f, 'cached response without a valid _meta._cache.cached_at'],
            'cache hit with empty cached_at' => [['_meta' => ['_cache' => ['is_cached' => true, 'cached_at' => '']]] + $f, 'cached response without a valid _meta._cache.cached_at'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_responses_are_rejected(array $body, string $message): void
    {
        $failure = $this->parse($body);

        $this->assertInstanceOf(ParseFailure::class, $failure);
        $this->assertSame($message, $failure->message);
    }

    private function parseWithStoredId(array $body, ?string $storedId, string $username = 'madison420ivy'): ParsedProfile|ParseFailure
    {
        $result = new FetchResult(200, json_encode($body), 0, self::STARTED_AT_MS);

        return (new ProfileParser)->parse($result, 'fansapi', $username, $storedId);
    }

    public function test_another_username_is_an_identity_mismatch(): void
    {
        $failure = $this->parse(self::fixture(), 'someone-else');

        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $failure->code);
        $this->assertSame('username does not match the stored profile', $failure->message);
    }

    public function test_username_comparison_is_exact(): void
    {
        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $this->parse(self::fixture(), 'Madison420Ivy')->code);
    }

    public function test_another_upstream_id_is_an_identity_mismatch(): void
    {
        $this->assertInstanceOf(ParsedProfile::class, $this->parseWithStoredId(self::fixture(), '5140520'));
        $this->assertInstanceOf(ParsedProfile::class, $this->parseWithStoredId(self::fixture(), null), 'first observation binds the id');

        $failure = $this->parseWithStoredId(self::fixture(), '999');
        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $failure->code);
        $this->assertSame('upstream id does not match the stored profile', $failure->message);
    }

    public static function missingIdentity(): array
    {
        return [
            'no id' => ['id', null, 'id is missing'],
            'no username' => ['username', null, 'username is missing'],
            'id zero' => ['id', 0, 'id is not a positive integer'],
            'id float' => ['id', 5140520.5, 'id is not a positive integer'],
            'id text' => ['id', 'abc', 'id is not a positive integer'],
            'empty username' => ['username', '', 'username is not a non-empty string'],
            'numeric username' => ['username', 123, 'username is not a non-empty string'],
        ];
    }

    #[DataProvider('missingIdentity')]
    public function test_identity_is_required_and_typed(string $field, mixed $value, string $message): void
    {
        $body = self::fixture();
        $value === null ? (function () use (&$body, $field) { unset($body['data'][$field]); })() : $body['data'][$field] = $value;

        $failure = $this->parse($body);

        $this->assertSame(ParseFailure::INVALID_RESPONSE, $failure->code);
        $this->assertSame($message, $failure->message);
    }

    public function test_zero_likes_is_valid(): void
    {
        $body = self::fixture();
        $body['data']['favoritedCount'] = 0;

        $this->assertSame(0, $this->parse($body)->likes);
    }
}
