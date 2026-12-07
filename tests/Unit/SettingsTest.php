<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use App\Tests\ApiTestCase;

/*
 * Ports of tests/test_config.py (wocheneinkauf-api-docker):
 *
 * - test_defaults (test_config.py:10)
 * - test_all_values (test_config.py:32)
 * - test_images_default_follows_db (test_config.py:69)
 * - test_prefix_normalized (test_config.py:77)
 * - test_empty_optional_values_unset (test_config.py:81)
 * - test_settings_frozen (test_config.py:87)
 * - test_privacy_on_requires_operator_and_contact (test_config.py:97)
 * - test_privacy_off_needs_nothing (test_config.py:106)
 * - test_privacy_bad_value (test_config.py:110)
 * - test_bad_ints (test_config.py:129)
 * - test_empty_int_is_default (test_config.py:135)
 * - test_zero_not_allowed_where_it_has_no_off_meaning (test_config.py:151)
 * - test_bundle_defaults_and_validation (test_config.py:156)
 *
 * and of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_unknown_placeholder_stops_app (test_api.py:117)
 *
 * Python `config.load(env)` -> `App\Config\SettingsFactory::load(array $env): Settings`, a static method.
 * Python `config.ConfigError` -> `App\Config\ConfigurationException`.
 *
 * `App\Config\Settings` is immutable (plan decision 8). It holds the Python fields as readonly
 * properties in camelCase, as plain strings, ints and bools: imagesDir, apiPrefix, apiUrl,
 * shareUrl, longPollSeconds, cleanupIntervalMinutes, cleanupEmptyDays, cleanupIdleDays,
 * rateCreatePerHour, rateCreatePerDay, rateWritesPerMinute, ratePhotosPerHour,
 * rateNotFoundPerMinute, rateBundlesPerHour, maxPersistentPhotos, photoGraceMinutes, bundleDays,
 * privacy, operator, contact, privacyFile. Two settings have no Python field: eventsPerList and
 * eventsTotal (the caps of App\Events\EventSlots, PHP only) and defaultUri (DEFAULT_URI, the
 * public address that Symfony Router sets, which decides on HSTS).
 *
 * Differences that the port forces:
 *
 * - PHP has no WOCHENEINKAUF_DB (Doctrine connects through DATABASE_URL), so the db_path
 *   assertions are dropped. The image directory defaults to var/images below the project
 *   directory (.env: WOCHENEINKAUF_IMAGES=%kernel.project_dir%/var/images).
 * - test_unknown_placeholder_stops_app checks the settings load that fails the kernel boot.
 *   The Python test boots the app; a kernel that does not boot cannot be checked over HTTP.
 *
 * The classes do not exist yet. SettingsTestHelpers holds their names as strings, so PHPStan
 * passes and the tests fail with "Class ... not found".
 */

final class SettingsTestHelpers
{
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
     * Loads the settings of an environment.
     *
     * @param array<string, string> $env
     */
    public static function load(array $env): object
    {
        $settings = self::call(self::FACTORY, 'load', $env);
        Assert::assertIsObject($settings, 'load() did not return a Settings object');

        return $settings;
    }

