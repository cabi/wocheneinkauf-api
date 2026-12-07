<?php

declare(strict_types=1);

namespace App\Controller;

use App\Emoji\EmojiWords;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** GET /words: the words with their emoji (app/main.py words). */
final readonly class WordsController
{
    public function __construct(
        private EmojiWords $words,
    ) {
    }

    #[Route('/words', name: 'words', methods: ['GET'])]
    public function words(): JsonResponse
    {
        return new JsonResponse([
            'hash' => $this->words->wordsHash(),
            'words' => $this->words->words(),
        ]);
    }
}
