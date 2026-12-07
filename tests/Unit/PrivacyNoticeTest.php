<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_privacy.py (wocheneinkauf-api-docker):
 *
 * - test_off_returns_none (test_privacy.py:10)
 * - test_bundled_text_filled (test_privacy.py:15)
 * - test_bundled_text_covers_the_required_points (test_privacy.py:36)
 * - test_bundled_files_use_every_placeholder (test_privacy.py:42)
 * - test_photo_placeholders (test_privacy.py:51)
 * - test_bundled_text_covers_photo_library (test_privacy.py:68)
 * - test_api_url_is_used_when_set (test_privacy.py:77)
 * - test_unknown_lang_falls_back_to_english (test_privacy.py:83)
 * - test_hash_over_all_variants (test_privacy.py:89)
 * - test_custom_file_for_all_languages (test_privacy.py:101)
 * - test_unknown_placeholder_fails (test_privacy.py:111)
 * - test_missing_file_fails (test_privacy.py:118)
 * - test_bundle_days_placeholder (test_privacy.py:123)
 *
 * Python `privacy.Privacy` -> `App\Privacy\PrivacyNotice` (plan decision 12):
 *
 * - load(App\Config\Settings $settings): ?PrivacyNotice, static; null when the notice is off
 * - public readonly string $hash, the sha256 hex of the German and English text
 * - text(?string $lang): string
 * - const PLACEHOLDERS, the list of placeholder names
 * - the templates are src/Privacy/privacy.de.md and src/Privacy/privacy.en.md
 *
 * The settings come from App\Config\SettingsFactory::load() (see tests/Unit/SettingsTest.php),
 * a broken privacy file raises App\Config\ConfigurationException.
 *
 * The classes and templates do not exist yet. PrivacyNoticeTestHelpers holds the class names as
 * strings, so PHPStan passes and the tests fail on a missing template or with "Class ... not found".
 */

final class PrivacyNoticeTestHelpers
{
    public const NOTICE = 'App\Privacy\PrivacyNotice';
    public const FACTORY = 'App\Config\SettingsFactory';
    public const EXCEPTION = 'App\Config\ConfigurationException';

    /** @var array<string, string> */
    public const BASE = [
        'WOCHENEINKAUF_OPERATOR' => 'Jane Doe',
        'WOCHENEINKAUF_CONTACT' => 'jane@example.org',
    ];

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    public static function env(array $overrides = []): array
    {
        return array_merge(self::BASE, $overrides);
    }

    /** Calls a static method of a class that is given by name. */
    public static function call(string $class, string $method, mixed ...$args): mixed
    {
        $callback = [$class, $method];
        Assert::assertTrue(is_callable($callback), "$class::$method() does not exist (class or method is missing)");

        return call_user_func_array($callback, $args);
    }

    /**
     * The result of PrivacyNotice::load() before any check: the notice or null.
     *
     * @param array<string, string> $env
     */
    public static function loadRaw(array $env): mixed
    {
        return self::call(self::NOTICE, 'load', self::call(self::FACTORY, 'load', $env));
    }

    /**
     * The privacy notice of an environment. Fails when the notice is off.
     *
     * @param array<string, string> $env
     */
    public static function load(array $env): object
    {
        $notice = self::loadRaw($env);
        Assert::assertIsObject($notice, 'the privacy notice is off or not an object');

        return $notice;
    }

    /** The notice text of a language. */
    public static function text(object $notice, ?string $lang): string
    {
        $callback = [$notice, 'text'];
        Assert::assertTrue(is_callable($callback), self::NOTICE."::text() does not exist");

        $text = call_user_func($callback, $lang);
        Assert::assertIsString($text, 'text() did not return a string');

        return $text;
    }

    /** The hash of a notice. */
    public static function hashOf(object $notice): string
    {
        $hash = get_object_vars($notice)['hash'] ?? null;
        Assert::assertIsString($hash, 'the notice has no string hash');

        return $hash;
    }

    /** The raw bundled template of a language. */
    public static function template(string $lang): string
    {
        $path = dirname(__DIR__, 2).'/src/Privacy/privacy.'.$lang.'.md';
        $raw = file_get_contents($path);
        Assert::assertIsString($raw, $path.' is missing');

        return $raw;
    }

