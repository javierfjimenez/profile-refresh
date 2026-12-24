<?php

namespace Tests\Unit\Profiles;

use App\Profiles\FetchResult;
use App\Profiles\ParsedProfile;
use App\Profiles\ParseFailure;
use App\Profiles\ProfileParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProfileParserTest extends TestCase
{
    private function parse(string $body, ?int $status = 200, ?string $transportError = null): ParsedProfile|ParseFailure
    {
        return (new ProfileParser)->parse(new FetchResult($status, $body, 0, 0, transportError: $transportError));
    }

    public static function validBodies(): array
    {
        return [
            'old format' => ['{"likes":120000,"revision":10}', 120000, 10],
            'new format' => ['{"profile":{"likes":121000},"revision":11}', 121000, 11],
            'explicit zero' => ['{"likes":0,"revision":12}', 0, 12],
            'zero inside profile' => ['{"profile":{"likes":0},"revision":12}', 0, 12],
            'both formats agree' => ['{"likes":5,"profile":{"likes":5},"revision":3}', 5, 3],
            'revision zero' => ['{"likes":5,"revision":0}', 5, 0],
        ];
    }

    #[DataProvider('validBodies')]
    public function test_valid_bodies_are_normalised(string $body, int $likes, int $revision): void
    {
        $parsed = $this->parse($body);

        $this->assertInstanceOf(ParsedProfile::class, $parsed);
        $this->assertSame($likes, $parsed->likes);
        $this->assertSame($revision, $parsed->revision);
    }

    public static function invalidBodies(): array
    {
        return [
            'empty' => ['', 'body is not a JSON object'],
            'invalid json' => ['{"likes":', 'body is not a JSON object'],
            'json list' => ['[{"likes":1}]', 'body is not a JSON object'],
            'missing likes' => ['{"revision":12}', 'likes is missing'],
            'empty profile' => ['{"profile":{},"revision":12}', 'likes is missing'],
            'profile is a list' => ['{"profile":[1],"revision":12}', 'profile is not an object'],
            'profile is a string' => ['{"profile":"x","revision":12}', 'profile is not an object'],
            'null' => ['{"likes":null,"revision":12}', 'likes is not an integer'],
            'negative' => ['{"likes":-1,"revision":12}', 'likes is negative'],
            'negative in profile' => ['{"profile":{"likes":-1},"revision":12}', 'profile.likes is negative'],
            'decimal' => ['{"likes":1.5,"revision":12}', 'likes is not an integer'],
            'integral decimal' => ['{"likes":120000.0,"revision":12}', 'likes is not an integer'],
            'boolean' => ['{"likes":true,"revision":12}', 'likes is not an integer'],
            'text' => ['{"likes":"many","revision":12}', 'likes is not an integer'],
            'numeric string' => ['{"likes":"120000","revision":12}', 'likes is not an integer'],
            'disagree' => ['{"likes":1,"profile":{"likes":2},"revision":12}', 'likes and profile.likes disagree'],
            'missing revision' => ['{"likes":1}', 'revision is missing'],
            'null revision' => ['{"likes":1,"revision":null}', 'revision is not a non-negative integer'],
            'string revision' => ['{"likes":1,"revision":"11"}', 'revision is not a non-negative integer'],
            'negative revision' => ['{"likes":1,"revision":-1}', 'revision is not a non-negative integer'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_200_bodies_are_rejected_with_a_reason(string $body, string $message): void
    {
        $failure = $this->parse($body);

        $this->assertInstanceOf(ParseFailure::class, $failure);
        $this->assertSame(ParseFailure::INVALID_RESPONSE, $failure->code);
        $this->assertSame($message, $failure->message);
    }

    public static function statuses(): array
    {
        return [
            [429, ParseFailure::RATE_LIMITED],
            [500, ParseFailure::SERVER_ERROR],
            [503, ParseFailure::SERVER_ERROR],
            [401, ParseFailure::ACCOUNT_ERROR],
            [402, ParseFailure::ACCOUNT_ERROR],
            [403, ParseFailure::ACCOUNT_ERROR],
            [404, ParseFailure::NOT_FOUND],
            [410, ParseFailure::NOT_FOUND],
            [422, ParseFailure::CLIENT_ERROR],
            [204, ParseFailure::UNEXPECTED_STATUS],
        ];
    }

    #[DataProvider('statuses')]
    public function test_non_200_is_never_parsed_even_with_a_valid_body(int $status, string $code): void
    {
        $failure = $this->parse('{"likes":121000,"revision":11}', $status);

        $this->assertInstanceOf(ParseFailure::class, $failure);
        $this->assertSame($code, $failure->code);
        $this->assertSame($status, $failure->httpStatus);
    }

    public function test_no_response_is_a_transport_error(): void
    {
        $failure = $this->parse('', null, 'cURL error 28: timed out');

        $this->assertSame(ParseFailure::TRANSPORT_ERROR, $failure->code);
        $this->assertNull($failure->httpStatus);
    }

    private function parseAs(array $body, ?string $username, ?string $storedId = null): ParsedProfile|ParseFailure
    {
        return (new ProfileParser)->parse(new FetchResult(200, json_encode($body), 0, 0), 'exercise', $username, $storedId);
    }

    public function test_exercise_shapes_without_identity_stay_valid(): void
    {
        $parsed = $this->parseAs(['profile' => ['likes' => 121000], 'revision' => 11], 'a-001', '42');

        $this->assertInstanceOf(ParsedProfile::class, $parsed);
        $this->assertNull($parsed->upstreamId);
    }

    public function test_exercise_identity_is_checked_when_present(): void
    {
        $ok = $this->parseAs(['profile' => ['id' => 42, 'username' => 'a-001', 'likes' => 1], 'revision' => 11], 'a-001', '42');
        $this->assertSame(['42', 'a-001'], [$ok->upstreamId, $ok->username]);

        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $this->parseAs(['profile' => ['username' => 'a-002', 'likes' => 1], 'revision' => 11], 'a-001')->code);
        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $this->parseAs(['id' => 43, 'likes' => 1, 'revision' => 11], 'a-001', '42')->code);
        $this->assertSame('id and profile.id disagree', $this->parseAs(['id' => 42, 'profile' => ['id' => 43, 'likes' => 1], 'revision' => 11], 'a-001')->message);
    }
}
