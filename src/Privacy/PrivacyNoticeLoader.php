<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Config\Settings;

/**
 * Renders the privacy notice of the settings. The kernel loads the notice at boot to
 * refuse invalid settings, and a request to /info or /privacy reuses that instance:
 * the notice is rendered once per container, which lives for one request.
 */
final class PrivacyNoticeLoader
{
    private ?PrivacyNotice $notice = null;
    private bool $loaded = false;

    public function __construct(private readonly Settings $settings)
    {
    }

    /** The rendered notice, or null when the notice is off. */
    public function load(): ?PrivacyNotice
    {
        if (! $this->loaded) {
            $this->notice = PrivacyNotice::load($this->settings);
            $this->loaded = true;
        }

        return $this->notice;
    }
}
