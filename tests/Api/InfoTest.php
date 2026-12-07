<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_info_defaults (test_api.py:61)
 * - test_info_urls_and_privacy_off (test_api.py:70)
 * - test_no_openapi_docs (test_api.py:96)
 *
 * The Python test reads the privacy hash from `Privacy.load(settings)`. The port
 * reads the `hash` of the `App\Privacy\PrivacyNotice` service from the container.
 * The class does not exist yet, so InfoTestHelpers refers to it by name and the
 * HTTP assertions run first: a missing route fails as an assertion.
 */

final class InfoTestHelpers
{
    public const NOTICE = 'App\Privacy\PrivacyNotice';

    /** A service of the test container, by its id. */
    public static function service(string $id): object
    {
        return ApiTestCase::serviceContainer()->get($id);
    }

    /** The hash of the privacy notice the running app serves. */
    public static function privacyHash(): string
    {
        $notice = InfoTestHelpers::service(self::NOTICE);

        $hash = get_object_vars($notice)['hash'] ?? null;
        Assert::assertIsString($hash, self::NOTICE.' has no string property $hash');

        return $hash;
    }
}

describe('test_api.py', function (): void {
    it('test_info_defaults — GET /info lists its keys, unset URLs and the privacy hash', function (): void {
        $response = ApiTestCase::request('GET', '/info');
        $body = $response->json;

        $keys = array_keys($body);
        sort($keys);
        expect($keys)->toEqual(['api_url', 'privacy', 'share_url', 'version', 'words_hash']);

        $version = $body['version'] ?? null;
        Assert::assertIsString($version, 'version is not a string');
        expect($version)->not->toBe('')
            ->and($body['share_url'] ?? null)->toBeNull()
            ->and($body['api_url'] ?? null)->toBeNull()
            ->and($body['privacy'] ?? null)->toBe(['hash' => InfoTestHelpers::privacyHash()]);
    });

    it('test_info_urls_and_privacy_off — configured URLs are served without a trailing slash and no notice', function (): void {
        ApiTestCase::withEnv([
            'WOCHENEINKAUF_API_URL' => 'https://api.example.org/',
            'WOCHENEINKAUF_SHARE_URL' => 'https://share.example.org',
            'WOCHENEINKAUF_PRIVACY' => 'off',
        ]);

        $body = ApiTestCase::request('GET', '/info')->json;

        expect($body['api_url'] ?? null)->toBe('https://api.example.org')
            ->and($body['share_url'] ?? null)->toBe('https://share.example.org')
            ->and(array_key_exists('privacy', $body))->toBeTrue()
            ->and($body['privacy'])->toBeNull();

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/privacy'), 404);
    });

    it('test_no_openapi_docs — the OpenAPI documentation routes do not exist', function (): void {
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/docs'), 404);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/redoc'), 404);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/openapi.json'), 404);
    });
});
