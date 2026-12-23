<?php

namespace Tests\Unit\Profiles;

use App\Profiles\FixtureSanitizer;
use PHPUnit\Framework\TestCase;

class FixtureSanitizerTest extends TestCase
{
    public function test_it_removes_account_data_and_signed_urls(): void
    {
        $clean = (new FixtureSanitizer)->sanitize([
            'data' => [
                'username' => 'madison420ivy',
                'favoritedCount' => 617505,
                'avatar' => 'https://public.onlyfans.com/files/a.jpg?Policy=x&Signature=y',
                'avatarThumbs' => ['c50' => 'https://thumbs.onlyfans.com/b.jpg?Signature=z'],
                'about' => 'free text bio',
                'website' => 'Www.example.com/not-a-url-scheme',
            ],
            '_meta' => [
                '_credits' => ['used' => 0, 'balance' => 99],
                '_rate_limits' => ['remaining_minute' => 59],
                '_cache' => ['is_cached' => true, 'cached_at' => '2026-12-23T18:33:03+00:00'],
            ],
        ]);

        $this->assertSame(617505, $clean['data']['favoritedCount']);
        $this->assertSame(FixtureSanitizer::URL_PLACEHOLDER, $clean['data']['avatar']);
        $this->assertSame(FixtureSanitizer::URL_PLACEHOLDER, $clean['data']['avatarThumbs']['c50']);
        $this->assertSame(FixtureSanitizer::TEXT_PLACEHOLDER, $clean['data']['about']);
        $this->assertSame('Www.example.com/not-a-url-scheme', $clean['data']['website']);
        $this->assertArrayNotHasKey('_credits', $clean['_meta']);
        $this->assertArrayNotHasKey('_rate_limits', $clean['_meta']);
        $this->assertSame('2026-12-23T18:33:03+00:00', $clean['_meta']['_cache']['cached_at']);
    }
}