    /** Reads a property of the settings. A missing property fails the test. */
    public static function get(object $settings, string $property): mixed
    {
        $values = get_object_vars($settings);
        Assert::assertArrayHasKey($property, $values, self::FACTORY.' returned no '.$property.' property');

        return $values[$property];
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

describe('test_config.py', function (): void {
    it('test_defaults — settings without environment variables hold the documented defaults', function (): void {
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::BASE);

        expect(SettingsTestHelpers::get($settings, 'imagesDir'))->toBe(dirname(__DIR__, 2).'/var/images')
            ->and(SettingsTestHelpers::get($settings, 'apiPrefix'))->toBe('')
            ->and(SettingsTestHelpers::get($settings, 'apiUrl'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'shareUrl'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'longPollSeconds'))->toBe(25)
            ->and(SettingsTestHelpers::get($settings, 'cleanupIntervalMinutes'))->toBe(60)
            ->and(SettingsTestHelpers::get($settings, 'cleanupEmptyDays'))->toBe(30)
            ->and(SettingsTestHelpers::get($settings, 'cleanupIdleDays'))->toBe(90)
            ->and(SettingsTestHelpers::get($settings, 'rateCreatePerHour'))->toBe(10)
            ->and(SettingsTestHelpers::get($settings, 'rateCreatePerDay'))->toBe(30)
            ->and(SettingsTestHelpers::get($settings, 'rateWritesPerMinute'))->toBe(120)
            ->and(SettingsTestHelpers::get($settings, 'ratePhotosPerHour'))->toBe(30)
            ->and(SettingsTestHelpers::get($settings, 'rateNotFoundPerMinute'))->toBe(30)
            ->and(SettingsTestHelpers::get($settings, 'maxPersistentPhotos'))->toBe(0)
            ->and(SettingsTestHelpers::get($settings, 'photoGraceMinutes'))->toBe(60)
            ->and(SettingsTestHelpers::get($settings, 'eventsPerList'))->toBe(4)
            ->and(SettingsTestHelpers::get($settings, 'eventsTotal'))->toBe(0)
            ->and(SettingsTestHelpers::get($settings, 'privacy'))->toBeTrue()
            ->and(SettingsTestHelpers::get($settings, 'operator'))->toBe('Jane Doe')
            ->and(SettingsTestHelpers::get($settings, 'contact'))->toBe('jane@example.org')
            ->and(SettingsTestHelpers::get($settings, 'privacyFile'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'defaultUri'))->toBeNull();
    });

    it('test_all_values — every setting is read from its environment variable', function (): void {
        // The Python test loads an environment without operator and contact (test_config.py:32-53).
        $env = array_diff_key(SettingsTestHelpers::env([
            'WOCHENEINKAUF_IMAGES' => '/srv/img',
            'WOCHENEINKAUF_API_PREFIX' => '/api/',
            'WOCHENEINKAUF_API_URL' => 'https://api.example.org/',
            'WOCHENEINKAUF_SHARE_URL' => 'https://share.example.org',
            'WOCHENEINKAUF_LONG_POLL_SECONDS' => '5',
            'WOCHENEINKAUF_EVENTS_PER_LIST' => '2',
            'WOCHENEINKAUF_EVENTS_TOTAL' => '20',
            'WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES' => '1',
            'WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => '0',
            'WOCHENEINKAUF_CLEANUP_IDLE_DAYS' => '7',
            'WOCHENEINKAUF_RATE_CREATE_PER_HOUR' => '0',
            'WOCHENEINKAUF_RATE_CREATE_PER_DAY' => '1',
            'WOCHENEINKAUF_RATE_WRITES_PER_MINUTE' => '2',
            'WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR' => '3',
            'WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '4',
            'WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '50',
            'WOCHENEINKAUF_PHOTO_GRACE_MINUTES' => '0',
            'WOCHENEINKAUF_PRIVACY' => 'OFF',
            'WOCHENEINKAUF_PRIVACY_FILE' => '/srv/privacy.md',
            'DEFAULT_URI' => 'https://api.example.org',
        ]), ['WOCHENEINKAUF_OPERATOR' => '', 'WOCHENEINKAUF_CONTACT' => '']);
        $settings = SettingsTestHelpers::load($env);

        expect(SettingsTestHelpers::get($settings, 'imagesDir'))->toBe('/srv/img')
            ->and(SettingsTestHelpers::get($settings, 'apiPrefix'))->toBe('/api')
            ->and(SettingsTestHelpers::get($settings, 'apiUrl'))->toBe('https://api.example.org')
            ->and(SettingsTestHelpers::get($settings, 'shareUrl'))->toBe('https://share.example.org')
            ->and([
                SettingsTestHelpers::get($settings, 'longPollSeconds'),
                SettingsTestHelpers::get($settings, 'cleanupIntervalMinutes'),
            ])->toBe([5, 1])
            ->and([
                SettingsTestHelpers::get($settings, 'eventsPerList'),
                SettingsTestHelpers::get($settings, 'eventsTotal'),
            ])->toBe([2, 20])
            ->and([
                SettingsTestHelpers::get($settings, 'cleanupEmptyDays'),
                SettingsTestHelpers::get($settings, 'cleanupIdleDays'),
            ])->toBe([0, 7])
            ->and([
                SettingsTestHelpers::get($settings, 'rateCreatePerHour'),
                SettingsTestHelpers::get($settings, 'rateCreatePerDay'),
                SettingsTestHelpers::get($settings, 'rateWritesPerMinute'),
                SettingsTestHelpers::get($settings, 'ratePhotosPerHour'),
                SettingsTestHelpers::get($settings, 'rateNotFoundPerMinute'),
            ])->toBe([0, 1, 2, 3, 4])
            ->and([
                SettingsTestHelpers::get($settings, 'maxPersistentPhotos'),
                SettingsTestHelpers::get($settings, 'photoGraceMinutes'),
            ])->toBe([50, 0])
            ->and(SettingsTestHelpers::get($settings, 'privacy'))->toBeFalse()
            ->and(SettingsTestHelpers::get($settings, 'operator'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'contact'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'privacyFile'))->toBe('/srv/privacy.md')
            ->and(SettingsTestHelpers::get($settings, 'defaultUri'))->toBe('https://api.example.org');
    });

    it('test_images_default_follows_db — an empty WOCHENEINKAUF_IMAGES falls back to the default image directory', function (): void {
        // Python derives the default from the database path, a setting the port does not have.
        $default = SettingsTestHelpers::get(SettingsTestHelpers::load(SettingsTestHelpers::BASE), 'imagesDir');
        $explicit = SettingsTestHelpers::get(
            SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_IMAGES' => ''])),
            'imagesDir',
        );

        expect($explicit)->toBe($default);
    });

    it('extra: "%kernel.project_dir%" in WOCHENEINKAUF_IMAGES names the project directory, and every other percent sign is part of the path', function (): void {
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_IMAGES' => '%kernel.project_dir%/var/images']));
        expect(SettingsTestHelpers::get($settings, 'imagesDir'))->toBe(dirname(__DIR__, 2).'/var/images');

        // A literal percent sign, as in a directory name, is no placeholder (deploy/.env.production.local.example).
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_IMAGES' => '/data/100%/img']));
        expect(SettingsTestHelpers::get($settings, 'imagesDir'))->toBe('/data/100%/img');
    });

    it('test_prefix_normalized — the API prefix becomes a path that starts with one slash and has no trailing slash', function (): void {
        $cases = [
            ['/', ''],
            ['', ''],
            ['api', '/api'],
            ['/a/b/', '/a/b'],
            ['//x//', '/x'],
        ];

        foreach ($cases as [$prefix, $expected]) {
            $settings = SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_API_PREFIX' => $prefix]));

            expect(SettingsTestHelpers::get($settings, 'apiPrefix'))->toBe($expected, var_export($prefix, true));
        }
    });

    it('test_empty_optional_values_unset — blank optional values are not set', function (): void {
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::env([
            'WOCHENEINKAUF_API_URL' => ' ',
            'WOCHENEINKAUF_SHARE_URL' => '',
            'WOCHENEINKAUF_PRIVACY_FILE' => '',
        ]));

        expect(SettingsTestHelpers::get($settings, 'apiUrl'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'shareUrl'))->toBeNull()
            ->and(SettingsTestHelpers::get($settings, 'privacyFile'))->toBeNull();
    });

    it('test_settings_frozen — a loaded Settings object cannot be changed', function (): void {
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::BASE);
        $property = new ReflectionProperty($settings, 'longPollSeconds');

        // A readonly property throws the same way the frozen dataclass raises AttributeError.
        expect(static function () use ($property, $settings): void {
            $property->setValue($settings, 1);
        })->toThrow(Error::class);
    });

