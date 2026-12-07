<?php

declare(strict_types=1);

use App\Http\ApiResponse;
use App\Tests\ApiTestCase;

/*
 * The bytes of a JSON response. FastAPI's default JSONResponse renders
 * `json.dumps(content, ensure_ascii=False, allow_nan=False, indent=None,
 * separators=(",", ":"))` (app/main.py:765), and uvicorn sends the length of
 * the body as Content-Length. The expected bytes come from a probe of the
 * Python app; this file has no pytest twin.
 */
describe('app/main.py JSONResponse', function (): void {
    it('sends text as UTF-8 with plain slashes, apostrophes and markup, compact, with the byte length as Content-Length', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['text' => "Käse & Brot <b> Tom's https://ex.org/a?b=1,x 🥛", 'note' => 'siehe https://ex.org/n'],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 200);
        $list = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($list, 200);

        foreach ([$response, $list] as $response) {
            // The emoji at the end of the text becomes the emoji field of the item.
            expect($response->raw)
                ->toContain('"text":"Käse & Brot <b> Tom\'s https://ex.org/a?b=1,x","emoji":"🥛"')
                ->toContain('"note":"siehe https://ex.org/n"')
                ->toBe(json_encode($response->json, ApiResponse::ENCODING_OPTIONS))
                ->and($response->raw)->not->toContain('\\u')
                ->and($response->raw)->not->toContain('\\/');
            expect($response->headers['content-length'] ?? null)->toBe((string) \strlen($response->raw));
        }
    });

    it('escapes control characters with lowercase hex digits and sends DEL as it is', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['text' => "Käse \x7f\x01 x"],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 200);

        expect($response->raw)->toContain('"text":"Käse ' . "\x7f" . '\\u0001 x"');
    });
});
