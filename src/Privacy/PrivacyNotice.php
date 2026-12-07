<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Config\ConfigurationException;
use App\Config\Settings;
use App\Config\SettingsFactory;

/**
 * The privacy notice of app/privacy.py: the German and English text with their
 * placeholders filled in, and the hash the API publishes for the text.
 */
final readonly class PrivacyNotice
{
    public const LANGS = ['de', 'en'];
    public const DEFAULT_LANG = 'en';

    /** The placeholders a notice template may use. */
    public const PLACEHOLDERS = [
        'OPERATOR',
        'CONTACT',
        'EMPTY_DAYS',
        'IDLE_DAYS',
        'MAX_PHOTO_MB',
        'API_URL',
        'MAX_PERSISTENT_PHOTOS',
        'PHOTO_GRACE_MINUTES',
        'BUNDLE_DAYS',
    ];

    private const PLACEHOLDER_PATTERN = '/\{\{\s*([^{}]*?)\s*\}\}/';

    /** What the text calls the server when WOCHENEINKAUF_API_URL is not set. */
    private const THIS_SERVER = ['de' => 'diesem Server', 'en' => 'this server'];

    /** The number of remembered photos when the limit is off. */
    private const UNLIMITED = ['de' => 'unbegrenzt', 'en' => 'unlimited'];

    /**
     * @param array<string, string> $texts the rendered text per language
     */
    public function __construct(
        private array $texts,
        public string $hash,
    ) {
    }

    /** Loads the notice the settings ask for: null when the notice is off. */
    public static function load(Settings $settings): ?self
    {
        if (! $settings->privacy) {
            return null;
        }

        $texts = [];
        foreach (self::LANGS as $lang) {
            [$template, $source] = self::template($settings, $lang);
            $texts[$lang] = self::render($template, $source, self::values($settings, $lang));
        }

        return new self($texts, hash('sha256', implode("\0", $texts)));
    }

    /** The text of a language. A language without text gets the default text. */
    public function text(?string $lang): string
    {
        return $this->texts[$lang ?? ''] ?? $this->texts[self::DEFAULT_LANG];
    }

    /**
     * The template of a language and the name reported in errors.
     *
     * @return array{string, string}
     */
    private static function template(Settings $settings, string $lang): array
    {
        if ($settings->privacyFile === null) {
            $path = __DIR__.'/privacy.'.$lang.'.md';

            return [self::read($path), basename($path)];
        }

        return [self::read($settings->privacyFile), $settings->privacyFile];
    }

    private static function read(string $path): string
    {
        $content = is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new ConfigurationException(sprintf('%sPRIVACY_FILE: cannot read %s', SettingsFactory::ENV_PREFIX, $path));
        }

        return $content;
    }

    /**
     * @param array<string, string> $values
     */
    private static function render(string $template, string $source, array $values): string
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $template, $matches);

        $unknown = array_diff(array_unique($matches[1]), self::PLACEHOLDERS);
        if ($unknown !== []) {
            sort($unknown);

            throw new ConfigurationException(sprintf('unknown placeholder(s) in %s: %s (known: %s)', $source, implode(', ', $unknown), implode(', ', self::PLACEHOLDERS)));
        }

        return preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static fn (array $match): string => $values[$match[1]],
            $template,
        ) ?? $template;
    }

    /**
     * The placeholder values of a language.
     *
     * @return array<string, string>
     */
    private static function values(Settings $settings, string $lang): array
    {
        return [
            'OPERATOR' => $settings->operator ?? '',
            'CONTACT' => $settings->contact ?? '',
            'EMPTY_DAYS' => (string) $settings->cleanupEmptyDays,
            'IDLE_DAYS' => (string) $settings->cleanupIdleDays,
            'MAX_PHOTO_MB' => (string) intdiv(Settings::MAX_IMAGE_BYTES, 1024 * 1024),
            'API_URL' => $settings->apiUrl ?? self::THIS_SERVER[$lang],
            'MAX_PERSISTENT_PHOTOS' => $settings->maxPersistentPhotos > 0
                ? (string) $settings->maxPersistentPhotos
                : self::UNLIMITED[$lang],
            'PHOTO_GRACE_MINUTES' => (string) $settings->photoGraceMinutes,
            'BUNDLE_DAYS' => (string) $settings->bundleDays,
        ];
    }
}
