<?php

declare(strict_types=1);

namespace App\Bundle;

use App\Privacy\PrivacyNotice;

/**
 * Language negotiation for the server privacy notice (port of Python's
 * app.landing.pick_lang). The languages to choose from and the default are
 * those of PrivacyNotice, which renders the notice per language.
 */
final class AcceptLanguagePicker
{

    /**
     * The best supported language from an Accept-Language header.
     *
     * Every language range carries an optional q parameter from 0 to 1. The
     * highest q wins, a tie keeps the first range. q=0 means "not acceptable"
     * (RFC 9110), not "least preferred", and a malformed q counts as 0. The
     * wildcard "*" supports no language. The default is "en".
     */
    public static function pickLang(?string $acceptLanguage): string
    {
        $best = PrivacyNotice::DEFAULT_LANG;
        $bestQ = -1.0;

        foreach (explode(',', $acceptLanguage ?? '') as $range) {
            $parts = explode(';', trim($range));
            $primary = explode('-', strtolower(trim($parts[0])))[0];
            $q = self::quality(array_slice($parts, 1));

            if (in_array($primary, PrivacyNotice::LANGS, true) && $q > 0 && $q > $bestQ) {
                $best = $primary;
                $bestQ = $q;
            }
        }

        return $best;
    }

    /**
     * The q parameter of a language range: 1.0 without one, 0.0 when malformed.
     *
     * @param list<string> $params
     */
    private static function quality(array $params): float
    {
        $q = 1.0;

        foreach ($params as $param) {
            [$name, $value] = array_pad(explode('=', trim($param), 2), 2, '');
            if (strtolower(trim($name)) === 'q') {
                $q = is_numeric($value) ? (float) $value : 0.0;
            }
        }

        return $q;
    }
}
