<?php

declare(strict_types=1);

namespace App\Controller;

use App\Bundle\AcceptLanguagePicker;
use App\Config\Settings;
use App\Exception\ApiException;
use App\Privacy\PrivacyNotice;
use App\Privacy\PrivacyNoticeLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** GET /privacy: the privacy notice as Markdown, German or English (app/main.py privacy_text). */
final readonly class PrivacyController
{
    public function __construct(
        private Settings $settings,
        private PrivacyNoticeLoader $notices,
    ) {
    }

    #[Route('/privacy', name: 'privacy', methods: ['GET'])]
    public function privacy(Request $request): Response
    {
        if (! $this->settings->privacy) {
            throw ApiException::privacyNoticeDisabled();
        }

        // A repeated parameter ("?lang[]=de") is a list: FastAPI leaves it None and picks the language from Accept-Language.
        $lang = $request->query->all()['lang'] ?? null;
        if (! \is_string($lang) || ! \in_array($lang, PrivacyNotice::LANGS, true)) {
            $lang = AcceptLanguagePicker::pickLang($request->headers->get('Accept-Language'));
        }

        $notice = $this->notices->load()
            ?? throw new \LogicException('The privacy notice is enabled, so it loads.');

        return new Response($notice->text($lang), 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Vary' => 'Accept-Language',
        ]);
    }
}
