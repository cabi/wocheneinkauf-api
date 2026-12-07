<?php

declare(strict_types=1);

use App\Links\LinkParser;

/*
 * Ports of every test of tests/test_links.py (wocheneinkauf-api-docker):
 *
 * - test_first_link_anywhere_in_text (test_links.py:4)
 * - test_only_the_first_link_counts (test_links.py:10)
 * - test_link_ends_at_whitespace_and_drops_trailing_punctuation (test_links.py:14)
 * - test_other_schemes_and_bare_schemes_are_no_links (test_links.py:24)
 * - test_the_note_link_wins_over_the_text_link (test_links.py:31)
 * - test_strip_links_removes_all_links (test_links.py:37)
 * - test_bulk_split_keeps_links_whole (test_links.py:43)
 *
 * Python module `app.links` (functions) -> PHP `App\Links\LinkParser`
 * (instance methods, called on `new LinkParser()`):
 *
 * - first_link(text) -> firstLink(string $text): ?string
 * - item_link(text, note) -> itemLink(string $text, ?string $note): ?string
 * - strip_links(text) -> stripLinks(string $text): string
 * - split_bulk_parts(raw) -> splitBulkParts(string $raw): list<string>
 *
 * The Python `None` for a missing note is PHP `null`.
 */

describe('test_links.py', function (): void {
    it('test_first_link_anywhere_in_text — the first http(s) URL anywhere in the text is the link', function (): void {
        $links = new LinkParser();
        expect($links->firstLink('Milch https://rewe.de/milch bio'))->toBe('https://rewe.de/milch')
            ->and($links->firstLink('HTTP://Example.org'))->toBe('HTTP://Example.org')
            ->and($links->firstLink('Milch'))->toBeNull();
    });

    it('test_only_the_first_link_counts — only the first link of a text counts', function (): void {
        $links = new LinkParser();
        expect($links->firstLink('a https://one.de b https://two.de'))->toBe('https://one.de');
    });

    it('test_link_ends_at_whitespace_and_drops_trailing_punctuation — a link ends at whitespace without trailing punctuation', function (): void {
        $links = new LinkParser();
        expect($links->firstLink('siehe https://a.de/x.'))->toBe('https://a.de/x')
            ->and($links->firstLink('(https://a.de/x)'))->toBe('https://a.de/x')
            ->and($links->firstLink('https://de.wikipedia.org/wiki/Milch_(Getränk)'))->toBe('https://de.wikipedia.org/wiki/Milch_(Getränk)')
            ->and($links->firstLink('https://a.de/?a=1,2&b=3;'))->toBe('https://a.de/?a=1,2&b=3');
    });

    it('test_other_schemes_and_bare_schemes_are_no_links — other schemes and a scheme without host are no links', function (): void {
        $links = new LinkParser();
        expect($links->firstLink('javascript:alert(1)'))->toBeNull()
            ->and($links->firstLink('ftp://a.de'))->toBeNull()
            ->and($links->firstLink('https://'))->toBeNull()
            ->and($links->firstLink('https://.'))->toBeNull();
    });

    it('test_the_note_link_wins_over_the_text_link — the first link of the note wins over the one of the text', function (): void {
        $links = new LinkParser();
        expect($links->itemLink('Milch https://text.de', '2 Liter https://note.de https://b.de'))->toBe('https://note.de')
            ->and($links->itemLink('Milch https://text.de', '2 Liter'))->toBe('https://text.de')
            ->and($links->itemLink('Milch https://text.de', null))->toBe('https://text.de')
            ->and($links->itemLink('Milch', 'nur Text'))->toBeNull();
    });

    it('test_strip_links_removes_all_links — stripLinks removes every link and collapses the whitespace', function (): void {
        $links = new LinkParser();
        expect($links->stripLinks('Milch https://a.de mehr https://b.de'))->toBe('Milch mehr')
            ->and($links->stripLinks('https://a.de'))->toBe('')
            ->and($links->stripLinks('Milch'))->toBe('Milch');
    });

    it('test_bulk_split_keeps_links_whole — splitBulkParts splits on comma, semicolon and newline outside links', function (): void {
        $links = new LinkParser();
        expect($links->splitBulkParts('Milch, https://a.de/?a=1,2;b, Käse'))->toBe(['Milch', ' https://a.de/?a=1,2;b', ' Käse'])
            ->and($links->splitBulkParts('https://a.de/x, Käse'))->toBe(['https://a.de/x', ' Käse'])
            ->and($links->splitBulkParts("Brot;Butter\nEier"))->toBe(['Brot', 'Butter', 'Eier']);
    });

    it('extra: a link ends at every whitespace of Python\'s \s, NBSP included (app/links.py _URL)', function (): void {
        $links = new LinkParser();
        expect($links->firstLink("siehe https://a.de/x\u{00A0}mehr"))->toBe('https://a.de/x')
            ->and($links->firstLink("siehe https://a.de/x\u{2003}mehr"))->toBe('https://a.de/x')
            ->and($links->firstLink("siehe https://a.de/x\u{3000}mehr"))->toBe('https://a.de/x')
            ->and($links->firstLink("siehe https://a.de/x\u{0085}mehr"))->toBe('https://a.de/x')
            // A zero width space is no whitespace in Python: it belongs to the link.
            ->and($links->firstLink("https://a.de/x\u{200B}"))->toBe("https://a.de/x\u{200B}")
            ->and($links->stripLinks("a https://a.de/x\u{00A0}b https://b.de\u{2003}c"))->toBe('a b c')
            ->and($links->stripLinks("a\u{2028}https://a.de/x\u{2029}b"))->toBe('a b');
    });

    it('extra: a link starts after anything but a letter, a number or an underscore, like Python\'s \b (app/links.py _URL)', function (): void {
        $links = new LinkParser();
        expect($links->firstLink("cafe\u{0301}https://a.de"))->toBe('https://a.de')
            ->and($links->firstLink('x_https://a.de'))->toBeNull()
            ->and($links->firstLink('ähttps://a.de'))->toBeNull()
            ->and($links->firstLink('一https://a.de'))->toBeNull();
    });
});
