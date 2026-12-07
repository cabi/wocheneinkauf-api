<?php

declare(strict_types=1);

namespace App\Exception;

use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyMethods;
use PHPMD\Rule\Design\TooManyPublicMethods;

/**
 * An error the API answers with its status and detail (docs/01-spec.md, error
 * catalogue). The detail is the message the clients show.
 *
 * One named constructor per entry of the catalogue; the constructors carry no
 * behaviour, so the size rules do not apply to this class.
 */
#[SuppressWarnings(TooManyMethods::class)]
#[SuppressWarnings(TooManyPublicMethods::class)]
class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $detail,
    ) {
        parent::__construct($detail);
    }

    public static function listNotFound(): ListNotFound
    {
        return new ListNotFound();
    }

    public static function itemNotFound(): ItemNotFound
    {
        return new ItemNotFound();
    }

    public static function photoNotFound(): PhotoNotFound
    {
        return new PhotoNotFound();
    }

    public static function bundleNotFound(): self
    {
        return new self(404, 'bundle_not_found');
    }

    public static function imageNotFound(): self
    {
        return new self(404, 'image not found');
    }

    public static function privacyNoticeDisabled(): self
    {
        return new self(404, 'privacy notice disabled');
    }

    public static function emptyText(): EmptyText
    {
        return new EmptyText();
    }

    public static function labelRequired(): LabelRequired
    {
        return new LabelRequired();
    }

    public static function notAPhoto(): NotAPhoto
    {
        return new NotAPhoto();
    }

    public static function nothingToChange(): self
    {
        return new self(400, 'nothing to change');
    }

    public static function cannotMoveAfterItself(): self
    {
        return new self(400, 'cannot move an item after itself');
    }

    public static function onlyDoneSupported(): self
    {
        return new self(400, 'only done=true is supported');
    }

    public static function invalidName(): self
    {
        return new self(400, 'name must be 1-60 characters');
    }

    public static function invalidLabel(): self
    {
        return new self(400, 'label must be 1-200 characters');
    }

    public static function invalidSize(): self
    {
        return new self(400, 'size must be full or thumb');
    }

    public static function textTooLong(): self
    {
        return new self(400, 'text too long (max 200 characters)');
    }

    public static function noteTooLong(): self
    {
        return new self(400, 'note too long (max 1000 characters)');
    }

    public static function itemAlreadyExists(): Conflict
    {
        return new Conflict();
    }

    public static function thumbnailExists(): ThumbnailExists
    {
        return new ThumbnailExists();
    }

    public static function itemChanged(): ItemChanged
    {
        return new ItemChanged();
    }

    public static function photoLimitReached(): PhotoLimitReached
    {
        return new PhotoLimitReached();
    }

    public static function transferSameList(): self
    {
        return new self(400, 'transfer_same_list');
    }

    public static function transferTargetNotFound(): self
    {
        return new self(404, 'transfer_target_not_found');
    }

    public static function transferNotFound(): self
    {
        return new self(404, 'transfer_not_found');
    }

    public static function transferChanged(): self
    {
        return new self(409, 'transfer_changed');
    }

    public static function transferDuplicate(): self
    {
        return new self(409, 'transfer_duplicate');
    }

    public static function transferExpired(): self
    {
        return new self(409, 'transfer_expired');
    }

    public static function imageTooLarge(): self
    {
        return new self(413, 'image too large');
    }

    public static function jpegExpected(): self
    {
        return new self(415, 'JPEG expected');
    }

    public static function bundleSize(): self
    {
        return new self(422, 'bundle_size');
    }

    public static function couldNotCreateList(): self
    {
        return new self(500, 'could not create list');
    }

    public static function couldNotCreateBundle(): self
    {
        return new self(500, 'could not create bundle');
    }
}
