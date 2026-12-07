<?php

declare(strict_types=1);

namespace App\Controller;

use App\Emoji\EmojiWords;
use App\Http\ApiResponse;
use Symfony\Component\Routing\Attribute\Route;

/** GET /words: the words with their emoji (app/main.py words). */
final readonly class WordsController
{
    public function __construct(
        private EmojiWords $words,
    ) {
    }

    #[Route('/words', name: 'words', methods: ['GET'])]
    public function words(): ApiResponse
    {
        return new ApiResponse([
            'hash' => $this->words->wordsHash(),
            'words' => $this->words->words(),
        ]);
    }
}