    /**
     * Runs code that must throw the ConfigurationException. Other errors (such as a class that
     * does not exist) are rethrown, so the red state shows the real problem.
     */
    public static function assertThrows(callable $code, string ...$needles): void
    {
        try {
            $code();
        } catch (Throwable $exception) {
            $message = $exception->getMessage();

            if (! is_a($exception, self::EXCEPTION)) {
                throw $exception;
            }

            foreach ($needles as $needle) {
                Assert::assertStringContainsString($needle, $message);
            }

            return;
        }

        Assert::fail('ConfigurationException was not thrown');
    }

    /** Writes a temp file, runs the callback with its path and removes the file. */
    public static function withTempFile(string $content, callable $use): void
    {
        $path = tempnam(sys_get_temp_dir(), 'wocheneinkauf-test-');
        Assert::assertNotFalse($path, 'tempnam() failed');
        file_put_contents($path, $content);

        try {
            $use($path);
        } finally {
            unlink($path);
        }
    }
}

describe('test_privacy.py', function (): void {
    it('test_off_returns_none — with the notice off there is no privacy notice', function (): void {
        $env = PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_PRIVACY' => 'off']);

        expect(PrivacyNoticeTestHelpers::loadRaw($env))->toBeNull();
    });

    it('test_bundled_text_filled — the bundled notice has every placeholder replaced', function (): void {
        $env = PrivacyNoticeTestHelpers::env([
            'WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => '31',
            'WOCHENEINKAUF_CLEANUP_IDLE_DAYS' => '91',
        ]);

        foreach (['de' => 'diesem Server', 'en' => 'this server'] as $lang => $fallback) {
            $text = PrivacyNoticeTestHelpers::text(PrivacyNoticeTestHelpers::load($env), $lang);

            expect($text)->not->toContain('{{', '}}')
                ->and($text)->toContain('Jane Doe', 'jane@example.org', '31', '91', '5 MB', $fallback);
        }
    });

    it('test_bundled_text_covers_the_required_points — the bundled notice names the facts Art. 13 requires', function (): void {
        $points = [
            'de' => ['Art. 13', 'Art. 6 Abs. 1 lit. b', 'lit. f', 'IP-Adresse', 'Ende-zu-Ende', 'Beschwerde', 'Aufsichtsbehörde', 'Code', 'vergessen', 'Metadaten', 'Tracking'],
            'en' => ['Art. 13', 'Art. 6(1)(b)', '(f)', 'IP address', 'end-to-end', 'complaint', 'supervisory authority', 'code', 'forget', 'metadata', 'tracking'],
        ];
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::BASE);

        foreach ($points as $lang => $words) {
            $text = PrivacyNoticeTestHelpers::text($notice, $lang);

            expect($text)->toContain(...$words);
        }
    });

    it('test_bundled_files_use_every_placeholder — each bundled template uses every placeholder at least once', function (): void {
        foreach (['de', 'en'] as $lang) {
            preg_match_all('/\{\{\s*(\w+)\s*\}\}/', PrivacyNoticeTestHelpers::template($lang), $matches);

            $expected = constant(PrivacyNoticeTestHelpers::NOTICE.'::PLACEHOLDERS');
            Assert::assertIsArray($expected, 'PLACEHOLDERS is not a list');

            $found = array_values(array_unique($matches[1] ?? []));
            $expected = array_values(array_unique($expected));
            sort($found);
            sort($expected);

            expect($found)->toBe($expected, "privacy.$lang.md");
        }
    });

    it('test_photo_placeholders — the photo limits fill the placeholders of a custom file', function (): void {
        PrivacyNoticeTestHelpers::withTempFile(
            'max {{MAX_PERSISTENT_PHOTOS}}, grace {{PHOTO_GRACE_MINUTES}}',
            function (string $path): void {
                foreach (['de' => 'unbegrenzt', 'en' => 'unlimited'] as $lang => $unlimited) {
                    $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_PRIVACY_FILE' => $path]));

                    expect(PrivacyNoticeTestHelpers::text($notice, $lang))->toBe("max {$unlimited}, grace 60");

                    $limited = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env([
                        'WOCHENEINKAUF_PRIVACY_FILE' => $path,
                        'WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '25',
                        'WOCHENEINKAUF_PHOTO_GRACE_MINUTES' => '45',
                    ]));

                    expect(PrivacyNoticeTestHelpers::text($limited, $lang))->toBe('max 25, grace 45');
                }
            },
        );
    });

    it('test_bundled_text_covers_photo_library — the bundled notice describes the photo limits', function (): void {
        $points = [
            'de' => ['45 Minuten', 'Gemerkte Fotos', 'pro Liste: 25'],
            'en' => ['45 minutes', 'Remembered photos', 'per list: 25'],
        ];
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env([
            'WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '25',
            'WOCHENEINKAUF_PHOTO_GRACE_MINUTES' => '45',
        ]));

        foreach ($points as $lang => $words) {
            $text = PrivacyNoticeTestHelpers::text($notice, $lang);

            expect($text)->toContain(...$words);
        }
    });

    it('test_api_url_is_used_when_set — WOCHENEINKAUF_API_URL replaces the "this server" wording', function (): void {
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_API_URL' => 'https://api.example.org/']));
        $text = PrivacyNoticeTestHelpers::text($notice, 'de');

        expect($text)->toContain('https://api.example.org')
            ->and($text)->not->toContain('diesem Server');
    });

    it('test_unknown_lang_falls_back_to_english — an unknown language gets the English text', function (): void {
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::BASE);

        expect(PrivacyNoticeTestHelpers::text($notice, 'fr'))->toBe(PrivacyNoticeTestHelpers::text($notice, 'en'))
            ->and(PrivacyNoticeTestHelpers::text($notice, 'de'))->not->toBe(PrivacyNoticeTestHelpers::text($notice, 'en'));
    });

    it('test_hash_over_all_variants — the hash is stable, covers the operator and matches the texts', function (): void {
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::BASE);
        $hash = PrivacyNoticeTestHelpers::hashOf($notice);
        $renamed = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_OPERATOR' => 'John Roe']));

        expect($hash)->toMatch('/^[0-9a-f]{64}$/')
            ->and($hash)->toBe(PrivacyNoticeTestHelpers::hashOf(PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::BASE)))
            ->and(PrivacyNoticeTestHelpers::hashOf($renamed))->not->toBe($hash)
            ->and($hash)->toBe(hash('sha256', PrivacyNoticeTestHelpers::text($notice, 'de')."\0".PrivacyNoticeTestHelpers::text($notice, 'en')));
    });

    it('test_custom_file_for_all_languages — WOCHENEINKAUF_PRIVACY_FILE replaces both bundled texts', function (): void {
        PrivacyNoticeTestHelpers::withTempFile(
            "# Privacy\n\nRun by {{OPERATOR}} ({{ CONTACT }}) on {{API_URL}}, {{EMPTY_DAYS}}/{{IDLE_DAYS}} days, {{MAX_PHOTO_MB}} MB.\n",
            function (string $path): void {
                $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_PRIVACY_FILE' => $path]));

                expect(PrivacyNoticeTestHelpers::text($notice, 'en'))
                    ->toBe("# Privacy\n\nRun by Jane Doe (jane@example.org) on this server, 30/90 days, 5 MB.\n")
                    ->and(PrivacyNoticeTestHelpers::text($notice, 'de'))
                    ->toStartWith("# Privacy\n\nRun by Jane Doe (jane@example.org) on diesem Server");
            },
        );
    });

    it('test_unknown_placeholder_fails — a placeholder the port does not know stops the app', function (): void {
        PrivacyNoticeTestHelpers::withTempFile('Hello {{OPERATOR}} and {{OPERATER}}', function (string $path): void {
            $env = PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_PRIVACY_FILE' => $path]);

            PrivacyNoticeTestHelpers::assertThrows(static fn (): mixed => PrivacyNoticeTestHelpers::loadRaw($env), 'OPERATER');
        });
    });

    it('test_missing_file_fails — a privacy file that cannot be read stops the app', function (): void {
        $env = PrivacyNoticeTestHelpers::env([
            'WOCHENEINKAUF_PRIVACY_FILE' => sys_get_temp_dir().'/wocheneinkauf-nope-'.bin2hex(random_bytes(4)).'.md',
        ]);

        PrivacyNoticeTestHelpers::assertThrows(static fn (): mixed => PrivacyNoticeTestHelpers::loadRaw($env), 'PRIVACY_FILE');
    });

    it('test_bundle_days_placeholder — the bundle validity fills the placeholder', function (): void {
        $notice = PrivacyNoticeTestHelpers::load(PrivacyNoticeTestHelpers::env(['WOCHENEINKAUF_BUNDLE_DAYS' => '3']));

        expect(PrivacyNoticeTestHelpers::text($notice, 'de'))->toContain('3 Tage')
            ->and(PrivacyNoticeTestHelpers::text($notice, 'en'))->toContain('3 days');
    });
});
