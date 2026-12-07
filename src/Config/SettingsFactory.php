<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Builds Settings from the WOCHENEINKAUF_* variables with the validation of app/config.py:
 * a bad value throws ConfigurationException, which stops the kernel at boot (plan decision 8).
 * config/services.yaml binds the variables of the environment; tests pass an array.
 */
final class SettingsFactory
{
    public const ENV_PREFIX = 'WOCHENEINKAUF_';

    /** The images directory below the project when WOCHENEINKAUF_IMAGES is not set. */
    private const DEFAULT_IMAGES_DIR = '/var/images';

    private function __construct()
    {
    }

    /**
     * @param array<string, string> $env the environment, variable name => value
     */
    public static function load(array $env): Settings
    {
        $privacy = self::privacy($env);

        // Read regardless of the notice: only its presence is required while the notice is on.
        $operator = self::string($env, 'OPERATOR');
        $contact = self::string($env, 'CONTACT');
        if ($privacy && ($operator === null || $contact === null)) {
            throw new ConfigurationException('privacy notice is on: set WOCHENEINKAUF_OPERATOR and WOCHENEINKAUF_CONTACT (name and contact of whoever runs this server), or disable the notice with WOCHENEINKAUF_PRIVACY=off');
        }
        return new Settings(
            imagesDir: self::imagesDir($env),
            apiPrefix: self::normalizePrefix($env[self::ENV_PREFIX.'API_PREFIX'] ?? '/'),
            apiUrl: self::url($env, 'API_URL'),
            shareUrl: self::url($env, 'SHARE_URL'),
            longPollSeconds: self::integer($env, 'LONG_POLL_SECONDS', 25, 1),
            cleanupIntervalMinutes: self::integer($env, 'CLEANUP_INTERVAL_MINUTES', 60, 1),
            cleanupEmptyDays: self::integer($env, 'CLEANUP_EMPTY_DAYS', 30),
            cleanupIdleDays: self::integer($env, 'CLEANUP_IDLE_DAYS', 90),
            rateCreatePerHour: self::integer($env, 'RATE_CREATE_PER_HOUR', 10),
            rateCreatePerDay: self::integer($env, 'RATE_CREATE_PER_DAY', 30),
            rateWritesPerMinute: self::integer($env, 'RATE_WRITES_PER_MINUTE', 120),
            ratePhotosPerHour: self::integer($env, 'RATE_PHOTOS_PER_HOUR', 30),
            rateNotFoundPerMinute: self::integer($env, 'RATE_NOT_FOUND_PER_MINUTE', 30),
            rateBundlesPerHour: self::integer($env, 'RATE_BUNDLES_PER_HOUR', 30),
            maxPersistentPhotos: self::integer($env, 'MAX_PERSISTENT_PHOTOS', 0),
            photoGraceMinutes: self::integer($env, 'PHOTO_GRACE_MINUTES', 60),
            bundleDays: self::integer($env, 'BUNDLE_DAYS', 7, 1),
            eventsPerList: self::integer($env, 'EVENTS_PER_LIST', 4),
            eventsTotal: self::integer($env, 'EVENTS_TOTAL', 0),
            privacy: $privacy,
            operator: $operator,
            contact: $contact,
            privacyFile: self::string($env, 'PRIVACY_FILE'),
            defaultUri: self::defaultUri($env),
        );
    }

    /**
     * WOCHENEINKAUF_IMAGES, with "%kernel.project_dir%" standing for the project directory
     * (.env, deploy/.env.production.local.example), or var/images below the project. Every
     * other percent sign is part of the path, as in the Python source.
     *
     * @param array<string, string> $env
     */
    private static function imagesDir(array $env): string
    {
        $projectDir = dirname(__DIR__, 2);

        return str_replace('%kernel.project_dir%', $projectDir, self::string($env, 'IMAGES') ?? $projectDir.self::DEFAULT_IMAGES_DIR);
    }

    /**
     * Normalizes the API prefix like Python's _prefix: '' for '/', a leading slash and
     * no trailing slash otherwise.
     */
    public static function normalizePrefix(string $raw): string
    {
        $parts = array_values(array_filter(explode('/', $raw), static fn (string $part): bool => $part !== ''));

        return $parts === [] ? '' : '/'.implode('/', $parts);
    }

    /** @param array<string, string> $env */
    private static function privacy(array $env): bool
    {
        $raw = mb_strtolower(self::string($env, 'PRIVACY') ?? 'on', 'UTF-8');
        if ($raw !== 'on' && $raw !== 'off') {
            throw new ConfigurationException(sprintf("%sPRIVACY must be 'on' or 'off', got %s", self::ENV_PREFIX, var_export($raw, true)));
        }

        return $raw === 'on';
    }

    /** @param array<string, string> $env */
    private static function string(array $env, string $name): ?string
    {
        $value = trim($env[self::ENV_PREFIX.$name] ?? '');

        return $value === '' ? null : $value;
    }

    /** @param array<string, string> $env */
    private static function url(array $env, string $name): ?string
    {
        $value = self::string($env, $name);

        return $value === null ? null : rtrim($value, '/');
    }

    /** @param array<string, string> $env */
    private static function defaultUri(array $env): ?string
    {
        // DEFAULT_URI has no WOCHENEINKAUF_ prefix: it is the variable of Symfony Router (.env).
        $value = trim($env['DEFAULT_URI'] ?? '');

        return $value === '' ? null : rtrim($value, '/');
    }
    /** @param array<string, string> $env */
    private static function integer(array $env, string $name, int $default, int $minimum = 0): int
    {
        $key = self::ENV_PREFIX.$name;
        $raw = trim($env[$key] ?? '');
        if ($raw === '') {
            return $default;
        }

        if (! ctype_digit($raw) || (int) $raw < $minimum) {
            throw new ConfigurationException(sprintf('%s must be an integer >= %d, got %s', $key, $minimum, var_export($raw, true)));
        }

        return (int) $raw;
    }
}
