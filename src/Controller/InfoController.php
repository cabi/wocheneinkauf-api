<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Settings;
use App\Emoji\EmojiWords;
use App\Http\ApiResponse;
use App\Privacy\PrivacyNoticeLoader;
use Symfony\Component\Routing\Attribute\Route;

/** GET /info: what the client needs to find the API (app/main.py info). */
final readonly class InfoController
{
    /** The version of the service, the same value the Python source reports. */
    public const VERSION = '0.0.1';

    public function __construct(
        private Settings $settings,
        private EmojiWords $words,
        private PrivacyNoticeLoader $notices,
    ) {
    }

    #[Route('/info', name: 'info', methods: ['GET'])]
    public function info(): ApiResponse
    {
        $notice = $this->notices->load();

        return new ApiResponse([
            'version' => self::VERSION,
            'api_url' => $this->settings->apiUrl,
            'share_url' => $this->settings->shareUrl,
            'privacy' => $notice === null ? null : ['hash' => $notice->hash],
            'words_hash' => $this->words->wordsHash(),
        ]);
    }
}