    it('test_privacy_on_requires_operator_and_contact — the privacy notice needs an operator and a contact', function (): void {
        // Compose files pass ${VAR:-}, so a blank value means "not set".
        $missing = [
            [],
            ['WOCHENEINKAUF_OPERATOR' => 'x'],
            ['WOCHENEINKAUF_CONTACT' => 'x'],
            ['WOCHENEINKAUF_OPERATOR' => ' ', 'WOCHENEINKAUF_CONTACT' => 'x'],
        ];

        foreach ($missing as $present) {
            SettingsTestHelpers::assertThrows(
                static fn (): mixed => SettingsTestHelpers::FACTORY::load(
                    array_merge(['WOCHENEINKAUF_PRIVACY' => 'on'], $present),
                ),
                'WOCHENEINKAUF_OPERATOR',
                'WOCHENEINKAUF_CONTACT',
                'WOCHENEINKAUF_PRIVACY=off',
            );
        }
    });

    it('test_privacy_off_needs_nothing — with the privacy notice off, operator and contact are optional', function (): void {
        $settings = SettingsTestHelpers::load(['WOCHENEINKAUF_PRIVACY' => 'off']);

        expect(SettingsTestHelpers::get($settings, 'privacy'))->toBeFalse();
    });

    it('extra: operator and contact are read even with the notice off (app/config.py:88-89)', function (): void {
        $settings = SettingsTestHelpers::load([
            'WOCHENEINKAUF_PRIVACY' => 'off',
            'WOCHENEINKAUF_OPERATOR' => 'Jane Doe',
            'WOCHENEINKAUF_CONTACT' => 'jane@example.org',
        ]);

        expect(SettingsTestHelpers::get($settings, 'privacy'))->toBeFalse()
            ->and(SettingsTestHelpers::get($settings, 'operator'))->toBe('Jane Doe')
            ->and(SettingsTestHelpers::get($settings, 'contact'))->toBe('jane@example.org');
    });

