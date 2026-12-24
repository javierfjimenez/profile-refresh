<?php

namespace Tests\Feature\Profiles;

use App\Profiles\FetchResult;
use App\Profiles\OnlyFansSource;
use App\Profiles\ParsedProfile;
use App\Profiles\ParseFailure;
use App\Profiles\ProfileParser;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

class OnlyFansSourceTest extends TestCase
{
    private function source(Http $http): OnlyFansSource
    {
        return new OnlyFansSource($http, 'https://onlyfans.test', 'profile-refresh/0.1 (technical exercise)');
    }

    public function test_it_sends_one_plain_request_with_no_forged_signing_headers(): void
    {
        $http = new Http;
        $http->fake(['onlyfans.test/api2/v2/users/madison420ivy' => $http->response('{}', 200)]);

        $this->source($http)->fetch('madison420ivy');

        $http->assertSent(function (Request $request) {
            $this->assertStringContainsString('profile-refresh/', $request->header('User-Agent')[0]);
            foreach (['sign', 'app-token', 'x-bc', 'cookie'] as $forbidden) {
                $this->assertSame([], $request->header($forbidden), "must not send {$forbidden}");
            }

            return true;
        });
        $http->assertSentCount(1);
    }

    public function test_the_real_400_without_signing_is_a_permanent_client_error(): void
    {
        $http = new Http;
        // What onlyfans.com/api2/v2/users/{u} actually returns to an unsigned request
        // (docs/evidence/09-onlyfans-direct.txt).
        $http->fake(['onlyfans.test/api2/v2/users/madison420ivy' => $http->response(
            '{"error":{"code":0,"message":"Something went wrong."}}', 400,
        )]);

        $result = $this->source($http)->fetch('madison420ivy');
        $failure = (new ProfileParser)->parse($result, 'onlyfans', 'madison420ivy');

        $this->assertSame(400, $result->status);
        $this->assertInstanceOf(ParseFailure::class, $failure);
        $this->assertSame(ParseFailure::CLIENT_ERROR, $failure->code);
    }

    public function test_a_legitimate_200_in_onlyfans_shape_parses(): void
    {
        $body = file_get_contents(__DIR__.'/../../Fixtures/onlyfans/madison420ivy.json');
        $result = new FetchResult(200, $body, 12, 1798056000123);

        $parsed = (new ProfileParser)->parse($result, 'onlyfans', 'madison420ivy', '5140520');

        $this->assertInstanceOf(ParsedProfile::class, $parsed);
        $this->assertSame(617505, $parsed->likes, 'favoritedCount at the top level');
        $this->assertSame('5140520', $parsed->upstreamId);
        $this->assertSame('madison420ivy', $parsed->username);
        $this->assertSame(1798056000123, $parsed->revision, 'no cache metadata: revision = request start');
    }

    public function test_a_200_for_another_profile_is_an_identity_mismatch(): void
    {
        $body = file_get_contents(__DIR__.'/../../Fixtures/onlyfans/madison420ivy.json');
        $result = new FetchResult(200, $body, 12, 1798056000123);

        $failure = (new ProfileParser)->parse($result, 'onlyfans', 'someone-else', '999');

        $this->assertSame(ParseFailure::IDENTITY_MISMATCH, $failure->code);
    }
}
