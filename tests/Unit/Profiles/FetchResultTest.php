<?php

namespace Tests\Unit\Profiles;

use App\Profiles\FetchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FetchResultTest extends TestCase
{
    public static function notAnObject(): array
    {
        return [
            'empty body' => [''],
            'whitespace' => ["  \n"],
            'invalid json' => ['{"data":'],
            'json list' => ['[1,2]'],
            'json string' => ['"ok"'],
            'json number' => ['120000'],
            'html error page' => ['<html>502</html>'],
        ];
    }

    #[DataProvider('notAnObject')]
    public function test_bodies_that_are_not_a_json_object_decode_to_null(string $body): void
    {
        $result = new FetchResult(status: 200, body: $body, durationMs: 1, startedAtMs: 0);

        $this->assertNull($result->json());
    }

    public function test_a_json_object_is_decoded(): void
    {
        $result = new FetchResult(status: 200, body: '{"data":{"username":"a"}}', durationMs: 1, startedAtMs: 0);

        $this->assertSame(['data' => ['username' => 'a']], $result->json());
    }

    public function test_no_response_is_distinguishable_from_an_http_error(): void
    {
        $this->assertFalse((new FetchResult(null, '', 1, 0, transportError: 'timeout'))->receivedResponse());
        $this->assertTrue((new FetchResult(500, '', 1, 0))->receivedResponse());
    }
}