    it('test_privacy_bad_value — WOCHENEINKAUF_PRIVACY accepts only on and off', function (): void {
        $env = SettingsTestHelpers::env(['WOCHENEINKAUF_PRIVACY' => 'yes']);

        SettingsTestHelpers::assertThrows(
            static fn (): mixed => SettingsTestHelpers::FACTORY::load($env),
            'WOCHENEINKAUF_PRIVACY',
        );
    });

    it('test_bad_ints — an integer setting rejects values that are not non-negative integers', function (): void {
        $names = [
            'WOCHENEINKAUF_LONG_POLL_SECONDS',
            'WOCHENEINKAUF_EVENTS_PER_LIST',
            'WOCHENEINKAUF_EVENTS_TOTAL',
            'WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES',
            'WOCHENEINKAUF_CLEANUP_EMPTY_DAYS',
            'WOCHENEINKAUF_CLEANUP_IDLE_DAYS',
            'WOCHENEINKAUF_RATE_CREATE_PER_HOUR',
            'WOCHENEINKAUF_RATE_CREATE_PER_DAY',
            'WOCHENEINKAUF_RATE_WRITES_PER_MINUTE',
            'WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR',
            'WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE',
            'WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS',
            'WOCHENEINKAUF_PHOTO_GRACE_MINUTES',
        ];

        foreach ($names as $name) {
            foreach (['abc', '1.5', '-1', '1 2'] as $value) {
                $env = SettingsTestHelpers::env([$name => $value]);

                SettingsTestHelpers::assertThrows(
                    static fn (): mixed => SettingsTestHelpers::FACTORY::load($env),
                    $name,
                );
            }
        }
    });

