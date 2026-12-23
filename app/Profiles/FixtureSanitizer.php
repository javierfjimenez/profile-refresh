<?php

namespace App\Profiles;

/**
 * Makes a real upstream response safe to commit as a test fixture:
 * drops account data (credits, balance, rate limits), replaces every URL,
 * because media URLs from the CDN are signed and expire, and drops the
 * free-text bio, which no test needs.
 */
final class FixtureSanitizer
{
    public const URL_PLACEHOLDER = 'https://example.invalid/redacted';

    public const TEXT_PLACEHOLDER = '[removed from fixture]';

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public function sanitize(array $response): array
    {
        unset($response['_meta']['_credits'], $response['_meta']['_rate_limits']);

        if (isset($response['data']['about'])) {
            $response['data']['about'] = self::TEXT_PLACEHOLDER;
        }

        return $this->replaceUrls($response);
    }

    private function replaceUrls(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->replaceUrls($item), $value);
        }

        if (is_string($value) && preg_match('#^https?://#i', $value)) {
            return self::URL_PLACEHOLDER;
        }

        return $value;
    }
}
