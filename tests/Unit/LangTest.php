<?php

declare(strict_types=1);

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_pick_lang (test_api.py:729)
 *
 * Python `landing.pick_lang(accept_language)` -> `App\Bundle\AcceptLanguagePicker::pickLang(?string $acceptLanguage): string`
 * (plan: src/Bundle/ holds AcceptLanguagePicker next to BundleCipher), a static
 * method because the function has no state. The class does not exist yet, so
 * LangTestHelpers refers to it by name and the test fails with "Class ... not found".
 */

final class LangTestHelpers
{
    public const PICKER = 'App\Bundle\AcceptLanguagePicker';

    /** The language the Accept-Language header selects. */
    public static function pickLang(?string $acceptLanguage): mixed
    {
        return self::PICKER::pickLang($acceptLanguage);
    }
}

describe('test_api.py', function (): void {
    it('test_pick_lang — German wins only when the Accept-Language header rates it highest', function (): void {
        $cases = [
            [null, 'en'],
            ['', 'en'],
            ['de', 'de'],
            ['de-AT', 'de'],
            ['fr, en;q=0.5, de;q=0.4', 'en'],
            ['en;q=0.3, de-DE;q=0.8', 'de'],
            ['de;q=0', 'en'],
            ['de;q=0, en;q=0', 'en'],
            ['DE;Q=0.0', 'en'],
            ['de;q=bogus, en;q=0.1', 'en'],
            ['*', 'en'],
        ];

        foreach ($cases as [$header, $lang]) {
            expect(LangTestHelpers::pickLang($header))->toBe($lang, var_export($header, true));
        }
    });
});