    it('test_empty_int_is_default — a blank integer setting keeps its default', function (): void {
        // Compose files pass ${VAR:-}: an empty value means "not set".
        foreach (['', '  '] as $value) {
            $settings = SettingsTestHelpers::load(SettingsTestHelpers::env([
                'WOCHENEINKAUF_LONG_POLL_SECONDS' => $value,
                'WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES' => $value,
                'WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => $value,
                'WOCHENEINKAUF_RATE_CREATE_PER_HOUR' => $value,
            ]));

            expect(SettingsTestHelpers::get($settings, 'longPollSeconds'))->toBe(25)
                ->and(SettingsTestHelpers::get($settings, 'cleanupIntervalMinutes'))->toBe(60)
                ->and(SettingsTestHelpers::get($settings, 'cleanupEmptyDays'))->toBe(30)
                ->and(SettingsTestHelpers::get($settings, 'rateCreatePerHour'))->toBe(10);
        }
    });

    it('test_zero_not_allowed_where_it_has_no_off_meaning — a zero interval would make the app spin', function (): void {
        foreach (['WOCHENEINKAUF_LONG_POLL_SECONDS', 'WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES'] as $name) {
            $env = SettingsTestHelpers::env([$name => '0']);

            SettingsTestHelpers::assertThrows(
                static fn (): mixed => SettingsTestHelpers::FACTORY::load($env),
                $name,
            );
        }
    });

    it('test_bundle_defaults_and_validation — bundles expire after 7 days by default and need at least one day', function (): void {
        $settings = SettingsTestHelpers::load(SettingsTestHelpers::BASE);

        expect(SettingsTestHelpers::get($settings, 'bundleDays'))->toBe(7)
            ->and(SettingsTestHelpers::get($settings, 'rateBundlesPerHour'))->toBe(30)
            ->and(SettingsTestHelpers::get(SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_BUNDLE_DAYS' => '2'])), 'bundleDays'))->toBe(2);

        $env = SettingsTestHelpers::env(['WOCHENEINKAUF_BUNDLE_DAYS' => '0']);

        SettingsTestHelpers::assertThrows(static fn (): mixed => SettingsTestHelpers::FACTORY::load($env));
    });

    it('extra: the long poll caps default to 4 polls per list and no total cap, and 0 turns a cap off', function (): void {
        $off = SettingsTestHelpers::load(SettingsTestHelpers::env(['WOCHENEINKAUF_EVENTS_PER_LIST' => '0', 'WOCHENEINKAUF_EVENTS_TOTAL' => '8']));

        expect(SettingsTestHelpers::get($off, 'eventsPerList'))->toBe(0)
            ->and(SettingsTestHelpers::get($off, 'eventsTotal'))->toBe(8);
    });

    it('extra: a blank DEFAULT_URI is not set, and a trailing slash is dropped', function (): void {
        foreach (['', '  '] as $value) {
            expect(SettingsTestHelpers::get(SettingsTestHelpers::load(SettingsTestHelpers::env(['DEFAULT_URI' => $value])), 'defaultUri'))->toBeNull();
        }

        expect(SettingsTestHelpers::get(SettingsTestHelpers::load(SettingsTestHelpers::env(['DEFAULT_URI' => ' https://example.org/ '])), 'defaultUri'))
            ->toBe('https://example.org');
    });
});

describe('test_api.py', function (): void {
    it('test_unknown_placeholder_stops_app — an unknown placeholder in the privacy file stops the app at boot', function (): void {
        SettingsTestHelpers::withTempFile('{{NOPE}}', function (string $path): void {
            ApiTestCase::withEnv(['WOCHENEINKAUF_PRIVACY_FILE' => $path]);

            // Python raises in create_app(); the port must refuse to boot, wherever the check lives.
            SettingsTestHelpers::assertThrows(
                static fn (): mixed => ApiTestCase::bootTestKernel(),
                'NOPE',
            );
        });
    });
});
