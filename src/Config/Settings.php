<?php

declare(strict_types=1);

namespace App\Config;

use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\ExcessiveParameterList;
use PHPMD\Rule\Naming\LongVariable;

/**
 * The settings of app/config.py, validated and immutable (plan decision 8). One
 * property per WOCHENEINKAUF_* variable, in the order of the Python Settings.
 */
#[SuppressWarnings(ExcessiveParameterList::class)]
#[SuppressWarnings(LongVariable::class)]
final readonly class Settings
{
    /** The largest accepted image, in bytes (config.MAX_IMAGE_BYTES). */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** The largest accepted thumbnail, in bytes (config.MAX_THUMB_BYTES). */
    public const MAX_THUMB_BYTES = 200 * 1024;

    public function __construct(
        public string $imagesDir,
        public string $apiPrefix,
        public ?string $apiUrl,
        public ?string $shareUrl,
        public int $longPollSeconds,
        public int $cleanupIntervalMinutes,
        public int $cleanupEmptyDays,
        public int $cleanupIdleDays,
        public int $rateCreatePerHour,
        public int $rateCreatePerDay,
        public int $rateWritesPerMinute,
        public int $ratePhotosPerHour,
        public int $rateNotFoundPerMinute,
        public int $rateBundlesPerHour,
        public int $maxPersistentPhotos,
        public int $photoGraceMinutes,
        public int $bundleDays,
        /** PHP only: long polls of /events that wait at once, per list and in total; 0 turns a cap off (App\Events\EventSlots). */
        public int $eventsPerList,
        public int $eventsTotal,
        public bool $privacy,
        public ?string $operator,
        public ?string $contact,
        public ?string $privacyFile,
        /** PHP only: DEFAULT_URI of Symfony Router, the public address; its scheme decides on HSTS (App\Http\HstsListener). */
        public ?string $defaultUri,
    ) {
    }
}
